import axios from 'axios';
import type {
    PageJaunesCompany,
    PageJaunesFilterOptions,
    PageJaunesImportPayload,
    PageJaunesImportResult,
    PageJaunesSearchParams,
    PageJaunesSearchResponse,
} from '@/Lib/types/pagejaunes';
import type { ImportJobV2 } from '@/Lib/types/imports';
import { fetchImportJob, fetchImportPreview } from '@/Lib/api/imports';

function cleanParams(params: PageJaunesSearchParams): Record<string, string | number | boolean> {
    const out: Record<string, string | number | boolean> = {};
    if (params.q && params.q.trim() !== '') out.q = params.q.trim();
    if (params.sector && params.sector.trim() !== '') out.sector = params.sector.trim();
    if (params.sector_ids && params.sector_ids.length > 0) out.sector_ids = params.sector_ids.join(',');
    if (params.wilaya && params.wilaya.trim() !== '') out.wilaya = params.wilaya.trim();
    if (params.locality && params.locality.trim() !== '') out.locality = params.locality.trim();
    if (params.legal_form && params.legal_form.trim() !== '') out.legal_form = params.legal_form.trim();
    if (params.is_distributor) out.is_distributor = 1;
    if (params.is_exporter) out.is_exporter = 1;
    if (params.is_importer) out.is_importer = 1;
    if (params.is_producer) out.is_producer = 1;
    // Only companies with at least one e-mail are ever shown or imported.
    out.has_email = 1;
    if (params.page && params.page > 1) out.page = params.page;
    if (params.per_page) out.per_page = params.per_page;
    return out;
}

/**
 * docs/29-api-specification.md §29.4 — GET /api/v1/pagejaunes/search.
 */
export async function searchPageJaunes(params: PageJaunesSearchParams): Promise<PageJaunesSearchResponse> {
    const response = await axios.get<PageJaunesSearchResponse>('/api/v1/pagejaunes/search', {
        params: cleanParams(params),
    });

    return response.data;
}

export async function searchPageJaunesCompanies(query: string, page = 1): Promise<PageJaunesCompany[]> {
    const res = await searchPageJaunes({ q: query, page });
    return res.data;
}

export async function fetchPageJaunesFilterOptions(): Promise<PageJaunesFilterOptions> {
    const response = await axios.get<{ data: PageJaunesFilterOptions }>('/api/v1/pagejaunes/filters');
    return response.data.data;
}

/**
 * Adds every company matching the filters (all pages) to the lists, as a
 * background Pages Jaunes import. Returns the import job (status `collecting`).
 */
export async function importAllPageJaunesToLists(
    filters: PageJaunesSearchParams,
    listIds: string[],
    newList: { name: string } | null,
): Promise<ImportJobV2> {
    const { page: _page, per_page: _perPage, ...rest } = filters;
    const response = await axios.post<{ data: ImportJobV2 }>('/api/v1/pagejaunes/import-all', {
        ...cleanParams(rest),
        list_ids: listIds,
        new_list: newList,
    });
    return response.data.data;
}

const COLLECT_POLL_MS = 2000;

/**
 * "Select all results" in the import wizard: the server collects the e-mails of every
 * company matching the filters (all pages) in the background, then the import is ready
 * for the mapping step like an uploaded file. Resolves to `null` when `isActive()` turns
 * false (page left) or the collection failed.
 */
export async function createImportFromAllPageJaunes(
    filters: PageJaunesSearchParams,
    isActive: () => boolean,
): Promise<ImportJobV2 | null> {
    const { page: _page, per_page: _perPage, ...rest } = filters;
    const response = await axios.post<{ data: ImportJobV2 }>('/api/v1/pagejaunes/import-all', {
        ...cleanParams(rest),
        wizard: true,
    });

    let job = response.data.data;
    while (job.status === 'collecting') {
        await new Promise((resolve) => window.setTimeout(resolve, COLLECT_POLL_MS));
        if (!isActive()) return null;
        job = await fetchImportJob(job.id);
    }
    if (job.status === 'failed') return null;

    return { ...job, preview: await fetchImportPreview(job.id) };
}

export async function importPageJaunesToLists(payload: PageJaunesImportPayload): Promise<PageJaunesImportResult> {
    const response = await axios.post<{ data: PageJaunesImportResult }>('/api/v1/pagejaunes/import', payload);
    return response.data.data;
}
