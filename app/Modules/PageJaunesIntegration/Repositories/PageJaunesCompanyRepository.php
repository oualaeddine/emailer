<?php

namespace App\Modules\PageJaunesIntegration\Repositories;

use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesCompanyDto;
use App\Modules\PageJaunesIntegration\DataTransferObjects\PageJaunesEmailDto;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * docs/06-pagejaunes-integration.md §6.4 — Repository Layer.
 *
 * The ONLY place in the application allowed to query the `pagejaunes`
 * connection. Every method here is read-only (`SELECT` only, enforced by
 * the DB grant in staging/production per docs/28-security.md, and by
 * convention here — no query builder call in this class may be anything
 * other than a select). Always excludes soft-deleted source rows
 * (`deleted_at IS NULL`) per docs/06-pagejaunes-integration.md §6.2.
 */
class PageJaunesCompanyRepository
{
    private const CONNECTION = 'pagejaunes';

    /**
     * @return Collection<int, PageJaunesCompanyDto>
     */
    public function search(string $query, int $limit = 25, int $offset = 0): Collection
    {
        return $this->searchFiltered(['q' => $query], $limit, $offset)['items'];
    }

    /**
     * @param  array{
     *     q?: string|null,
     *     sector?: string|null,
     *     wilaya?: string|null,
     *     locality?: string|null,
     *     legal_form?: string|null,
     *     is_distributor?: bool,
     *     is_exporter?: bool,
     *     is_importer?: bool,
     *     is_producer?: bool,
     *     has_email?: bool,
     * }  $filters
     * @return array{items: Collection<int, PageJaunesCompanyDto>, total: int}
     */
    public function searchFiltered(array $filters, int $limit = 25, int $offset = 0): array
    {
        $queryBuilder = $this->applyFilters($this->baseQuery(), $filters);

        $total = (clone $queryBuilder)->count('companies.id');

        $rows = $queryBuilder
            ->orderBy('companies.company_name')
            ->offset($offset)
            ->limit($limit)
            ->get();

        return [
            'items' => $this->hydrateMany($rows),
            'total' => $total,
        ];
    }

    /**
     * Number of companies matching the same filters as {@see searchFiltered()}.
     */
    public function countFiltered(array $filters): int
    {
        return (int) $this->applyFilters($this->baseQuery(), $filters)->count('companies.id');
    }

    /**
     * Walks every company matching the filters, `$chunkSize` at a time, by keyset on
     * `companies.id` (no OFFSET, no per-page COUNT), so a large result stays cheap.
     *
     * @param  callable(Collection<int, PageJaunesCompanyDto>): void  $callback
     */
    public function eachFilteredChunk(array $filters, int $chunkSize, callable $callback): void
    {
        $lastId = 0;

        do {
            $rows = $this->applyFilters($this->baseQuery(), $filters)
                ->where('companies.id', '>', $lastId)
                ->orderBy('companies.id')
                ->limit($chunkSize)
                ->get();

            if ($rows->isEmpty()) {
                return;
            }

            $lastId = (int) $rows->last()->id;
            $callback($this->hydrateMany($rows));
        } while ($rows->count() === $chunkSize);
    }

    /**
     * Distinct lookup labels for filter dropdowns (wilayas, legal forms) and sector tree.
     *
     * @return array{
     *     wilayas: list<string>,
     *     legal_forms: list<string>,
     *     sector_tree: list<array{label: string, children: list<array{id: int, code: string, label: string}>}>
     * }
     */
    public function getFilterOptions(): array
    {
        $wilayas = [];
        $legalForms = [];
        $sectorTree = [];

        try {
            $wilayas = DB::connection(self::CONNECTION)
                ->table('wilayas')
                ->whereNotNull('description_fr')
                ->where('description_fr', '!=', '')
                ->distinct()
                ->orderBy('description_fr')
                ->pluck('description_fr')
                ->map(fn ($v) => (string) $v)
                ->values()
                ->all();

            $legalForms = DB::connection(self::CONNECTION)
                ->table('legal_forms')
                ->whereNotNull('label')
                ->where('label', '!=', '')
                ->distinct()
                ->orderBy('label')
                ->pluck('label')
                ->map(fn ($v) => (string) $v)
                ->values()
                ->all();
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            $sectors = DB::connection(self::CONNECTION)
                ->table('sectors')
                ->whereNull('deleted_at')
                ->orderBy('proof')
                ->orderBy('description')
                ->get(['id', 'code', 'description', 'proof']);

            $grouped = [];
            foreach ($sectors as $row) {
                $group = trim((string) ($row->proof ?? ''));
                if ($group === '' || strtolower($group) === 'undefined') {
                    $group = 'Autres';
                }
                $grouped[$group][] = [
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'label' => (string) $row->description,
                ];
            }

            ksort($grouped);
            foreach ($grouped as $label => $children) {
                $sectorTree[] = ['label' => $label, 'children' => $children];
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return [
            'wilayas' => $wilayas,
            'legal_forms' => $legalForms,
            'sector_tree' => $sectorTree,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters($queryBuilder, array $filters)
    {
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $queryBuilder->where(function ($sub) use ($q): void {
                $sub->where('companies.company_name', 'like', "%{$q}%")
                    ->orWhere('companies.abv_company_name', 'like', "%{$q}%")
                    ->orWhere('companies.code', $q)
                    ->orWhere('companies.about', 'like', "%{$q}%");
            });
        }

        $sector = trim((string) ($filters['sector'] ?? ''));
        if ($sector !== '') {
            $queryBuilder->where(function ($sub) use ($sector): void {
                $sub->where('companies.about', 'like', "%{$sector}%")
                    ->orWhere('companies.company_name', 'like', "%{$sector}%")
                    ->orWhere('companies.abv_company_name', 'like', "%{$sector}%")
                    ->orWhere('companies.code', 'like', "%{$sector}%");
            });
        }

        $sectorIds = array_values(array_unique(array_filter(array_map('intval', (array) ($filters['sector_ids'] ?? [])))));
        if ($sectorIds !== []) {
            $queryBuilder->whereExists(function ($sub) use ($sectorIds): void {
                $sub->selectRaw('1')
                    ->from('sectors_companies')
                    ->whereColumn('sectors_companies.company_id', 'companies.id')
                    ->whereIn('sectors_companies.sector_id', $sectorIds)
                    ->whereNull('sectors_companies.deleted_at');
            });
        }

        $wilaya = trim((string) ($filters['wilaya'] ?? ''));
        if ($wilaya !== '') {
            $queryBuilder->where('wilayas.description_fr', 'like', "%{$wilaya}%");
        }

        $locality = trim((string) ($filters['locality'] ?? ''));
        if ($locality !== '') {
            $queryBuilder->where('localities.description_fr', 'like', "%{$locality}%");
        }

        $legalForm = trim((string) ($filters['legal_form'] ?? ''));
        if ($legalForm !== '') {
            $queryBuilder->where('legal_forms.label', 'like', "%{$legalForm}%");
        }

        if (! empty($filters['is_distributor'])) {
            $queryBuilder->where('companies.distributor', 1);
        }
        if (! empty($filters['is_exporter'])) {
            $queryBuilder->where('companies.exportation', 1);
        }
        if (! empty($filters['is_importer'])) {
            $queryBuilder->where('companies.importation', 1);
        }
        if (! empty($filters['is_producer'])) {
            $queryBuilder->where('companies.producer', 1);
        }

        if (! empty($filters['has_email'])) {
            $queryBuilder->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('emails')
                    ->whereColumn('emails.company_id', 'companies.id')
                    ->whereNull('emails.deleted_at');
            });
        }

        return $queryBuilder;
    }

    public function findByExternalId(int $companyId): ?PageJaunesCompanyDto
    {
        $row = $this->baseQuery()->where('companies.id', $companyId)->first();

        return $row ? $this->hydrateMany(collect([$row]))->first() : null;
    }

    /**
     * Cursor-paginated sweep for the scheduled bulk sync job
     * (docs/06-pagejaunes-integration.md §6.5).
     *
     * @return Collection<int, PageJaunesCompanyDto>
     */
    public function fetchBatch(int $sinceId, int $limit = 500): Collection
    {
        $rows = $this->baseQuery()
            ->where('companies.id', '>', $sinceId)
            ->orderBy('companies.id')
            ->limit($limit)
            ->get();

        return $this->hydrateMany($rows);
    }

    private function baseQuery()
    {
        return DB::connection(self::CONNECTION)
            ->table('companies')
            ->leftJoin('companies_details', 'companies_details.company_id', '=', 'companies.id')
            ->leftJoin('legal_forms', 'legal_forms.id', '=', 'companies.legal_form_id')
            ->leftJoin('countries', 'countries.id', '=', 'companies.countrie_id')
            ->leftJoin('wilayas', 'wilayas.id', '=', 'companies.wilaya_id')
            ->leftJoin('localities', 'localities.id', '=', 'companies.localitie_id')
            ->whereNull('companies.deleted_at')
            ->select([
                'companies.id',
                'companies.code',
                'companies.company_name',
                'companies.abv_company_name',
                'companies.slug',
                'companies.Address as address',
                'companies.about',
                'companies.distributor',
                'companies.exportation',
                'companies.importation',
                'companies.producer',
                'companies.customer',
                'companies.main_picture',
                'companies.created_at',
                'companies.deleted_at',
                'legal_forms.label as legal_form_label',
                'countries.country as country_label',
                'wilayas.description_fr as wilaya_label',
                'localities.description_fr as locality_label',
                'companies_details.nb_employee',
                'companies_details.facebook',
                'companies_details.facebook_name',
                'companies_details.linkedin',
                'companies_details.linkedin_name',
                'companies_details.instagram',
                'companies_details.instagram_name',
                'companies_details.youtube',
                'companies_details.youtube_name',
                'companies_details.tiktok',
                'companies_details.tiktok_name',
                'companies_details.twitter',
                'companies_details.twitter_name',
                'companies_details.popup_image',
                'companies_details.ad_banner',
                'companies_details.geo_x',
                'companies_details.geo_y',
            ]);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, PageJaunesCompanyDto>
     */
    private function hydrateMany(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $companyIds = $rows->pluck('id')->all();

        $emailsByCompany = DB::connection(self::CONNECTION)
            ->table('emails')
            ->whereIn('company_id', $companyIds)
            ->whereNull('deleted_at')
            ->get()
            ->groupBy('company_id');

        return $rows->map(function (object $row) use ($emailsByCompany): PageJaunesCompanyDto {
            $emails = ($emailsByCompany->get($row->id) ?? collect())
                ->map(fn (object $e) => new PageJaunesEmailDto(externalId: (int) $e->id, email: $e->mail))
                ->values()
                ->all();

            return new PageJaunesCompanyDto(
                externalId: (int) $row->id,
                code: $row->code,
                companyName: $row->company_name,
                abvCompanyName: $row->abv_company_name,
                slug: $row->slug,
                legalFormLabel: $row->legal_form_label,
                countryLabel: $row->country_label,
                wilayaLabel: $row->wilaya_label,
                localityLabel: $row->locality_label,
                address: $row->address,
                about: $row->about,
                isDistributor: (bool) $row->distributor,
                isExporter: (bool) $row->exportation,
                isImporter: (bool) $row->importation,
                isProducer: (bool) $row->producer,
                isCustomer: (bool) $row->customer,
                nbEmployee: $row->nb_employee,
                mainPictureUrl: $row->main_picture,
                sourceCreatedAt: $row->created_at ? new \DateTimeImmutable($row->created_at) : null,
                sourceDeletedAt: $row->deleted_at ? new \DateTimeImmutable($row->deleted_at) : null,
                emails: $emails,
                rawSourceData: (array) $row,
            );
        });
    }
}
