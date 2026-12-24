<?php

namespace App\Modules\PageJaunesIntegration\Http\Controllers;

use App\Domain\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Modules\Importing\Http\Resources\ImportJobResource;
use App\Modules\Importing\Jobs\CollectPageJaunesImportJob;
use App\Modules\Importing\Models\ImportJob;
use App\Modules\Importing\Support\ImportSource;
use App\Modules\PageJaunesIntegration\Repositories\PageJaunesCompanyRepository;
use App\Modules\PageJaunesIntegration\Support\PageJaunesFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/pagejaunes/import-all — adds every company matching the search
 * filters (all pages) to lists, as a background Pages Jaunes import:
 * the job is created in `collecting`, then {@see CollectPageJaunesImportJob}
 * gathers the e-mails and hands over to the regular parse → commit pipeline.
 *
 * With `wizard: true` ("select all results" in the import wizard) no list is needed yet:
 * the job only collects the contacts, then waits in `pending` for the wizard's next steps.
 */
class PageJaunesImportAllController extends Controller
{
    /** Protects the shared server: above this, the user narrows the filters. */
    public const MAX_COMPANIES = 50000;

    public function __construct(private readonly PageJaunesCompanyRepository $repository)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize(PermissionName::RecipientsImport->value);

        $data = $request->validate([
            'wizard' => ['nullable', 'boolean'],
            'list_ids' => ['nullable', 'array', 'max:50'],
            'list_ids.*' => ['uuid', Rule::exists('recipient_lists', 'uuid')->whereNull('deleted_at')],
            'new_list' => ['nullable', 'array'],
            'new_list.name' => ['required_with:new_list', 'string', 'max:150'],
        ]);

        $wizard = $request->boolean('wizard');
        $listIds = $wizard ? [] : array_values(array_unique($data['list_ids'] ?? []));
        $newListName = $wizard ? '' : trim((string) ($data['new_list']['name'] ?? ''));

        if (! $wizard && $listIds === [] && $newListName === '') {
            throw ValidationException::withMessages([
                'list_ids' => 'Sélectionnez au moins une liste ou créez-en une nouvelle.',
            ]);
        }

        if ($newListName !== '') {
            Gate::authorize(PermissionName::RecipientsManage->value);
        }

        $filters = PageJaunesFilters::fromRequest($request);

        if (! PageJaunesFilters::hasAny($filters)) {
            throw ValidationException::withMessages([
                'filters' => 'Choisissez au moins un filtre avant d’ajouter les résultats.',
            ]);
        }

        $total = $this->repository->countFiltered($filters);

        if ($total === 0) {
            throw ValidationException::withMessages([
                'filters' => 'Aucune entreprise ne correspond à ces filtres.',
            ]);
        }

        if ($total > self::MAX_COMPANIES) {
            throw ValidationException::withMessages([
                'filters' => sprintf(
                    '%s entreprises correspondent : la limite est de %s. Affinez les filtres.',
                    number_format($total, 0, ',', ' '),
                    number_format(self::MAX_COMPANIES, 0, ',', ' '),
                ),
            ]);
        }

        $job = ImportJob::query()->create([
            'user_id' => $request->user()->id,
            'source_type' => ImportSource::PAGEJAUNES,
            'original_filename' => 'PagesJaunes — '.number_format($total, 0, ',', ' ').' entreprises filtrées',
            'status' => CollectPageJaunesImportJob::STATUS,
            'list_ids' => $listIds,
            'new_list' => $newListName === '' ? null : ['name' => $newListName, 'folder_id' => null],
            // The wizard saves its own mapping at the next step.
            'mapping' => $wizard ? null : CollectPageJaunesImportJob::MAPPING,
            'update_existing' => false,
            'empty_values_overwrite' => false,
            'mark_blocklisted' => false,
            'mark_opt_in' => false,
        ]);

        CollectPageJaunesImportJob::dispatch($job->id, $filters, ! $wizard);

        return (new ImportJobResource($job->fresh()->load('user')))->response()->setStatusCode(202);
    }
}
