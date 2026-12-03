/**
 * WP-60 — `web: GET /campaigns/{id}/design` (`can:campaigns.create`): the
 * drag & drop EmailBuilder for a campaign (doc 43 §43.4.4). Loads
 * `GET /campaigns/{id}` and saves with `PUT /campaigns/{id}/design`
 * (`editor_type: dnd`, `design_json`, `html_body` = server-compiled HTML),
 * then returns to `/campaigns/{id}/setup`.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { Button, MessageBar, MessageBarBody, Spinner, Text, makeStyles, tokens } from '@fluentui/react-components';
import { AttachRegular, DismissRegular } from '@fluentui/react-icons';
import { PageHelp } from '@/Components/Help/PageHelp';
import { AppShell } from '@/Components/Shell/AppShell';
import { EmailBuilderLazy, type EmailBuilderSaveResult, type EmailBuilderSource } from '@/Components/Editor/EmailBuilder';
import { useText } from '@/Hooks/useText';
import {
    deleteCampaignAttachment,
    fetchCampaignV2,
    sendCampaignTest,
    uploadCampaignAttachment,
} from '@/Lib/api/campaigns';
import { saveCampaignDesign } from '@/Lib/api/templates';
import type { CampaignV2Detail } from '@/Lib/types/campaigns';

const useStyles = makeStyles({
    attachmentBar: {
        display: 'flex',
        flexWrap: 'wrap',
        alignItems: 'center',
        gap: tokens.spacingHorizontalS,
        padding: `${tokens.spacingVerticalXS} ${tokens.spacingHorizontalM}`,
        marginBottom: tokens.spacingVerticalS,
        backgroundColor: tokens.colorNeutralBackground2,
        borderRadius: tokens.borderRadiusMedium,
    },
    attachmentPill: {
        display: 'inline-flex',
        alignItems: 'center',
        gap: tokens.spacingHorizontalXXS,
        paddingLeft: tokens.spacingHorizontalS,
        paddingRight: tokens.spacingHorizontalXXS,
        paddingTop: '2px',
        paddingBottom: '2px',
        borderRadius: tokens.borderRadiusMedium,
        backgroundColor: tokens.colorBrandBackground2,
        color: tokens.colorBrandForeground2,
        fontSize: tokens.fontSizeBase200,
    },
});

interface Props {
    campaignId: string;
}

export default function CampaignDesign({ campaignId }: Props) {
    const styles = useStyles();
    const t = useText();
    const [campaign, setCampaign] = useState<CampaignV2Detail | null>(null);
    const [source, setSource] = useState<EmailBuilderSource | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [attachmentBusy, setAttachmentBusy] = useState(false);
    const fileInputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        let cancelled = false;
        fetchCampaignV2(campaignId)
            .then((detail) => {
                if (cancelled) {
                    return;
                }
                setCampaign(detail);
                setSource({ design: detail.design_json, html: detail.html_body });
            })
            .catch((err: unknown) => {
                if (cancelled) {
                    return;
                }
                const status = axios.isAxiosError(err) ? err.response?.status : undefined;
                setError(status === 404 ? t.common.notFound : status === 403 ? t.common.forbidden : t.common.genericError);
            });

        return () => {
            cancelled = true;
        };
    }, [campaignId, t]);

    const save = useCallback(
        async ({ design_json, html }: EmailBuilderSaveResult) => {
            const updated = await saveCampaignDesign(campaignId, { editor_type: 'dnd', design_json, html_body: html });
            setCampaign(updated);
        },
        [campaignId],
    );

    const sendTest = useCallback(
        async (emails: string[]) => {
            await sendCampaignTest(campaignId, { emails });
        },
        [campaignId],
    );

    async function handleUpload(files: FileList | null) {
        if (!files || files.length === 0) return;
        setAttachmentBusy(true);
        setError(null);
        try {
            let latest = campaign;
            for (const file of Array.from(files)) {
                latest = await uploadCampaignAttachment(campaignId, file);
            }
            if (latest) setCampaign(latest);
        } catch {
            setError(t.common.genericError);
        } finally {
            setAttachmentBusy(false);
            if (fileInputRef.current) fileInputRef.current.value = '';
        }
    }

    async function handleRemove(attachmentId: string) {
        setAttachmentBusy(true);
        setError(null);
        try {
            setCampaign(await deleteCampaignAttachment(campaignId, attachmentId));
        } catch {
            setError(t.common.genericError);
        } finally {
            setAttachmentBusy(false);
        }
    }

    const name = campaign?.name ?? t.campaignSetup.design.title;
    const attachments = campaign
        ? campaign.attachments && campaign.attachments.length > 0
            ? campaign.attachments
            : campaign.attachment
              ? [campaign.attachment]
              : []
        : [];

    return (
        <AppShell>
            <Head title={`${t.campaignSetup.design.title} — ${name}`} />
            <PageHelp topic="campaign-design" hideHeaderRow />
            {error && (
                <MessageBar intent="error">
                    <MessageBarBody>{error}</MessageBarBody>
                </MessageBar>
            )}
            {!error && (!campaign || !source) && <Spinner label={t.common.loading} />}
            {campaign && source && (
                <>
                    <div className={styles.attachmentBar}>
                        <input
                            ref={fileInputRef}
                            type="file"
                            multiple
                            style={{ display: 'none' }}
                            onChange={(e) => void handleUpload(e.target.files)}
                        />
                        <Button
                            type="button"
                            size="small"
                            appearance="secondary"
                            icon={<AttachRegular />}
                            disabled={attachmentBusy}
                            onClick={() => fileInputRef.current?.click()}
                        >
                            {attachmentBusy ? t.common.loading : t.campaignSetup.settings.attachmentAdd}
                        </Button>
                        {attachments.length === 0 && (
                            <Text size={200}>
                                {t.campaignSetup.settings.attachment} : {t.common.none}
                            </Text>
                        )}
                        {attachments.map((att) => (
                            <span key={att.id} className={styles.attachmentPill}>
                                <span>{att.filename}</span>
                                <Button
                                    type="button"
                                    size="small"
                                    appearance="transparent"
                                    icon={<DismissRegular />}
                                    aria-label={t.common.remove}
                                    disabled={attachmentBusy}
                                    onClick={() => void handleRemove(att.id)}
                                />
                            </span>
                        ))}
                    </div>
                    <EmailBuilderLazy
                        key={campaign.id}
                        name={name}
                        source={source}
                        onSave={save}
                        onExit={() => router.visit(`/campaigns/${campaignId}/setup`)}
                        onSendTest={sendTest}
                    />
                </>
            )}
        </AppShell>
    );
}
