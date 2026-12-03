import { useState } from 'react';
import { usePage } from '@inertiajs/react';
import { Button, Spinner, Tooltip } from '@fluentui/react-components';
import { ArrowDownloadRegular, DocumentPdfRegular } from '@fluentui/react-icons';
import { useText } from '@/Hooks/useText';
import { hasPermission } from '@/Lib/permissions';
import { downloadReportExport, downloadReportPdf } from '@/Lib/api/reports';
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

/** **Rapport PDF** — Branded PDF performance report (`GET report/pdf`, `reporting.export`). */
export function PdfExportButton({ campaignId, campaignName, onError }: PdfExportButtonProps) {
    const t = useText();
    const { props } = usePage<{ auth: { permissions: string[] } }>();
    const allowed = hasPermission(props.auth?.permissions ?? [], 'reporting.export');
    const [busy, setBusy] = useState(false);

    async function run() {
        setBusy(true);
        const slug = campaignFileSlug(campaignName, campaignId);
        try {
            await downloadReportPdf(campaignId, `rapport-${slug}.pdf`);
        } catch (error) {
            onError(apiErrorMessage(error));
        } finally {
            setBusy(false);
        }
    }

    return (
        <Tooltip content={allowed ? t.campaignReport.exportPdfTooltip : t.common.forbidden} relationship="description">
            <Button
                icon={busy ? <Spinner size="extra-tiny" /> : <DocumentPdfRegular />}
                disabledFocusable={!allowed}
                disabled={busy}
                onClick={() => void run()}
            >
                {t.campaignReport.exportPdf}
            </Button>
        </Tooltip>
    );
}
