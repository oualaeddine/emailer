import axios from 'axios';
import type {
    PageJaunesCompany,
    PageJaunesFilterOptions,
    PageJaunesImportPayload,
    PageJaunesImportResult,
    PageJaunesSearchParams,
    PageJaunesSearchResponse,
} from '@/Lib/types/pagejaunes';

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
    if (params.has_email) out.has_email = 1;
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

export async function importPageJaunesToLists(payload: PageJaunesImportPayload): Promise<PageJaunesImportResult> {
    const response = await axios.post<{ data: PageJaunesImportResult }>('/api/v1/pagejaunes/import', payload);
    return response.data.data;
}
