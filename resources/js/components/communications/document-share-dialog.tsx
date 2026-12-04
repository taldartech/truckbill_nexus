import { router, useForm } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { useMemo, useState } from 'react';
import type {
    CommunicationChannel,
    CommunicationTemplateOption,
    DocumentCommunicationSummary,
    EligibleDocumentRecipient,
} from '@/components/communications/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type LegacyTemplateOption = {
    id: string;
    name: string;
    channel: string;
    language?: string;
    body?: string;
};

type SummaryProps = {
    summary: DocumentCommunicationSummary;
    triggerLabel?: string;
};

type LegacyProps = {
    summary?: undefined;
    documentLabel: string;
    eventCode: string;
    subjectType: string;
    subjectId: string;
    shareUrl: string;
    consentUrl: string;
    templates: LegacyTemplateOption[];
    availableCreditsMicros?: number;
    defaultContact?: { email?: string; mobile?: string };
    dedupeKey: string;
    triggerLabel?: string;
};

type Props = SummaryProps | LegacyProps;

type ShareFormData = {
    event_code: string;
    channel: CommunicationChannel;
    language: 'en' | 'hi';
    template_id: string;
    subject_type: string;
    subject_id: string;
    consent_subject_type: string;
    consent_subject_id: string;
    recipient_role: string;
    recipient_name: string;
    to_email: string;
    to_mobile: string;
    message_preview: string;
    document_label: string;
    dedupe_key: string;
};

function isSummaryProps(props: Props): props is SummaryProps {
    return props.summary !== undefined;
}

export function DocumentShareDialog(props: Props) {
    const summary = isSummaryProps(props) ? props.summary : undefined;
    const legacy = isSummaryProps(props) ? null : props;

    const documentLabel = summary
        ? summary.document_label
        : (legacy?.documentLabel ?? '');
    const eventCode = summary ? summary.event_code : (legacy?.eventCode ?? '');
    const subjectType = summary
        ? summary.subject_type
        : (legacy?.subjectType ?? '');
    const subjectId = summary ? summary.subject_id : (legacy?.subjectId ?? '');
    const shareUrl = summary ? summary.share_url : (legacy?.shareUrl ?? '');
    const consentUrl = summary
        ? summary.consent_url
        : (legacy?.consentUrl ?? '');
    const legacyTemplates = legacy?.templates;
    const legacyDedupeKey = legacy?.dedupeKey;
    const legacyDefaultEmail = legacy?.defaultContact?.email ?? '';
    const legacyDefaultMobile = legacy?.defaultContact?.mobile ?? '';
    const legacyCredits = legacy?.availableCreditsMicros ?? 0;

    const eligibleRecipients: EligibleDocumentRecipient[] =
        summary?.eligible_recipients ?? [];

    const templates: CommunicationTemplateOption[] = useMemo(
        () =>
            summary?.templates ??
            (legacyTemplates ?? []).map((row) => ({
                id: row.id,
                event_code: eventCode,
                channel: row.channel,
                language: row.language ?? 'en',
                name: row.name,
                subject: null,
                body:
                    row.body ??
                    `Please find the ${documentLabel} attached/shared from TruckBill.`,
                version: 1,
            })),
        [summary?.templates, legacyTemplates, eventCode, documentLabel],
    );

    const [open, setOpen] = useState(false);
    const [channel, setChannel] = useState<CommunicationChannel>('email');
    const [language, setLanguage] = useState<'en' | 'hi'>('en');
    const [selectedRecipientIdx, setSelectedRecipientIdx] = useState<string>(
        eligibleRecipients.length > 0 ? '0' : 'custom',
    );
    const [confirmed, setConfirmed] = useState(false);

    const initialRecipient = eligibleRecipients[0];

    const matchingTemplates = useMemo(
        () =>
            templates.filter(
                (row) =>
                    row.channel === channel &&
                    (row.language === language || !row.language),
            ),
        [templates, channel, language],
    );

    const form = useForm<ShareFormData>({
        event_code: eventCode,
        channel,
        language,
        template_id: matchingTemplates[0]?.id ?? '',
        subject_type: subjectType,
        subject_id: subjectId,
        consent_subject_type:
            initialRecipient?.consent_subject_type ?? subjectType,
        consent_subject_id: initialRecipient?.consent_subject_id ?? subjectId,
        recipient_role: initialRecipient?.role ?? 'customer',
        recipient_name: initialRecipient?.name ?? '',
        to_email: initialRecipient?.email ?? legacyDefaultEmail,
        to_mobile: initialRecipient?.mobile ?? legacyDefaultMobile,
        message_preview:
            matchingTemplates[0]?.body ??
            `Please find ${documentLabel} shared from TruckBill.`,
        document_label: documentLabel,
        dedupe_key:
            legacyDedupeKey ?? `${subjectType}:${subjectId}:${eventCode}:init`,
    });

    if (summary && !summary.can_share) {
        return null;
    }

    const activeRecipient =
        selectedRecipientIdx !== 'custom'
            ? eligibleRecipients[Number(selectedRecipientIdx)]
            : undefined;
    const channelAvail = summary?.channel_availability?.[channel];
    const availableCreditsMicros = summary
        ? (summary.available_credits?.[channel] ?? 0)
        : legacyCredits;
    const requiredCreditsMicros = 1;
    const hasConsent = activeRecipient
        ? activeRecipient.consents[channel]
        : true;
    const providerUnavailable = channelAvail ? !channelAvail.available : false;
    const insufficientCredits =
        summary !== undefined && availableCreditsMicros < requiredCreditsMicros;

    const selectChannel = (next: CommunicationChannel) => {
        setChannel(next);
        const nextTemplates = templates.filter(
            (row) =>
                row.channel === next &&
                (row.language === language || !row.language),
        );
        form.setData((prev) => ({
            ...prev,
            channel: next,
            template_id: nextTemplates[0]?.id ?? '',
            message_preview: nextTemplates[0]?.body ?? prev.message_preview,
        }));
    };

    const selectLanguage = (nextLang: 'en' | 'hi') => {
        setLanguage(nextLang);
        const nextTemplates = templates.filter(
            (row) => row.channel === channel && row.language === nextLang,
        );
        form.setData((prev) => ({
            ...prev,
            language: nextLang,
            template_id: nextTemplates[0]?.id ?? '',
            message_preview: nextTemplates[0]?.body ?? prev.message_preview,
        }));
    };

    const selectRecipient = (idx: string) => {
        setSelectedRecipientIdx(idx);
        if (idx === 'custom') {
            form.setData((prev) => ({
                ...prev,
                consent_subject_type: subjectType,
                consent_subject_id: subjectId,
                recipient_role: 'customer',
                recipient_name: '',
            }));
            return;
        }
        const rec = eligibleRecipients[Number(idx)];
        if (!rec) {
            return;
        }
        form.setData((prev) => ({
            ...prev,
            consent_subject_type: rec.consent_subject_type,
            consent_subject_id: rec.consent_subject_id,
            recipient_role: rec.role,
            recipient_name: rec.name,
            to_email: rec.email ?? '',
            to_mobile: rec.mobile ?? '',
        }));
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    <Send className="mr-1.5 size-3.5" aria-hidden />
                    {props.triggerLabel ?? 'Share document'}
                </Button>
            </DialogTrigger>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>Share {documentLabel}</DialogTitle>
                    <DialogDescription>
                        Select an authorized recipient, communication channel,
                        template, and language before confirming delivery.
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-3">
                    {eligibleRecipients.length > 0 ? (
                        <div className="grid gap-1.5">
                            <Label htmlFor="share-recipient">
                                Eligible recipient
                            </Label>
                            <select
                                id="share-recipient"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={selectedRecipientIdx}
                                onChange={(e) =>
                                    selectRecipient(e.target.value)
                                }
                            >
                                {eligibleRecipients.map((row, idx) => (
                                    <option
                                        key={`${row.role}-${idx}`}
                                        value={String(idx)}
                                    >
                                        {row.label}: {row.name}
                                    </option>
                                ))}
                                <option value="custom">Custom contact</option>
                            </select>
                            {activeRecipient ? (
                                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                    <span>Consent on {channel}:</span>
                                    <WorkspaceStatusBadge
                                        status={
                                            hasConsent ? 'Granted' : 'Pending'
                                        }
                                    />
                                </div>
                            ) : null}
                        </div>
                    ) : null}

                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="share-channel">Channel</Label>
                            <select
                                id="share-channel"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={channel}
                                onChange={(e) =>
                                    selectChannel(
                                        e.target.value as CommunicationChannel,
                                    )
                                }
                            >
                                <option value="email">Email</option>
                                <option value="sms">SMS</option>
                                <option value="whatsapp">WhatsApp</option>
                            </select>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="share-language">Language</Label>
                            <select
                                id="share-language"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={language}
                                onChange={(e) =>
                                    selectLanguage(
                                        e.target.value as 'en' | 'hi',
                                    )
                                }
                            >
                                <option value="en">English</option>
                                <option value="hi">Hindi</option>
                            </select>
                        </div>
                    </div>

                    {channelAvail ? (
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/30 px-3 py-2 text-xs">
                            <span>
                                Provider:{' '}
                                <strong>{channelAvail.provider_key}</strong>
                                {channelAvail.is_sandbox ? ' (Sandbox)' : ''}
                            </span>
                            <WorkspaceStatusBadge
                                status={
                                    channelAvail.available
                                        ? 'Available'
                                        : 'Unavailable'
                                }
                            />
                            {!channelAvail.available && channelAvail.reason ? (
                                <p className="w-full text-destructive">
                                    {channelAvail.reason}
                                </p>
                            ) : null}
                        </div>
                    ) : null}

                    {matchingTemplates.length > 0 ? (
                        <div className="grid gap-1.5">
                            <Label htmlFor="share-template">Template</Label>
                            <select
                                id="share-template"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={form.data.template_id}
                                onChange={(e) => {
                                    const tpl = matchingTemplates.find(
                                        (t) => t.id === e.target.value,
                                    );
                                    form.setData((prev) => ({
                                        ...prev,
                                        template_id: e.target.value,
                                        message_preview:
                                            tpl?.body ?? prev.message_preview,
                                    }));
                                }}
                            >
                                {matchingTemplates.map((row) => (
                                    <option key={row.id} value={row.id}>
                                        {row.name} (v{row.version})
                                    </option>
                                ))}
                            </select>
                        </div>
                    ) : null}

                    {channel === 'email' ? (
                        <div className="grid gap-1.5">
                            <Label htmlFor="share-email">Recipient email</Label>
                            <input
                                id="share-email"
                                type="email"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={form.data.to_email}
                                onChange={(e) =>
                                    form.setData('to_email', e.target.value)
                                }
                            />
                            {form.errors.to_email ? (
                                <p className="text-xs text-destructive">
                                    {form.errors.to_email}
                                </p>
                            ) : null}
                        </div>
                    ) : (
                        <div className="grid gap-1.5">
                            <Label htmlFor="share-mobile">
                                Recipient mobile
                            </Label>
                            <input
                                id="share-mobile"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={form.data.to_mobile}
                                onChange={(e) =>
                                    form.setData('to_mobile', e.target.value)
                                }
                            />
                            {form.errors.to_mobile ? (
                                <p className="text-xs text-destructive">
                                    {form.errors.to_mobile}
                                </p>
                            ) : null}
                        </div>
                    )}

                    <div className="grid gap-1.5">
                        <Label htmlFor="share-preview">Message preview</Label>
                        <textarea
                            id="share-preview"
                            className="min-h-24 rounded-md border bg-background p-2 text-sm"
                            value={form.data.message_preview}
                            onChange={(e) =>
                                form.setData('message_preview', e.target.value)
                            }
                        />
                        {form.errors.message_preview ? (
                            <p className="text-xs text-destructive">
                                {form.errors.message_preview}
                            </p>
                        ) : null}
                    </div>

                    <div className="rounded-md border bg-muted/20 px-3 py-2 text-xs text-muted-foreground">
                        <p>
                            Credits: {requiredCreditsMicros} micros required ·{' '}
                            {availableCreditsMicros} micros available. Attached
                            PDF uses the unified Print Template renderer.
                        </p>
                        {insufficientCredits ? (
                            <p className="mt-1 font-medium text-destructive">
                                Insufficient {channel.toUpperCase()} credits for
                                dispatch.
                            </p>
                        ) : null}
                    </div>

                    <label className="flex items-start gap-2 text-xs">
                        <input
                            type="checkbox"
                            checked={confirmed}
                            onChange={(e) => setConfirmed(e.target.checked)}
                            className="mt-0.5"
                        />
                        <span>
                            I confirm recipient eligibility, consent, and
                            document preview before sending.
                        </span>
                    </label>

                    {(form.errors.channel || form.errors.subject_type) && (
                        <p className="text-xs text-destructive">
                            {form.errors.channel ?? form.errors.subject_type}
                        </p>
                    )}
                </div>

                <DialogFooter className="gap-2 sm:justify-between">
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() =>
                            router.post(
                                consentUrl,
                                {
                                    subject_type:
                                        form.data.consent_subject_type,
                                    subject_id: form.data.consent_subject_id,
                                    channel,
                                },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Record consent
                    </Button>
                    <Button
                        type="button"
                        disabled={
                            form.processing ||
                            !confirmed ||
                            providerUnavailable ||
                            insufficientCredits
                        }
                        onClick={() => {
                            form.transform((data) => ({
                                ...data,
                                dedupe_key:
                                    legacyDedupeKey ??
                                    `${subjectType}:${subjectId}:${data.channel}:${Date.now()}`,
                            }));
                            form.post(shareUrl, {
                                preserveScroll: true,
                                onSuccess: () => {
                                    setConfirmed(false);
                                    setOpen(false);
                                },
                            });
                        }}
                    >
                        Confirm and send
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
