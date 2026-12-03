export interface PageJaunesEmail {
    external_id: number;
    email: string;
}

export interface PageJaunesCompany {
    external_id: number;
    code: string;
    company_name: string | null;
    abv_company_name: string | null;
    legal_form_label: string | null;
    wilaya_label: string | null;
    locality_label: string | null;
    address: string | null;
    about?: string | null;
    is_distributor: boolean;
    is_exporter: boolean;
    is_importer: boolean;
    is_producer: boolean;
    emails: PageJaunesEmail[];
}

export interface PageJaunesSearchParams {
    q?: string;
    sector?: string;
    sector_ids?: number[];
    wilaya?: string;
    locality?: string;
    legal_form?: string;
    is_distributor?: boolean;
    is_exporter?: boolean;
    is_importer?: boolean;
    is_producer?: boolean;
    has_email?: boolean;
    page?: number;
    per_page?: number;
}

export interface PageJaunesSearchMeta {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
}

export interface PageJaunesSearchResponse {
    data: PageJaunesCompany[];
    meta: PageJaunesSearchMeta;
}

export interface PageJaunesSectorNode {
    id: number;
    code: string;
    label: string;
}

export interface PageJaunesSectorGroup {
    label: string;
    children: PageJaunesSectorNode[];
}

export interface PageJaunesFilterOptions {
    wilayas: string[];
    legal_forms: string[];
    sector_tree: PageJaunesSectorGroup[];
}

export interface PageJaunesImportPayload {
    external_ids: number[];
    contacts?: Array<{
        email: string;
        company_name?: string | null;
        external_id?: number;
    }>;
    list_ids?: string[];
    new_list?: { name: string } | null;
}

export interface PageJaunesImportResult {
    total_contacts: number;
    lists: Array<{
        id: string;
        name: string;
        added: number;
    }>;
}
