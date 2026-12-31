import { useForm, useHttp, usePage } from '@inertiajs/react';
import { ExternalLink, FileText, MessageCircle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { formatDisplayDateTime } from '@/lib/dates';
import { prepare, send } from '@/routes/branch/whatsapp/documents';

type Recipient = {
    party_id: string;
    name: string;
    role: string;
    phone: string | null;
    has_consent: boolean;
    problem: string | null;
    last_sent_at: string | null;
    preview: string;
};

type Preparation = {
    document_label: string;
    attachment_name: string;
    recipients: Recipient[];
    language: string;
    languages: string[];
    can_hide_freight: boolean;
    pdf_url: string;
};

type SendForm = {
    party_id: string;
    language: string;
    hide_freight: boolean;
    consent_confirmed: boolean;
    dedupe_key: string;
    document?: string;
};

type Props = {
    subjectType: string;
    subjectId: string;
};

const LANGUAGE_NAMES = new Intl.DisplayNames(['en'], { type: 'language' });

function languageName(code: string): string {
    return LANGUAGE_NAMES.of(code.replace('_', '-')) ?? code;
}

/** The Send option for a print page, which only knows the document's PDF address. */
export function WhatsAppPdfSendButton({ pdfUrl }: { pdfUrl?: string | null }) {
    const match = pdfUrl?.match(/\/print\/([^/]+)\/([^/]+)\/pdf/);

    return match ? (
        <WhatsAppSendButton subjectType={match[1]} subjectId={match[2]} />
    ) : null;
}

export function WhatsAppSendButton({ subjectType, subjectId }: Props) {
    const { workspace } = usePage().props;
    const [open, setOpen] = useState(false);

    if (!workspace?.whatsapp_documents?.includes(subjectType)) {
        return null;
    }

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
                data-testid="whatsapp-send"
            >
                <MessageCircle className="mr-1.5 size-4" aria-hidden />
                Send via WhatsApp
            </Button>
            {open ? (
                <WhatsAppSendDialog
                    subjectType={subjectType}
                    subjectId={subjectId}
                    onClose={() => setOpen(false)}
                />
            ) : null}
        </>
    );
}

function WhatsAppSendDialog({
    subjectType,
    subjectId,
    onClose,
}: Props & { onClose: () => void }) {
    const [details, setDetails] = useState<Preparation | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [language, setLanguage] = useState('en');
    const request = useHttp<Record<string, never>, Preparation>({});
    const form = useForm<SendForm>({
        party_id: '',
        language: 'en',
        hide_freight: false,
        consent_confirmed: false,
        dedupe_key: crypto.randomUUID(),
    });

    const chooseRecipient = (partyId: string) => {
        form.clearErrors();
        form.setData((data) => ({
            ...data,
            party_id: partyId,
            consent_confirmed: false,
            dedupe_key: crypto.randomUUID(),
        }));
    };

    useEffect(() => {
        let active = true;
        const fail = (message: string) => {
            if (active) {
                setLoadError(message);
            }

            return false;
        };
        void request.get(
            prepare.url({ subjectType, subjectId }, { query: { language } }),
            {
                onSuccess: (payload) => {
                    if (!active) {
                        return;
                    }
                    setLoadError(null);
                    setDetails(payload);
                    form.setData((data) => ({
                        ...data,
                        language: payload.language,
                        party_id:
                            data.party_id ||
                            (payload.recipients.find((row) => !row.problem)
                                ?.party_id ??
                                ''),
                    }));
                },
                onError: (errors) => {
                    fail(
                        Object.values(errors)[0] ??
                            'This document cannot be sent over WhatsApp.',
                    );
                },
                onHttpException: () =>
                    fail('Unable to prepare this document. Try again.'),
                onNetworkError: () =>
                    fail('Network error. Check your connection and try again.'),
            },
        );

        return () => {
            active = false;
        };
        // Reload only for a different document or language.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [subjectType, subjectId, language]);

    const recipient = details?.recipients.find(
        (row) => row.party_id === form.data.party_id,
    );
    const pdfUrl =
        details && form.data.hide_freight
            ? `${details.pdf_url}?with_freight=0`
            : details?.pdf_url;
    const error =
        form.errors.party_id ??
        form.errors.consent_confirmed ??
        form.errors.document;

    return (
        <Dialog
            open
            onOpenChange={(next) => {
                if (!next && !form.processing) {
                    onClose();
                }
            }}
        >
            <DialogContent
                className="sm:max-w-lg"
                data-testid="whatsapp-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {details
                            ? `Send ${details.document_label} via WhatsApp`
                            : 'Send via WhatsApp'}
                    </DialogTitle>
                    <DialogDescription>
                        Check the recipient, attachment and message before
                        sending.
                    </DialogDescription>
                </DialogHeader>

                {loadError ? (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                    >
                        {loadError}
                    </p>
                ) : null}

                {!details && !loadError ? (
                    <p
                        role="status"
                        className="flex items-center justify-center gap-2 py-8 text-sm text-muted-foreground"
                    >
                        <Spinner /> Preparing document…
                    </p>
                ) : null}

                {details ? (
                    <form
                        id="whatsapp-send-form"
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(send.url({ subjectType, subjectId }), {
                                preserveScroll: true,
                                onSuccess: onClose,
                            });
                        }}
                    >
                        {details.recipients.length === 0 ? (
                            <p className="rounded-md border px-3 py-2 text-sm">
                                No recipient is saved on this document. Add the
                                party to the document first.
                            </p>
                        ) : (
                            <fieldset className="space-y-2">
                                <legend className="mb-1 text-sm font-medium">
                                    Recipient
                                </legend>
                                {details.recipients.map((row) => (
                                    <label
                                        key={row.party_id}
                                        className={`flex items-start gap-2.5 rounded-md border px-3 py-2 text-sm ${
                                            row.problem
                                                ? 'opacity-70'
                                                : 'cursor-pointer has-checked:border-primary'
                                        }`}
                                    >
                                        <input
                                            type="radio"
                                            name="party_id"
                                            className="mt-1"
                                            value={row.party_id}
                                            disabled={row.problem !== null}
                                            checked={
                                                row.party_id ===
                                                form.data.party_id
                                            }
                                            onChange={() =>
                                                chooseRecipient(row.party_id)
                                            }
                                        />
                                        <span className="min-w-0">
                                            <span className="block font-medium break-words">
                                                {row.name}
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                {row.role} ·{' '}
                                                {row.phone ??
                                                    'No WhatsApp number'}
                                            </span>
                                            {row.problem ? (
                                                <span className="mt-1 block text-xs text-destructive">
                                                    {row.problem}
                                                </span>
                                            ) : null}
                                            {row.last_sent_at ? (
                                                <span className="mt-1 block text-xs text-amber-700 dark:text-amber-400">
                                                    Already sent on{' '}
                                                    {formatDisplayDateTime(
                                                        row.last_sent_at,
                                                    )}
                                                </span>
                                            ) : null}
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                        )}

                        {details.languages.length > 1 ? (
                            <div className="grid gap-1.5">
                                <Label htmlFor="whatsapp-language">
                                    Message language
                                </Label>
                                <select
                                    id="whatsapp-language"
                                    className="h-9 rounded-md border bg-background px-2 text-sm"
                                    value={details.language}
                                    onChange={(event) =>
                                        setLanguage(event.target.value)
                                    }
                                >
                                    {details.languages.map((code) => (
                                        <option key={code} value={code}>
                                            {languageName(code)}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}

                        {recipient ? (
                            <>
                                <div>
                                    <p className="mb-1 text-sm font-medium">
                                        Message
                                    </p>
                                    <div className="space-y-2 rounded-md bg-muted/50 p-3 text-sm">
                                        <a
                                            href={pdfUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="flex items-center gap-2 rounded border bg-background px-3 py-2 font-medium hover:bg-accent"
                                        >
                                            <FileText
                                                className="size-4 shrink-0"
                                                aria-hidden
                                            />
                                            <span className="min-w-0 flex-1 truncate">
                                                {details.attachment_name}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                Preview
                                            </span>
                                            <ExternalLink
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                        </a>
                                        <p className="break-words whitespace-pre-wrap">
                                            {recipient.preview}
                                        </p>
                                    </div>
                                </div>

                                {details.can_hide_freight ? (
                                    <label className="flex items-start gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            className="mt-1"
                                            checked={form.data.hide_freight}
                                            onChange={(event) =>
                                                form.setData(
                                                    'hide_freight',
                                                    event.target.checked,
                                                )
                                            }
                                        />
                                        Hide freight amounts in the PDF
                                    </label>
                                ) : null}

                                {!recipient.has_consent ? (
                                    <label className="flex items-start gap-2 rounded-md border px-3 py-2 text-sm">
                                        <input
                                            type="checkbox"
                                            className="mt-1"
                                            checked={
                                                form.data.consent_confirmed
                                            }
                                            onChange={(event) =>
                                                form.setData(
                                                    'consent_confirmed',
                                                    event.target.checked,
                                                )
                                            }
                                        />
                                        <span>
                                            {recipient.name} has agreed to
                                            receive WhatsApp messages from our
                                            company. This is saved for next
                                            time.
                                        </span>
                                    </label>
                                ) : null}
                            </>
                        ) : null}

                        {error ? (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {error}
                            </p>
                        ) : null}
                    </form>
                ) : null}

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={form.processing}
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        form="whatsapp-send-form"
                        disabled={
                            !recipient ||
                            loadError !== null ||
                            request.processing ||
                            form.processing ||
                            (!recipient.has_consent &&
                                !form.data.consent_confirmed)
                        }
                    >
                        {form.processing ? <Spinner /> : null}
                        Send
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
