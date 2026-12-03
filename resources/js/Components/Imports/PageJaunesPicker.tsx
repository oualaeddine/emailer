import { useState } from 'react';
import { Badge, Button, Checkbox, Spinner, Text, makeStyles, tokens } from '@fluentui/react-components';
import { useText } from '@/Hooks/useText';
import { createImportFromPageJaunes } from '@/Lib/api/imports';
import { searchPageJaunes } from '@/Lib/api/pagejaunes';
import {
    EMPTY_PAGEJAUNES_FILTERS,
    PageJaunesFiltersBar,
} from '@/Components/PageJaunes/PageJaunesFiltersBar';
import type { ImportJobV2 } from '@/Lib/types/imports';
import type { PageJaunesCompany, PageJaunesSearchMeta, PageJaunesSearchParams } from '@/Lib/types/pagejaunes';
import { missingLabels } from '@/Components/Imports/labels';

const useStyles = makeStyles({
    row: { display: 'flex', flexDirection: 'column', padding: tokens.spacingVerticalXS },
    list: { display: 'flex', flexDirection: 'column', maxHeight: '320px', overflowY: 'auto' },
    meta: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: tokens.spacingHorizontalS },
    pager: { display: 'flex', alignItems: 'center', gap: tokens.spacingHorizontalS },
});

interface Props {
    busy: boolean;
    onSubmit: (action: () => Promise<ImportJobV2>) => void;
}

/**
 * PagesJaunes tab of the Fichier step. Uses the same filtered search API as
 * Recipients/PageJaunesSearch.
 */
export function PageJaunesPicker({ busy, onSubmit }: Props) {
    const styles = useStyles();
    const t = useText();
    const [filters, setFilters] = useState<PageJaunesSearchParams>(EMPTY_PAGEJAUNES_FILTERS);
    const [activeFilters, setActiveFilters] = useState<PageJaunesSearchParams | null>(null);
    const [loading, setLoading] = useState(false);
    const [searched, setSearched] = useState(false);
    const [results, setResults] = useState<PageJaunesCompany[]>([]);
    const [meta, setMeta] = useState<PageJaunesSearchMeta>({ current_page: 1, per_page: 25, total: 0, last_page: 1 });
    const [selected, setSelected] = useState<Record<number, PageJaunesCompany>>({});

    async function runSearch(nextFilters: PageJaunesSearchParams, page = 1) {
        setLoading(true);
        try {
            const response = await searchPageJaunes({ ...nextFilters, page });
            setResults(response.data);
            setMeta(response.meta);
            setActiveFilters(nextFilters);
            setSearched(true);
        } finally {
            setLoading(false);
        }
    }

    function handleReset() {
        setFilters(EMPTY_PAGEJAUNES_FILTERS);
        setActiveFilters(null);
        setResults([]);
        setMeta({ current_page: 1, per_page: 25, total: 0, last_page: 1 });
        setSearched(false);
    }

    const companies = Object.values(selected).filter((c) => c.emails.length > 0);
    const contacts = companies.flatMap((c) =>
        c.emails.map((e) => ({ email: e.email, company_name: c.company_name ?? c.abv_company_name, external_id: c.external_id })),
    );

    return (
        <>
            <Text>{t.imports.wizard.pagejaunesLabel}</Text>
            <PageJaunesFiltersBar
                compact
                value={filters}
                loading={loading}
                onChange={setFilters}
                onSearch={(f) => void runSearch(f, 1)}
                onReset={handleReset}
            />
            {loading && <Spinner label={t.common.loading} />}
            {!loading && searched && results.length === 0 && <Text>{t.pagejaunes.noResults}</Text>}
            {!loading && searched && results.length > 0 && (
                <div className={styles.meta}>
                    <Text size={200}>{t.pagejaunes.resultsCount.replace('{count}', String(meta.total))}</Text>
                    {meta.last_page > 1 && activeFilters && (
                        <div className={styles.pager}>
                            <Button
                                size="small"
                                disabled={meta.current_page <= 1}
                                onClick={() => void runSearch(activeFilters, meta.current_page - 1)}
                            >
                                {t.pagejaunes.previous}
                            </Button>
                            <Text size={200}>
                                {t.pagejaunes.pageOf
                                    .replace('{page}', String(meta.current_page))
                                    .replace('{lastPage}', String(meta.last_page))}
                            </Text>
                            <Button
                                size="small"
                                disabled={meta.current_page >= meta.last_page}
                                onClick={() => void runSearch(activeFilters, meta.current_page + 1)}
                            >
                                {t.pagejaunes.next}
                            </Button>
                        </div>
                    )}
                </div>
            )}
            <div className={styles.list}>
                {results.map((company) => (
                    <div key={company.external_id} className={styles.row}>
                        <Checkbox
                            checked={selected[company.external_id] !== undefined}
                            disabled={company.emails.length === 0}
                            label={[company.company_name ?? company.abv_company_name ?? company.code, company.wilaya_label].filter(Boolean).join(' — ')}
                            onChange={(_, d) =>
                                setSelected((s) => {
                                    const next = { ...s };
                                    if (d.checked) {
                                        next[company.external_id] = company;
                                    } else {
                                        delete next[company.external_id];
                                    }
                                    return next;
                                })
                            }
                        />
                        <Text size={200}>
                            {company.emails.length === 0 ? (
                                <Badge color="danger" appearance="tint">
                                    {t.pagejaunes.noEmail}
                                </Badge>
                            ) : (
                                company.emails.map((e) => e.email).join(', ')
                            )}
                        </Text>
                    </div>
                ))}
            </div>
            <div>
                <Button
                    appearance="primary"
                    disabled={busy || contacts.length === 0}
                    onClick={() =>
                        onSubmit(() =>
                            createImportFromPageJaunes(
                                companies.map((c) => c.external_id),
                                contacts,
                            ),
                        )
                    }
                >
                    {t.common.continue} ({contacts.length} {missingLabels.contactsCount})
                </Button>
            </div>
        </>
    );
}
