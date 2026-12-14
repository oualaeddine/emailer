<?php

namespace App\Modules\Importing\Jobs;

use App\Domain\Enums\ImportJobStatus;
use App\Modules\Importing\Models\ImportJob;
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

    /** @param  array<string, mixed>  $filters  {@see \App\Modules\PageJaunesIntegration\Support\PageJaunesFilters} */
    public function __construct(private readonly int $importJobId, public readonly array $filters)
    {
        $this->queue = 'imports';
    }

    public function handle(PageJaunesCompanyRepository $repository, PageJaunesSyncService $sync): void
    {
        $job = ImportJob::query()->findOrFail($this->importJobId);
        $job->update(['started_at' => now()]);

        /** @var array<string, string> $contacts lower-cased e-mail => company name */
        $contacts = [];

        $repository->eachFilteredChunk($this->filters, self::CHUNK, function (Collection $companies) use (&$contacts, $sync): void {
            foreach ($companies as $company) {
                if ($company->emails === []) {
                    continue;
                }

                try {
                    $sync->upsertCompany($company);
                } catch (Throwable $e) {
                    report($e); // the recipient is still imported, only without its company link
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

        Bus::chain([
            new ParseImportFileJob($job->id),
            new CommitImportJob($job->id),
        ])->onQueue('imports')->dispatch();
    }

    public function failed(Throwable $e): void
    {
        $job = ImportJob::query()->find($this->importJobId);
        if ($job === null) {
            return;
        }

        $job->errors()->create([
            'error_code' => 'collect_failed',
            'message' => 'Collecte Pages Jaunes impossible : '.mb_substr($e->getMessage(), 0, 200),
        ]);
        $job->update(['status' => ImportJobStatus::Failed->value, 'completed_at' => now()]);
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
