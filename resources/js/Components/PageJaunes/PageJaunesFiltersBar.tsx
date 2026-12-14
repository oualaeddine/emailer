import { FormEvent, useEffect, useMemo, useState } from 'react';
import {
    Button,
    Checkbox,
    Combobox,
    Field,
    Input,
    Option,
    OptionGroup,
    makeStyles,
    tokens,
} from '@fluentui/react-components';
import { DismissRegular, SearchRegular } from '@fluentui/react-icons';
import { useText } from '@/Hooks/useText';
import { fetchPageJaunesFilterOptions } from '@/Lib/api/pagejaunes';
import type { PageJaunesFilterOptions, PageJaunesSearchParams } from '@/Lib/types/pagejaunes';

const useStyles = makeStyles({
    form: {
        display: 'flex',
        flexDirection: 'column',
        gap: tokens.spacingVerticalS,
        marginBottom: tokens.spacingVerticalL,
        padding: tokens.spacingVerticalM,
        backgroundColor: tokens.colorNeutralBackground2,
        borderRadius: tokens.borderRadiusMedium,
    },
    topRow: {
        display: 'flex',
        gap: tokens.spacingHorizontalS,
        flexWrap: 'wrap',
        alignItems: 'flex-end',
    },
    searchInput: {
        flexGrow: 1,
        minWidth: '240px',
    },
    filterGrid: {
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))',
        gap: tokens.spacingHorizontalS,
    },
    flagsRow: {
        display: 'flex',
        flexWrap: 'wrap',
        gap: tokens.spacingHorizontalM,
        alignItems: 'center',
    },
});

export const EMPTY_PAGEJAUNES_FILTERS: PageJaunesSearchParams = {
    q: '',
    sector: '',
    sector_ids: [],
    wilaya: '',
    locality: '',
    legal_form: '',
    is_distributor: false,
    is_exporter: false,
    is_importer: false,
    is_producer: false,
    has_email: true,
};

export function hasAnyPageJaunesFilter(filters: PageJaunesSearchParams): boolean {
    return Boolean(
        filters.q?.trim() ||
            filters.sector?.trim() ||
            (filters.sector_ids && filters.sector_ids.length > 0) ||
            filters.wilaya?.trim() ||
            filters.locality?.trim() ||
            filters.legal_form?.trim() ||
            filters.is_distributor ||
            filters.is_exporter ||
            filters.is_importer ||
            filters.is_producer,
    );
}

interface Props {
    value: PageJaunesSearchParams;
    loading: boolean;
    onChange: (next: PageJaunesSearchParams) => void;
    onSearch: (filters: PageJaunesSearchParams) => void;
    onReset: () => void;
    options?: PageJaunesFilterOptions;
    compact?: boolean;
}

export function PageJaunesFiltersBar({
    value,
    loading,
    onChange,
    onSearch,
    onReset,
    options: externalOptions,
    compact = false,
}: Props) {
    const styles = useStyles();
    const t = useText();
    const [fetchedOptions, setFetchedOptions] = useState<PageJaunesFilterOptions>({
        wilayas: [],
        legal_forms: [],
        sector_tree: [],
    });
    const options = externalOptions ?? fetchedOptions;

    useEffect(() => {
        if (externalOptions) return;
        let active = true;
        fetchPageJaunesFilterOptions()
            .then((data) => {
                if (active) setFetchedOptions(data);
            })
            .catch(() => {
                // Graceful degradation when source DB is unreachable.
            });
        return () => {
            active = false;
        };
    }, [externalOptions]);

    const filteredWilayas = useMemo(() => {
        const needle = (value.wilaya ?? '').trim().toLowerCase();
        if (!needle) return options.wilayas.slice(0, 60);
        return options.wilayas.filter((w) => w.toLowerCase().includes(needle)).slice(0, 60);
    }, [options.wilayas, value.wilaya]);

    const [sectorQuery, setSectorQuery] = useState('');
    const selectedSectorIds = value.sector_ids ?? [];

    const sectorLabels = useMemo(() => {
        const labels = new Map<number, string>();
        for (const group of options.sector_tree) {
            for (const child of group.children) labels.set(child.id, child.label);
        }
        return labels;
    }, [options.sector_tree]);

    const filteredSectorGroups = useMemo(() => {
        const needle = sectorQuery.trim().toLowerCase();
        if (!needle) return options.sector_tree;
        return options.sector_tree
            .map((group) =>
                group.label.toLowerCase().includes(needle)
                    ? group
                    : { ...group, children: group.children.filter((c) => c.label.toLowerCase().includes(needle)) },
            )
            .filter((group) => group.children.length > 0);
    }, [options.sector_tree, sectorQuery]);

    const sectorSummary = selectedSectorIds.map((id) => sectorLabels.get(id) ?? `#${id}`).join(', ');

    const filteredLegalForms = useMemo(() => {
        const needle = (value.legal_form ?? '').trim().toLowerCase();
        if (!needle) return options.legal_forms.slice(0, 40);
        return options.legal_forms.filter((f) => f.toLowerCase().includes(needle)).slice(0, 40);
    }, [options.legal_forms, value.legal_form]);

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        if (!hasAnyPageJaunesFilter(value)) {
            return;
        }
        onSearch(value);
    }

    const canSubmit = hasAnyPageJaunesFilter(value) && !loading;

    return (
        <form className={styles.form} onSubmit={handleSubmit}>
            <div className={styles.topRow}>
                <Input
                    className={styles.searchInput}
                    contentBefore={<SearchRegular />}
                    placeholder={t.pagejaunes.searchPlaceholder}
                    value={value.q ?? ''}
                    onChange={(_, data) => onChange({ ...value, q: data.value })}
                />
                <Button appearance="primary" type="submit" disabled={!canSubmit}>
                    {t.pagejaunes.search}
                </Button>
                {hasAnyPageJaunesFilter(value) && (
                    <Button
                        appearance="subtle"
                        type="button"
                        icon={<DismissRegular />}
                        disabled={loading}
                        onClick={onReset}
                    >
                        {t.pagejaunes.resetFilters}
                    </Button>
                )}
            </div>

            <div className={styles.filterGrid}>
                <Field label={t.pagejaunes.sector}>
                    <Combobox
                        multiselect
                        placeholder={sectorSummary || t.pagejaunes.sectorPlaceholder}
                        title={sectorSummary || undefined}
                        value={sectorQuery}
                        selectedOptions={selectedSectorIds.map(String)}
                        onInput={(e) => setSectorQuery((e.target as HTMLInputElement).value)}
                        onOpenChange={(_, data) => {
                            if (!data.open) setSectorQuery('');
                        }}
                        onOptionSelect={(_, data) =>
                            onChange({ ...value, sector: '', sector_ids: data.selectedOptions.map(Number) })
                        }
                    >
                        {filteredSectorGroups.map((group) => (
                            <OptionGroup key={group.label} label={group.label}>
                                {group.children.map((child) => (
                                    <Option key={child.id} value={String(child.id)} text={child.label}>
                                        {child.label}
                                    </Option>
                                ))}
                            </OptionGroup>
                        ))}
                    </Combobox>
                </Field>

                <Field label={t.pagejaunes.wilaya}>
                    <Combobox
                        freeform
                        placeholder={t.pagejaunes.wilayaPlaceholder}
                        value={value.wilaya ?? ''}
                        selectedOptions={value.wilaya ? [value.wilaya] : []}
                        onInput={(e) => onChange({ ...value, wilaya: (e.target as HTMLInputElement).value })}
                        onOptionSelect={(_, data) => onChange({ ...value, wilaya: data.optionValue ?? '' })}
                    >
                        {filteredWilayas.map((w) => (
                            <Option key={w} value={w}>
                                {w}
                            </Option>
                        ))}
                    </Combobox>
                </Field>

                {!compact && (
                    <Field label={t.pagejaunes.locality}>
                        <Input
                            placeholder={t.pagejaunes.localityPlaceholder}
                            value={value.locality ?? ''}
                            onChange={(_, data) => onChange({ ...value, locality: data.value })}
                        />
                    </Field>
                )}

                {!compact && (
                    <Field label={t.pagejaunes.legalForm}>
                        <Combobox
                            freeform
                            placeholder={t.pagejaunes.legalFormPlaceholder}
                            value={value.legal_form ?? ''}
                            selectedOptions={value.legal_form ? [value.legal_form] : []}
                            onInput={(e) => onChange({ ...value, legal_form: (e.target as HTMLInputElement).value })}
                            onOptionSelect={(_, data) => onChange({ ...value, legal_form: data.optionValue ?? '' })}
                        >
                            {filteredLegalForms.map((f) => (
                                <Option key={f} value={f}>
                                    {f}
                                </Option>
                            ))}
                        </Combobox>
                    </Field>
                )}
            </div>

            <div className={styles.flagsRow}>
                <Checkbox
                    label={t.pagejaunes.distributor}
                    checked={Boolean(value.is_distributor)}
                    onChange={(_, d) => onChange({ ...value, is_distributor: Boolean(d.checked) })}
                />
                <Checkbox
                    label={t.pagejaunes.exporter}
                    checked={Boolean(value.is_exporter)}
                    onChange={(_, d) => onChange({ ...value, is_exporter: Boolean(d.checked) })}
                />
                <Checkbox
                    label={t.pagejaunes.importer}
                    checked={Boolean(value.is_importer)}
                    onChange={(_, d) => onChange({ ...value, is_importer: Boolean(d.checked) })}
                />
                <Checkbox
                    label={t.pagejaunes.producer}
                    checked={Boolean(value.is_producer)}
                    onChange={(_, d) => onChange({ ...value, is_producer: Boolean(d.checked) })}
                />
            </div>
        </form>
    );
}
