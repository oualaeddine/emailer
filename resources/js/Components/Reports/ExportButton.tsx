import { useState } from 'react';
import { usePage } from '@inertiajs/react';
import {
    Button,
    Checkbox,
    Dialog,
    DialogActions,
    DialogBody,
    DialogContent,
    DialogSurface,
    DialogTitle,
    Field,
    Input,
    Menu,
    MenuButton,
    MenuDivider,
    MenuItem,
    MenuList,
    MenuPopover,
    MenuTrigger,
    Spinner,
    Tooltip,
    makeStyles,
    tokens,
} from '@fluentui/react-components';
import { ArrowDownloadRegular, DocumentPdfRegular } from '@fluentui/react-icons';
import { useText } from '@/Hooks/useText';
import { hasPermission } from '@/Lib/permissions';
import { downloadReportExport, downloadReportPdf, type ReportPdfOptions } from '@/Lib/api/reports';
import { apiErrorMessage } from '@/Components/Campaigns/campaignUi';
import type { ReportTab } from '@/Lib/types/reports';

export interface ExportButtonProps {
    campaignId: string;
    campaignName: string;
    tab: ReportTab;
    onError: (message: string) => void;
}

export interface PdfExportButtonProps {
    campaignId: string;
    campaignName: string;
    onError: (message: string) => void;
}

function campaignFileSlug(campaignName: string, fallback: string): string {
    const slug = campaignName
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-zA-Z0-9]+/g, '-')
        .replace(/^-|-$/g, '')
        .toLowerCase();

    return slug || fallback;
}

/** **Exporter** — CSV of the current tab (`GET report/export?tab=`, `reporting.export`). */
export function ExportButton({ campaignId, campaignName, tab, onError }: ExportButtonProps) {
    const t = useText();
    const { props } = usePage<{ auth: { permissions: string[] } }>();
    const allowed = hasPermission(props.auth?.permissions ?? [], 'reporting.export');
    const [busy, setBusy] = useState(false);

    async function run() {
        setBusy(true);
        const slug = campaignFileSlug(campaignName, campaignId);
        try {
            await downloadReportExport(campaignId, tab, `rapport-${slug}-${tab}.csv`);
        } catch (error) {
            onError(apiErrorMessage(error));
        } finally {
            setBusy(false);
        }
    }

    return (
        <Tooltip content={allowed ? t.campaignReport.exportTab : t.common.forbidden} relationship="description">
            <Button
                icon={busy ? <Spinner size="extra-tiny" /> : <ArrowDownloadRegular />}
                disabledFocusable={!allowed}
                disabled={busy}
                onClick={() => void run()}
            >
                {t.campaignReport.export}
            </Button>
        </Tooltip>
    );
}

const PDF_SECTIONS: ReportTab[] = ['overview', 'deliverability', 'opens', 'clicks', 'unsubscriptions'];

const usePdfStyles = makeStyles({
    surface: { maxWidth: '520px' },
    form: { display: 'flex', flexDirection: 'column', gap: tokens.spacingVerticalM },
    hint: { color: tokens.colorNeutralForeground3 },
    sections: { display: 'flex', flexDirection: 'column' },
});

/**
 * **Rapport PDF** ▾ — branded PDF performance report (`GET report/pdf`, `reporting.export`):
 * full report, one-page summary, or a custom choice of parts (docs/superpowers/specs/2026-12-14-campaign-pdf-full-report-design.md §5).
 */
export function PdfExportButton({ campaignId, campaignName, onError }: PdfExportButtonProps) {
    const t = useText();
    const styles = usePdfStyles();
    const { props } = usePage<{ auth: { permissions: string[] } }>();
    const permissions = props.auth?.permissions ?? [];
    const allowed = hasPermission(permissions, 'reporting.export');
    const canSeeContacts = hasPermission(permissions, 'recipients.view');
    const [busy, setBusy] = useState(false);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [sections, setSections] = useState<ReportTab[]>(PDF_SECTIONS);
    const [includeContacts, setIncludeContacts] = useState(false);
    const [organization, setOrganization] = useState('');
    const m = t.campaignReport.pdfMenu;

    async function run(options: ReportPdfOptions): Promise<boolean> {
        setBusy(true);
        const slug = campaignFileSlug(campaignName, campaignId);
        try {
            await downloadReportPdf(campaignId, `rapport-${slug}.pdf`, options);

            return true;
        } catch (error) {
            onError(apiErrorMessage(error));

            return false;
        } finally {
            setBusy(false);
        }
    }

    async function runCustom() {
        const done = await run({
            // No part ticked = the summary page alone (an empty list would mean "all" to the API).
            sections: sections.length === 0 ? 'summary' : sections,
            includeContacts: includeContacts && canSeeContacts,
            organization,
        });
        if (done) {
            setDialogOpen(false);
        }
    }

    function toggleSection(section: ReportTab, checked: boolean) {
        setSections((previous) =>
            checked ? PDF_SECTIONS.filter((s) => s === section || previous.includes(s)) : previous.filter((s) => s !== section),
        );
    }

    const icon = busy ? <Spinner size="extra-tiny" /> : <DocumentPdfRegular />;

    if (!allowed) {
        return (
            <Tooltip content={t.common.forbidden} relationship="description">
                <Button icon={<DocumentPdfRegular />} disabledFocusable>
                    {t.campaignReport.exportPdf}
                </Button>
            </Tooltip>
        );
    }

    return (
        <>
            <Menu>
                <MenuTrigger disableButtonEnhancement>
                    <Tooltip content={t.campaignReport.exportPdfTooltip} relationship="description">
                        <MenuButton icon={icon} disabled={busy}>
                            {t.campaignReport.exportPdf}
                        </MenuButton>
                    </Tooltip>
                </MenuTrigger>
                <MenuPopover>
                    <MenuList>
                        <MenuItem secondaryContent={m.fullHint} onClick={() => void run({ sections: 'all' })}>
                            {m.full}
                        </MenuItem>
                        <MenuItem secondaryContent={m.summaryHint} onClick={() => void run({ sections: 'summary' })}>
                            {m.summary}
                        </MenuItem>
                        <MenuDivider />
                        <MenuItem onClick={() => setDialogOpen(true)}>{m.customize}</MenuItem>
                    </MenuList>
                </MenuPopover>
            </Menu>
            <Dialog open={dialogOpen} onOpenChange={(_, data) => !data.open && !busy && setDialogOpen(false)}>
                <DialogSurface className={styles.surface}>
                    <DialogBody>
                        <DialogTitle>{m.dialogTitle}</DialogTitle>
                        <DialogContent className={styles.form}>
                            <Field label={m.sectionsLabel} hint={m.summaryAlways}>
                                <div className={styles.sections}>
                                    {PDF_SECTIONS.map((section) => (
                                        <Checkbox
                                            key={section}
                                            label={t.campaignReport.tabs[section]}
                                            checked={sections.includes(section)}
                                            onChange={(_, data) => toggleSection(section, data.checked === true)}
                                        />
                                    ))}
                                </div>
                            </Field>
                            <Tooltip
                                content={m.includeContactsForbidden}
                                relationship="description"
                                visible={canSeeContacts ? false : undefined}
                            >
                                <Checkbox
                                    label={m.includeContacts}
                                    checked={includeContacts && canSeeContacts}
                                    disabled={!canSeeContacts || !sections.includes('unsubscriptions')}
                                    onChange={(_, data) => setIncludeContacts(data.checked === true)}
                                />
                            </Tooltip>
                            <Field label={m.organization} hint={m.organizationHint}>
                                <Input value={organization} maxLength={255} onChange={(_, data) => setOrganization(data.value)} />
                            </Field>
                        </DialogContent>
                        <DialogActions>
                            <Button appearance="secondary" disabled={busy} onClick={() => setDialogOpen(false)}>
                                {t.common.cancel}
                            </Button>
                            <Button
                                appearance="primary"
                                disabled={busy}
                                icon={busy ? <Spinner size="tiny" /> : <ArrowDownloadRegular />}
                                onClick={() => void runCustom()}
                            >
                                {t.common.download}
                            </Button>
                        </DialogActions>
                    </DialogBody>
                </DialogSurface>
            </Dialog>
        </>
    );
}
