<?php

namespace App\Modules\Importing\Jobs;

use App\Domain\Enums\ImportJobStatus;
use App\Modules\Importing\Models\ImportJob;
use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesCompanyDto;
use App\Modules\PageJaunesIntegration\Models\PageJaunesCompanyEmailCache;
use App\Modules\PageJaunesIntegration\Repositories\PageJaunesCompanyRepository;
use App\Modules\PageJaunesIntegration\Services\PageJaunesSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Add all Pages Jaunes results to a list": walks every company matching the
 * search filters, refreshes their `pagejaunes_company_cache` row (so the commit
 * links recipients to their company), writes the EMAIL;SOCIETE file, then runs
 * the regular wizard pipeline: {@see ParseImportFileJob} → {@see CommitImportJob}.
 *
 * With `$commit = false` ("select all results" in the import wizard) it stops once the
 * file is written: the import goes to `pending`, like an uploaded file, and the user
 * carries on with the mapping, lists and settings steps.
 */
class CollectPageJaunesImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const STATUS = 'collecting';

    public const MAPPING = [
        ['column' => 0, 'header' => 'EMAIL', 'target' => ['type' => 'attribute', 'attribute' => 'EMAIL']],
        ['column' => 1, 'header' => 'SOCIETE', 'target' => ['type' => 'attribute', 'attribute' => 'SOCIETE']],
    ];

    private const CHUNK = 500;

    public int $tries = 1;

    public int $timeout = 1800;

    /** Has a default (not a promoted property) so jobs queued before a deploy still unserialize. */
    public bool $commit = true;

    /** @param  array<string, mixed>  $filters  {@see \App\Modules\PageJaunesIntegration\Support\PageJaunesFilters} */
    public function __construct(private readonly int $importJobId, public readonly array $filters, bool $commit = true)
    {
        $this->queue = 'imports';
        $this->commit = $commit;
    }

    public function handle(PageJaunesCompanyRepository $repository, PageJaunesSyncService $sync): void
    {
        // Claim the import. The queue may hand the same job out again if it runs past
        // `retry_after` (90 s in production): only the first run does the work.
        $claimed = ImportJob::query()
            ->where('id', $this->importJobId)
            ->where('status', self::STATUS)
            ->whereNull('started_at')
            ->update(['started_at' => now()]);
        if ($claimed === 0) {
            return;
        }

        $job = ImportJob::query()->findOrFail($this->importJobId);

        /** @var array<string, string> $contacts lower-cased e-mail => company name */
        $contacts = [];

        $repository->eachFilteredChunk($this->filters, self::CHUNK, function (Collection $companies) use (&$contacts, $sync): void {
            $cached = $this->cachedEmails($companies);

            foreach ($companies as $company) {
                if ($company->emails === []) {
                    continue;
                }

                if (! $this->isCached($company, $cached)) {
                    try {
                        $sync->upsertCompany($company);
                    } catch (Throwable $e) {
                        report($e); // the recipient is still imported, only without its company link
                    }
                }

                $name = (string) ($company->companyName ?? $company->abvCompanyName ?? '');
                foreach ($company->emails as $email) {
                    $address = mb_strtolower(trim($email->email));
                    if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                        $contacts[$address] ??= $name;
                    }
                }
            }
        });

        if ($contacts === []) {
            $job->errors()->create([
                'error_code' => 'no_email',
                'message' => 'Aucune adresse e-mail à importer pour les entreprises filtrées.',
            ]);
            $job->update(['status' => ImportJobStatus::Failed->value, 'completed_at' => now()]);

            return;
        }

        $job->update([
            'file_path' => $this->writeFile($contacts),
            'total_rows' => count($contacts),
            'status' => ImportJobStatus::Pending->value,
        ]);

        if (! $this->commit) {
            return;
        }

        Bus::chain([
            new ParseImportFileJob($job->id),
            new CommitImportJob($job->id),
        ])->onQueue('imports')->dispatch();
    }

    public function failed(Throwable $e): void
    {
        $job = ImportJob::query()->find($this->importJobId);
        // Only a collection still in progress is ours to fail: a late duplicate run
        // (MaxAttemptsExceeded) must not overwrite an import that has moved on.
        if ($job === null || $job->status !== self::STATUS) {
            return;
        }

        $job->errors()->create([
            'error_code' => 'collect_failed',
            'message' => 'Collecte Pages Jaunes impossible : '.mb_substr($e->getMessage(), 0, 200),
        ]);
        $job->update(['status' => ImportJobStatus::Failed->value, 'completed_at' => now()]);
    }

    /**
     * E-mails already in `pagejaunes_company_cache` for this chunk (the daily sync keeps
     * most companies there), so only new or changed companies are upserted.
     *
     * @param  Collection<int, PageJaunesCompanyDto>  $companies
     * @return array<int, array<string, true>> source company id => lower-cased e-mails
     */
    private function cachedEmails(Collection $companies): array
    {
        $rows = PageJaunesCompanyEmailCache::query()
            ->join('pagejaunes_company_cache', 'pagejaunes_company_cache.id', '=', 'pagejaunes_company_emails_cache.pagejaunes_company_cache_id')
            ->whereIn('pagejaunes_company_cache.pagejaunes_company_id', $companies->map(fn ($c) => $c->externalId)->all())
            ->get(['pagejaunes_company_cache.pagejaunes_company_id', 'pagejaunes_company_emails_cache.email']);

        $cached = [];
        foreach ($rows as $row) {
            $cached[(int) $row->pagejaunes_company_id][mb_strtolower(trim($row->email))] = true;
        }

        return $cached;
    }

    /** @param  array<int, array<string, true>>  $cached */
    private function isCached(PageJaunesCompanyDto $company, array $cached): bool
    {
        foreach ($company->emails as $email) {
            if (! isset($cached[$company->externalId][mb_strtolower(trim($email->email))])) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, string>  $contacts */
    private function writeFile(array $contacts): string
    {
        $disk = Storage::disk('local');
        $path = 'imports/'.Str::uuid().'.txt';
        $disk->makeDirectory('imports');

        $out = fopen($disk->path($path), 'wb');
        if ($out === false) {
            throw new RuntimeException("Impossible d'écrire le fichier d'import : {$path}");
        }

        try {
            fputcsv($out, ['EMAIL', 'SOCIETE'], ';');
            foreach ($contacts as $email => $company) {
                fputcsv($out, [$email, $company], ';');
            }
        } finally {
            fclose($out);
        }

        return $path;
    }
}
