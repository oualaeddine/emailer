import { useEffect, useMemo, useRef, useState } from 'react';
import { Badge, Button, Checkbox, Spinner, Text, makeStyles, tokens } from '@fluentui/react-components';
import { useText } from '@/Hooks/useText';
import { createImportFromPageJaunes } from '@/Lib/api/imports';
import { createImportFromAllPageJaunes, searchPageJaunes } from '@/Lib/api/pagejaunes';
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
    meta: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: tokens.spacingHorizontalS },
    selection: { display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: tokens.spacingHorizontalS },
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
    // Every result of the active filters (all pages), not only the ticked companies.
    const [allResults, setAllResults] = useState(false);
    const mounted = useRef(true);

    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);

    async function runSearch(nextFilters: PageJaunesSearchParams, page = 1) {
        setLoading(true);
        if (nextFilters !== activeFilters) setAllResults(false);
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
        setAllResults(false);
    }

    const selectableOnPage = useMemo(() => results.filter((c) => c.emails.length > 0), [results]);
    const allPageSelected =
        selectableOnPage.length > 0 && selectableOnPage.every((c) => selected[c.external_id] !== undefined);

    function toggleSelectPage() {
        setSelected((prev) => {
            const next = { ...prev };
            for (const c of selectableOnPage) {
                if (allPageSelected) {
                    delete next[c.external_id];
                } else {
                    next[c.external_id] = c;
                }
            }
            return next;
        });
    }

    const companies = Object.values(selected).filter((c) => c.emails.length > 0);
    const contacts = companies.flatMap((c) =>
        c.emails.map((e) => ({ email: e.email, company_name: c.company_name ?? c.abv_company_name, external_id: c.external_id })),
    );

    const totalLabel = meta.total.toLocaleString('fr-FR');

    function submit() {
        if (allResults && activeFilters) {
            onSubmit(async () => {
                const job = await createImportFromAllPageJaunes(activeFilters, () => mounted.current);
                if (job === null) throw { response: { data: { message: t.pagejaunes.collectFailed } } };

                return job;
            });

            return;
        }
        onSubmit(() => createImportFromPageJaunes(companies.map((c) => c.external_id), contacts));
    }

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
                    <div className={styles.selection}>
                        <Text size={200}>{t.pagejaunes.resultsCount.replace('{count}', String(meta.total))}</Text>
                        {!allResults && selectableOnPage.length > 0 && (
                            <Button size="small" appearance="subtle" disabled={busy} onClick={toggleSelectPage}>
                                {allPageSelected ? t.pagejaunes.clearSelection : t.pagejaunes.selectAllPage}
                            </Button>
                        )}
                        {!allResults && meta.last_page > 1 && (
                            <Button size="small" disabled={busy} onClick={() => setAllResults(true)}>
                                {t.pagejaunes.selectAllResults.replace('{count}', totalLabel)}
                            </Button>
                        )}
                        {allResults && (
                            <>
                                <Text size={200}>{t.pagejaunes.allResultsSelected.replace('{count}', totalLabel)}</Text>
                                <Button
                                    size="small"
                                    appearance="subtle"
                                    disabled={busy}
                                    onClick={() => {
                                        setAllResults(false);
                                        setSelected({});
                                    }}
                                >
                                    {t.pagejaunes.clearSelection}
                                </Button>
                            </>
                        )}
                        {!allResults && companies.length > 0 && (
                            <>
                                <Text size={200}>
                                    {t.pagejaunes.selectedSummary
                                        .replace('{companies}', String(companies.length))
                                        .replace('{emails}', String(contacts.length))}
                                </Text>
                                {!allPageSelected && (
                                    <Button size="small" appearance="subtle" onClick={() => setSelected({})}>
                                        {t.pagejaunes.clearSelection}
                                    </Button>
                                )}
                            </>
                        )}
                    </div>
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
                            checked={allResults ? company.emails.length > 0 : selected[company.external_id] !== undefined}
                            disabled={allResults || company.emails.length === 0}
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
                    disabled={busy || (!allResults && contacts.length === 0)}
                    onClick={submit}
                >
                    {allResults
                        ? `${t.common.continue} (${t.pagejaunes.resultsCount.replace('{count}', totalLabel)})`
                        : `${t.common.continue} (${contacts.length} ${missingLabels.contactsCount})`}
                </Button>
                {busy && allResults && <Text block size={200}>{t.pagejaunes.collectingAll}</Text>}
            </div>
        </>
    );
}
