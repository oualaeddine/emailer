<?php

namespace App\Modules\PageJaunesIntegration\Http\Controllers;

use App\Domain\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Modules\PageJaunesIntegration\Http\Resources\PageJaunesCompanyResource;
use App\Modules\PageJaunesIntegration\Repositories\PageJaunesCompanyRepository;
use App\Modules\PageJaunesIntegration\Support\PageJaunesFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * docs/29-api-specification.md §29.4 — GET /api/v1/pagejaunes/search.
 * docs/06-pagejaunes-integration.md §6.9 — 5-minute Redis (cache-store)
 * cache on hot search queries, independent of the persisted company cache.
 */
class PageJaunesSearchController extends Controller
{
    public function __construct(private readonly PageJaunesCompanyRepository $repository)
    {
    }

    public function __invoke(Request $request): array
    {
        Gate::authorize(PermissionName::RecipientsImport->value);

        $filters = PageJaunesFilters::fromRequest($request);

        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));

        if (! PageJaunesFilters::hasAny($filters)) {
            return [
                'data' => [],
                'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1],
            ];
        }

        $onlyQ = PageJaunesFilters::onlyQuery($filters) && $perPage === 25;

        $cacheKey = $onlyQ
            ? 'pagejaunes.search.'.md5($filters['q']).'.'.$page
            : 'pagejaunes.search.'.md5((string) json_encode($filters)).'.'.$page.'.'.$perPage;

        $result = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($filters, $perPage, $page) {
            return $this->repository->searchFiltered($filters, $perPage, ($page - 1) * $perPage);
        });

        $total = (int) $result['total'];
        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'data' => PageJaunesCompanyResource::collection($result['items'])->resolve(),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }
}
