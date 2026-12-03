<?php

namespace App\Modules\PageJaunesIntegration\Http\Controllers;

use App\Domain\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Modules\PageJaunesIntegration\Repositories\PageJaunesCompanyRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * Returns distinct wilaya and legal-form labels from the external
 * PageJaunes database for populating search filter controls.
 */
class PageJaunesFilterOptionsController extends Controller
{
    public function __construct(private readonly PageJaunesCompanyRepository $repository)
    {
    }

    /**
     * @return array{data: array{wilayas: list<string>, legal_forms: list<string>}}
     */
    public function __invoke(): array
    {
        Gate::authorize(PermissionName::RecipientsImport->value);

        $options = Cache::remember('pagejaunes.filter_options', now()->addHour(), function () {
            return $this->repository->getFilterOptions();
        });

        return ['data' => $options];
    }
}
