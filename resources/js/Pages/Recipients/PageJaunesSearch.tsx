import { useEffect, useMemo, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import {
    Badge,
    Button,
    Card,
    Checkbox,
    Dialog,
    DialogActions,
    DialogBody,
    DialogContent,
    DialogSurface,
    DialogTitle,
    Field,
    Input,
    MessageBar,
    MessageBarBody,
    Spinner,
    Text,
    Title3,
    makeStyles,
    tokens,
} from '@fluentui/react-components';
import { ChevronLeftRegular, ChevronRightRegular, PeopleAddRegular, PeopleListRegular } from '@fluentui/react-icons';
import { AppShell } from '@/Components/Shell/AppShell';
import { PageHelp } from '@/Components/Help/PageHelp';
import {
    EMPTY_PAGEJAUNES_FILTERS,
    PageJaunesFiltersBar,
    hasAnyPageJaunesFilter,
} from '@/Components/PageJaunes/PageJaunesFiltersBar';
import { PageJaunesSectorTree } from '@/Components/PageJaunes/PageJaunesSectorTree';
import { useText } from '@/Hooks/useText';
import { fetchRecipientLists, importErrorMessage } from '@/Lib/api/imports';
import {
    fetchPageJaunesFilterOptions,
    importAllPageJaunesToLists,
    importPageJaunesToLists,
    searchPageJaunes,
} from '@/Lib/api/pagejaunes';
import type { ImportJobV2 } from '@/Lib/types/imports';
import type { ContactList } from '@/Lib/types/lists';
import type {
    PageJaunesCompany,
    PageJaunesFilterOptions,
    PageJaunesImportResult,
    PageJaunesSearchMeta,
    PageJaunesSearchParams,
} from '@/Lib/types/pagejaunes';

const useStyles = makeStyles({
    layout: {
        display: 'grid',
        gridTemplateColumns: '280px minmax(0, 1fr)',
        gap: tokens.spacingHorizontalL,
        alignItems: 'start',
        '@media (max-width: 960px)': {
            gridTemplateColumns: 'minmax(0, 1fr)',
        },
    },
    main: {
        minWidth: 0,
    },
    toolbar: {
        display: 'flex',
        flexWrap: 'wrap',
        alignItems: 'center',
        justifyContent: 'space-between',
        gap: tokens.spacingHorizontalS,
        marginBottom: tokens.spacingVerticalM,
        padding: `${tokens.spacingVerticalS} ${tokens.spacingHorizontalM}`,
        backgroundColor: tokens.colorNeutralBackground2,
        borderRadius: tokens.borderRadiusMedium,
    },
    toolbarLeft: {
        display: 'flex',
        flexWrap: 'wrap',
        alignItems: 'center',
        gap: tokens.spacingHorizontalS,
    },
    toolbarRight: {
        display: 'flex',
        alignItems: 'center',
        gap: tokens.spacingHorizontalS,
    },
    results: {
        display: 'flex',
        flexDirection: 'column',
        gap: tokens.spacingVerticalM,
    },
    card: {
        padding: tokens.spacingVerticalM,
    },
    cardHeader: {
        display: 'flex',
        alignItems: 'flex-start',
        gap: tokens.spacingHorizontalS,
    },
    cardMeta: {
        flex: 1,
    },
    about: {
        marginTop: tokens.spacingVerticalXS,
        color: tokens.colorNeutralForeground2,
    },
    badges: {
        display: 'flex',
        flexWrap: 'wrap',
        gap: tokens.spacingHorizontalXS,
        marginTop: tokens.spacingVerticalXS,
    },
    emails: {
        marginTop: tokens.spacingVerticalS,
        display: 'flex',
        flexDirection: 'column',
        gap: tokens.spacingVerticalXXS,
    },
    pagination: {
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        gap: tokens.spacingHorizontalM,
        marginTop: tokens.spacingVerticalL,
    },
    listBox: {
        display: 'flex',
        flexDirection: 'column',
        maxHeight: '240px',
        overflowY: 'auto',
        marginTop: tokens.spacingVerticalXS,
        marginBottom: tokens.spacingVerticalS,
    },
    banner: {
        marginBottom: tokens.spacingVerticalM,
    },
    listLinks: {
        display: 'inline-flex',
        gap: tokens.spacingHorizontalS,
        marginLeft: tokens.spacingHorizontalS,
    },
});

export default function PageJaunesSearch() {
    const styles = useStyles();
    const t = useText();

    const [filters, setFilters] = useState<PageJaunesSearchParams>(EMPTY_PAGEJAUNES_FILTERS);
    const [options, setOptions] = useState<PageJaunesFilterOptions>({
        wilayas: [],
        legal_forms: [],
        sector_tree: [],
    });
    const [activeFilters, setActiveFilters] = useState<PageJaunesSearchParams | null>(null);
    const [results, setResults] = useState<PageJaunesCompany[]>([]);
    const [meta, setMeta] = useState<PageJaunesSearchMeta>({ current_page: 1, per_page: 25, total: 0, last_page: 1 });
    const [loading, setLoading] = useState(false);
    const [searched, setSearched] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const [selected, setSelected] = useState<Record<number, PageJaunesCompany>>({});
    // Every result of the active filters (all pages), not only the ticked companies.
    const [allResults, setAllResults] = useState(false);
    const [assignOpen, setAssignOpen] = useState(false);
    // 'selected': the ticked companies; 'all': every result of the active filters (background import).
    const [assignMode, setAssignMode] = useState<'selected' | 'all'>('selected');
    const [allStarted, setAllStarted] = useState<ImportJobV2 | null>(null);
    const [lists, setLists] = useState<ContactList[] | null>(null);
    const [listQuery, setListQuery] = useState('');
    const [selectedListIds, setSelectedListIds] = useState<string[]>([]);
    const [newListName, setNewListName] = useState('');
    const [assigning, setAssigning] = useState(false);
    const [assignError, setAssignError] = useState<string | null>(null);
    const [assignSuccess, setAssignSuccess] = useState<PageJaunesImportResult | null>(null);

    useEffect(() => {
        let active = true;
        fetchPageJaunesFilterOptions()
            .then((data) => {
                if (active) setOptions(data);
            })
            .catch(() => {
                // Graceful degradation when source DB is unreachable.
            });
        return () => {
            active = false;
        };
    }, []);

    useEffect(() => {
        if (!assignOpen) return;
        const handle = window.setTimeout(() => {
            fetchRecipientLists(listQuery)
                .then(setLists)
                .catch(() => setLists([]));
        }, 200);
        return () => window.clearTimeout(handle);
    }, [assignOpen, listQuery]);

    async function runSearch(nextFilters: PageJaunesSearchParams, page = 1) {
        setLoading(true);
        setError(null);
        if (nextFilters !== activeFilters) setAllResults(false);
        try {
            const response = await searchPageJaunes({ ...nextFilters, page });
            setResults(response.data);
            setMeta(response.meta);
            setActiveFilters(nextFilters);
            setSearched(true);
        } catch (e) {
            setError(importErrorMessage(e, t.common.genericError));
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
        setError(null);
        setAllResults(false);
    }

    const selectableOnPage = useMemo(() => results.filter((c) => c.emails.length > 0), [results]);
    const allPageSelected =
        selectableOnPage.length > 0 && selectableOnPage.every((c) => selected[c.external_id] !== undefined);

    const selectedCompanies = useMemo(
        () => Object.values(selected).filter((c) => c.emails.length > 0),
        [selected],
    );
    const selectedContacts = useMemo(
        () =>
            selectedCompanies.flatMap((c) =>
                c.emails.map((e) => ({
                    email: e.email,
                    company_name: c.company_name ?? c.abv_company_name,
                    external_id: c.external_id,
                })),
            ),
        [selectedCompanies],
    );

    function toggleCompany(company: PageJaunesCompany, checked: boolean) {
        setSelected((prev) => {
            const next = { ...prev };
            if (checked) {
                next[company.external_id] = company;
            } else {
                delete next[company.external_id];
            }
            return next;
        });
    }

    function toggleSelectPage() {
        setSelected((prev) => {
            const next = { ...prev };
            if (allPageSelected) {
                for (const c of selectableOnPage) {
                    delete next[c.external_id];
                }
            } else {
                for (const c of selectableOnPage) {
                    next[c.external_id] = c;
                }
            }
            return next;
        });
    }

    function openAssign(mode: 'selected' | 'all') {
        setAssignMode(mode);
        setAssignError(null);
        setAssignOpen(true);
    }

    async function handleAssignAll() {
        if (!activeFilters) return;
        setAssigning(true);
        setAssignError(null);
        try {
            const job = await importAllPageJaunesToLists(
                activeFilters,
                selectedListIds,
                newListName.trim() === '' ? null : { name: newListName.trim() },
            );
            setAllStarted(job);
            setAllResults(false);
            setAssignSuccess(null);
            setAssignOpen(false);
            setSelectedListIds([]);
            setNewListName('');
        } catch (e) {
            setAssignError(importErrorMessage(e, t.common.genericError));
        } finally {
            setAssigning(false);
        }
    }

    async function handleAssign() {
        if (assignMode === 'all') {
            await handleAssignAll();
            return;
        }
        if (selectedContacts.length === 0) return;
        setAssigning(true);
        setAssignError(null);
        try {
            const result = await importPageJaunesToLists({
                external_ids: selectedCompanies.map((c) => c.external_id),
                contacts: selectedContacts,
                list_ids: selectedListIds,
                new_list: newListName.trim() === '' ? null : { name: newListName.trim() },
            });
            setAssignSuccess(result);
            setAllStarted(null);
            setAssignOpen(false);
            setSelected({});
            setSelectedListIds([]);
            setNewListName('');
        } catch (e) {
            setAssignError(importErrorMessage(e, t.common.genericError));
        } finally {
            setAssigning(false);
        }
    }

    const hasTargetList = selectedListIds.length > 0 || newListName.trim() !== '';
    const canSubmitAssign =
        !assigning && hasTargetList && (assignMode === 'all' ? activeFilters !== null : selectedContacts.length > 0);
    const totalLabel = meta.total.toLocaleString('fr-FR');

    function handleSectorTreeChange(nextIds: number[]) {
        const nextFilters: PageJaunesSearchParams = { ...filters, sector_ids: nextIds };
        setFilters(nextFilters);
        if (hasAnyPageJaunesFilter(nextFilters)) {
            void runSearch(nextFilters, 1);
        } else {
            setActiveFilters(null);
            setResults([]);
            setMeta({ current_page: 1, per_page: 25, total: 0, last_page: 1 });
            setSearched(false);
            setAllResults(false);
        }
    }

    return (
        <AppShell>
            <Head title={t.pagejaunes.title} />
            <PageHelp topic="pagejaunes-search" title={t.pagejaunes.title} />

            <div className={styles.layout}>
                <PageJaunesSectorTree
                    groups={options.sector_tree}
                    selectedIds={filters.sector_ids ?? []}
                    disabled={loading}
                    onChange={handleSectorTreeChange}
                />
                <div className={styles.main}>
                    <PageJaunesFiltersBar
                        value={filters}
                        loading={loading}
                        options={options}
                        onChange={setFilters}
                        onSearch={(f) => void runSearch(f, 1)}
                        onReset={handleReset}
                    />

            {error && (
                <MessageBar intent="error" className={styles.banner}>
                    <MessageBarBody>{error}</MessageBarBody>
                </MessageBar>
            )}

            {assignSuccess && (
                <MessageBar intent="success" className={styles.banner}>
                    <MessageBarBody>
                        {t.pagejaunes.assignSuccess
                            .replace('{count}', String(assignSuccess.total_contacts))
                            .replace('{lists}', assignSuccess.lists.map((l) => `${l.name} (+${l.added})`).join(', '))}
                        <span className={styles.listLinks}>
                            {assignSuccess.lists.map((l) => (
                                <Link key={l.id} href={`/contacts/lists/${l.id}`}>
                                    {t.pagejaunes.viewList}: {l.name}
                                </Link>
                            ))}
                        </span>
                    </MessageBarBody>
                </MessageBar>
            )}

            {allStarted && (
                <MessageBar intent="success" className={styles.banner}>
                    <MessageBarBody>
                        {t.pagejaunes.addAllStarted.replace('{name}', allStarted.original_filename ?? '')}
                        <span className={styles.listLinks}>
                            <Link href="/contacts/imports">{t.pagejaunes.viewImports}</Link>
                        </span>
                    </MessageBarBody>
                </MessageBar>
            )}

            {(searched || selectedCompanies.length > 0) && !loading && (
                <div className={styles.toolbar}>
                    <div className={styles.toolbarLeft}>
                        {searched && (
                            <Text weight="semibold">
                                {t.pagejaunes.resultsCount.replace('{count}', String(meta.total))}
                            </Text>
                        )}
                        {!allResults && selectableOnPage.length > 0 && (
                            <Button size="small" appearance="subtle" onClick={toggleSelectPage}>
                                {allPageSelected ? t.pagejaunes.clearSelection : t.pagejaunes.selectAllPage}
                            </Button>
                        )}
                        {!allResults && searched && activeFilters && meta.last_page > 1 && (
                            <Button size="small" onClick={() => setAllResults(true)}>
                                {t.pagejaunes.selectAllResults.replace('{count}', totalLabel)}
                            </Button>
                        )}
                        {allResults && (
                            <>
                                <Text size={200}>{t.pagejaunes.allResultsSelected.replace('{count}', totalLabel)}</Text>
                                <Button
                                    size="small"
                                    appearance="subtle"
                                    onClick={() => {
                                        setAllResults(false);
                                        setSelected({});
                                    }}
                                >
                                    {t.pagejaunes.clearSelection}
                                </Button>
                            </>
                        )}
                        {!allResults && selectedCompanies.length > 0 && (
                            <>
                                <Text size={200}>
                                    {t.pagejaunes.selectedSummary
                                        .replace('{companies}', String(selectedCompanies.length))
                                        .replace('{emails}', String(selectedContacts.length))}
                                </Text>
                                <Button size="small" appearance="subtle" onClick={() => setSelected({})}>
                                    {t.pagejaunes.clearSelection}
                                </Button>
                            </>
                        )}
                    </div>
                    <div className={styles.toolbarRight}>
                        {!allResults && searched && activeFilters && meta.total > 0 && (
                            <Button icon={<PeopleAddRegular />} onClick={() => openAssign('all')}>
                                {t.pagejaunes.addAllResults.replace('{count}', totalLabel)}
                            </Button>
                        )}
                        <Button
                            appearance="primary"
                            icon={<PeopleListRegular />}
                            disabled={!allResults && selectedContacts.length === 0}
                            onClick={() => openAssign(allResults ? 'all' : 'selected')}
                        >
                            {t.pagejaunes.assignToList} ({allResults ? totalLabel : selectedContacts.length})
                        </Button>
                    </div>
                </div>
            )}

            {loading && <Spinner label={t.common.loading} />}

            {!loading && searched && results.length === 0 && <Text>{t.pagejaunes.noResults}</Text>}
            {!loading && !searched && <Text>{t.pagejaunes.emptyQuery}</Text>}

            <div className={styles.results}>
                {results.map((company) => {
                    const hasEmails = company.emails.length > 0;
                    const isChecked = allResults ? hasEmails : selected[company.external_id] !== undefined;
                    return (
                        <Card key={company.external_id} className={styles.card}>
                            <div className={styles.cardHeader}>
                                <Checkbox
                                    checked={isChecked}
                                    disabled={allResults || !hasEmails}
                                    aria-label={company.company_name ?? company.abv_company_name ?? company.code}
                                    onChange={(_, d) => toggleCompany(company, Boolean(d.checked))}
                                />
                                <div className={styles.cardMeta}>
                                    <Title3>{company.company_name ?? company.abv_company_name}</Title3>
                                    <Text block>
                                        {[company.legal_form_label, company.locality_label, company.wilaya_label]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </Text>
                                    {company.address && <Text block>{company.address}</Text>}
                                    {company.about && (
                                        <Text block size={200} className={styles.about}>
                                            {company.about}
                                        </Text>
                                    )}
                                    <div className={styles.badges}>
                                        {company.is_distributor && <Badge appearance="tint">{t.pagejaunes.distributor}</Badge>}
                                        {company.is_exporter && <Badge appearance="tint">{t.pagejaunes.exporter}</Badge>}
                                        {company.is_importer && <Badge appearance="tint">{t.pagejaunes.importer}</Badge>}
                                        {company.is_producer && <Badge appearance="tint">{t.pagejaunes.producer}</Badge>}
                                    </div>
                                    <div className={styles.emails}>
                                        {!hasEmails && (
                                            <Badge color="danger" appearance="tint">
                                                {t.pagejaunes.noEmail}
                                            </Badge>
                                        )}
                                        {company.emails.map((email) => (
                                            <Text key={email.external_id}>{email.email}</Text>
                                        ))}
                                    </div>
                                </div>
                            </div>
                        </Card>
                    );
                })}
            </div>

            {!loading && searched && meta.last_page > 1 && activeFilters && (
                <div className={styles.pagination}>
                    <Button
                        icon={<ChevronLeftRegular />}
                        disabled={meta.current_page <= 1}
                        onClick={() => void runSearch(activeFilters, meta.current_page - 1)}
                    >
                        {t.pagejaunes.previous}
                    </Button>
                    <Text>
                        {t.pagejaunes.pageOf
                            .replace('{page}', String(meta.current_page))
                            .replace('{lastPage}', String(meta.last_page))}
                    </Text>
                    <Button
                        icon={<ChevronRightRegular />}
                        iconPosition="after"
                        disabled={meta.current_page >= meta.last_page}
                        onClick={() => void runSearch(activeFilters, meta.current_page + 1)}
                    >
                        {t.pagejaunes.next}
                    </Button>
                </div>
            )}
                </div>
            </div>

            <Dialog open={assignOpen} onOpenChange={(_, d) => !assigning && setAssignOpen(d.open)}>
                <DialogSurface>
                    <DialogBody>
                        <DialogTitle>
                            {assignMode === 'all' ? t.pagejaunes.addAllDialogTitle : t.pagejaunes.assignDialogTitle}
                        </DialogTitle>
                        <DialogContent>
                            <Text block style={{ marginBottom: tokens.spacingVerticalS }}>
                                {assignMode === 'all'
                                    ? t.pagejaunes.addAllDialogBody.replace('{count}', totalLabel)
                                    : t.pagejaunes.assignDialogBody.replace('{emails}', String(selectedContacts.length))}
                            </Text>
                            {assignError && (
                                <MessageBar intent="error" style={{ marginBottom: tokens.spacingVerticalS }}>
                                    <MessageBarBody>{assignError}</MessageBarBody>
                                </MessageBar>
                            )}
                            <Field label={t.imports.wizard.addToLists}>
                                <Input
                                    placeholder={t.common.searchPlaceholder}
                                    value={listQuery}
                                    onChange={(_, d) => setListQuery(d.value)}
                                />
                            </Field>
                            {lists === null && <Spinner label={t.common.loading} />}
                            <div className={styles.listBox}>
                                {(lists ?? []).map((list) => (
                                    <Checkbox
                                        key={list.id}
                                        checked={selectedListIds.includes(list.id)}
                                        label={`${list.name} (${list.contact_count})`}
                                        onChange={(_, d) =>
                                            setSelectedListIds((prev) =>
                                                d.checked ? [...prev, list.id] : prev.filter((id) => id !== list.id),
                                            )
                                        }
                                    />
                                ))}
                            </div>
                            <Field label={t.imports.wizard.createList}>
                                <Input
                                    placeholder={t.imports.wizard.newListName}
                                    value={newListName}
                                    onChange={(_, d) => setNewListName(d.value)}
                                />
                            </Field>
                        </DialogContent>
                        <DialogActions>
                            <Button appearance="secondary" disabled={assigning} onClick={() => setAssignOpen(false)}>
                                {t.common.cancel}
                            </Button>
                            <Button appearance="primary" disabled={!canSubmitAssign} onClick={() => void handleAssign()}>
                                {assigning
                                    ? t.common.loading
                                    : assignMode === 'all'
                                      ? t.pagejaunes.addAllSubmit
                                      : t.pagejaunes.assignSubmit}
                            </Button>
                        </DialogActions>
                    </DialogBody>
                </DialogSurface>
            </Dialog>
        </AppShell>
    );
}
