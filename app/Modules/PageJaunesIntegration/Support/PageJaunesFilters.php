<?php

namespace App\Modules\PageJaunesIntegration\Support;

use Illuminate\Http\Request;

/**
 * The Pages Jaunes search filters, read the same way by the search page
 * (GET query string) and by "add all results to a list" (POST body).
 */
final class PageJaunesFilters
{
    /**
     * @return array{
     *     q: string, sector: string, sector_ids: list<int>, wilaya: string, locality: string,
     *     legal_form: string, is_distributor: bool, is_exporter: bool, is_importer: bool,
     *     is_producer: bool, has_email: bool
     * }
     */
    public static function fromRequest(Request $request): array
    {
        $rawSectorIds = $request->input('sector_ids', []);
        if (is_string($rawSectorIds)) {
            $rawSectorIds = $rawSectorIds === '' ? [] : explode(',', $rawSectorIds);
        }

        return [
            'q' => trim((string) $request->input('q', '')),
            'sector' => trim((string) $request->input('sector', '')),
            'sector_ids' => array_values(array_unique(array_filter(array_map('intval', (array) $rawSectorIds)))),
            'wilaya' => trim((string) $request->input('wilaya', '')),
            'locality' => trim((string) $request->input('locality', '')),
            'legal_form' => trim((string) $request->input('legal_form', '')),
            'is_distributor' => $request->boolean('is_distributor'),
            'is_exporter' => $request->boolean('is_exporter'),
            'is_importer' => $request->boolean('is_importer'),
            'is_producer' => $request->boolean('is_producer'),
            'has_email' => $request->boolean('has_email'),
        ];
    }

    /**
     * A real filter is set. `has_email` alone does not count: the UI always sends it,
     * and on its own it would match (and import) every company with an e-mail.
     */
    public static function hasAny(array $filters): bool
    {
        foreach (array_diff_key($filters, ['has_email' => true]) as $value) {
            if ($value !== '' && $value !== [] && $value !== false) {
                return true;
            }
        }

        return false;
    }

    /** Only `q` is set: the search controller keeps its shorter cache key for that case. */
    public static function onlyQuery(array $filters): bool
    {
        return $filters['q'] !== '' && ! self::hasAny(array_diff_key($filters, ['q' => true])) && ! $filters['has_email'];
    }
}
