import { useMemo, useState } from 'react';
import { Button, Checkbox, Input, Text, makeStyles, tokens } from '@fluentui/react-components';
import { ChevronDownRegular, ChevronRightRegular, SearchRegular } from '@fluentui/react-icons';
import { useText } from '@/Hooks/useText';
import type { PageJaunesSectorGroup } from '@/Lib/types/pagejaunes';

const useStyles = makeStyles({
    root: {
        display: 'flex',
        flexDirection: 'column',
        gap: tokens.spacingVerticalS,
        padding: tokens.spacingVerticalM,
        backgroundColor: tokens.colorNeutralBackground2,
        borderRadius: tokens.borderRadiusMedium,
        maxHeight: '72vh',
        overflowY: 'auto',
    },
    header: {
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'space-between',
        gap: tokens.spacingHorizontalS,
    },
    group: {
        display: 'flex',
        flexDirection: 'column',
        gap: tokens.spacingVerticalXXS,
    },
    groupHeader: {
        display: 'flex',
        alignItems: 'center',
        gap: tokens.spacingHorizontalXXS,
    },
    children: {
        display: 'flex',
        flexDirection: 'column',
        paddingLeft: tokens.spacingHorizontalL,
    },
});

interface Props {
    groups: PageJaunesSectorGroup[];
    selectedIds: number[];
    onChange: (nextIds: number[]) => void;
    disabled?: boolean;
}

export function PageJaunesSectorTree({ groups, selectedIds, onChange, disabled = false }: Props) {
    const styles = useStyles();
    const t = useText();
    const [collapsed, setCollapsed] = useState<Record<string, boolean>>({});
    const [filter, setFilter] = useState('');

    const selectedSet = useMemo(() => new Set(selectedIds), [selectedIds]);

    const visibleGroups = useMemo(() => {
        const needle = filter.trim().toLowerCase();
        if (!needle) return groups;
        return groups
            .map((g) => ({
                ...g,
                children: g.children.filter(
                    (c) => c.label.toLowerCase().includes(needle) || g.label.toLowerCase().includes(needle),
                ),
            }))
            .filter((g) => g.children.length > 0);
    }, [groups, filter]);

    function toggleGroup(group: PageJaunesSectorGroup, checkAll: boolean) {
        const next = new Set(selectedIds);
        for (const child of group.children) {
            if (checkAll) {
                next.add(child.id);
            } else {
                next.delete(child.id);
            }
        }
        onChange(Array.from(next));
    }

    function toggleSector(id: number, checked: boolean) {
        const next = new Set(selectedIds);
        if (checked) {
            next.add(id);
        } else {
            next.delete(id);
        }
        onChange(Array.from(next));
    }

    return (
        <aside className={styles.root} aria-label={t.pagejaunes.sectorTreeTitle}>
            <div className={styles.header}>
                <Text weight="semibold">{t.pagejaunes.sectorTreeTitle}</Text>
                {selectedIds.length > 0 && (
                    <Button size="small" appearance="subtle" disabled={disabled} onClick={() => onChange([])}>
                        {t.pagejaunes.clearSelection}
                    </Button>
                )}
            </div>

            {groups.length > 0 && (
                <Input
                    size="small"
                    contentBefore={<SearchRegular />}
                    placeholder={t.common.searchPlaceholder}
                    value={filter}
                    onChange={(_, d) => setFilter(d.value)}
                />
            )}

            {visibleGroups.length === 0 && <Text size={200}>{t.pagejaunes.sectorTreeEmpty}</Text>}

            {visibleGroups.map((group) => {
                const isCollapsed = Boolean(collapsed[group.label]) && filter.trim() === '';
                const childIds = group.children.map((c) => c.id);
                const selectedCount = childIds.filter((id) => selectedSet.has(id)).length;
                const allSelected = childIds.length > 0 && selectedCount === childIds.length;
                const someSelected = selectedCount > 0 && selectedCount < childIds.length;

                return (
                    <div key={group.label} className={styles.group}>
                        <div className={styles.groupHeader}>
                            <Button
                                size="small"
                                appearance="transparent"
                                icon={isCollapsed ? <ChevronRightRegular /> : <ChevronDownRegular />}
                                aria-label={group.label}
                                onClick={() => setCollapsed((prev) => ({ ...prev, [group.label]: !prev[group.label] }))}
                            />
                            <Checkbox
                                disabled={disabled}
                                checked={allSelected ? true : someSelected ? 'mixed' : false}
                                label={`${group.label} (${group.children.length})`}
                                onChange={(_, d) => toggleGroup(group, Boolean(d.checked))}
                            />
                        </div>
                        {!isCollapsed && (
                            <div className={styles.children}>
                                {group.children.map((sector) => (
                                    <Checkbox
                                        key={sector.id}
                                        disabled={disabled}
                                        checked={selectedSet.has(sector.id)}
                                        label={sector.label}
                                        onChange={(_, d) => toggleSector(sector.id, Boolean(d.checked))}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                );
            })}
        </aside>
    );
}
