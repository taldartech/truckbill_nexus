import { router } from '@inertiajs/react';
import { Check, Loader2, Search, Send, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    type EnquiryWorkspaceData,
    type QuotationCommContext,
    renderCommunicationTemplate,
    type TransporterSearchOption,
} from './types';

type ChannelKey = 'whatsapp' | 'sms' | 'email';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    enquiry: EnquiryWorkspaceData;
    searchUrl: string;
    storeUrl: string;
    commContext: QuotationCommContext;
};

const CHANNEL_LABELS: Record<ChannelKey, string> = {
    whatsapp: 'WhatsApp',
    sms: 'SMS',
    email: 'Email',
};

export function RequestQuotationsDialog({
    open,
    onOpenChange,
    enquiry,
    searchUrl,
    storeUrl,
    commContext,
}: Props) {
    const [searchQuery, setSearchQuery] = useState('');
    const [page, setPage] = useState(1);
    const [results, setResults] = useState<TransporterSearchOption[]>([]);
    const [totalPages, setTotalPages] = useState(1);
    const [totalCount, setTotalCount] = useState(0);
    const [loading, setLoading] = useState(false);

    const [selectedTransporters, setSelectedTransporters] = useState<
        TransporterSearchOption[]
    >([]);
    const [selectedChannels, setSelectedChannels] = useState<ChannelKey[]>(
        () => {
            const defaults: ChannelKey[] = [];
            if (commContext.channel_availability.whatsapp.available) {
                defaults.push('whatsapp');
            } else if (commContext.channel_availability.email.available) {
                defaults.push('email');
            } else if (commContext.channel_availability.sms.available) {
                defaults.push('sms');
            }
            return defaults;
        },
    );

    const [templateId, setTemplateId] = useState<string>('');
    const [message, setMessage] = useState<string>('');
    const [confirmStep, setConfirmStep] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const availableTemplates = useMemo(() => {
        const primaryChannel = selectedChannels[0] ?? 'whatsapp';
        const filtered = commContext.templates.filter(
            (t) => t.channel === primaryChannel,
        );
        return filtered.length > 0 ? filtered : commContext.templates;
    }, [commContext.templates, selectedChannels]);

    const applyTemplate = useCallback(
        (id: string) => {
            setTemplateId(id);
            const found = commContext.templates.find((t) => t.id === id);
            if (found) {
                setMessage(
                    renderCommunicationTemplate(
                        found.body,
                        commContext.variables,
                    ),
                );
            }
        },
        [commContext.templates, commContext.variables],
    );

    useEffect(() => {
        if (!open) {
            setConfirmStep(false);
            setErrorMessage(null);
            return;
        }

        if (message === '' && availableTemplates.length > 0) {
            applyTemplate(availableTemplates[0].id);
        } else if (message === '') {
            const v = commContext.variables;
            setMessage(
                `Request for Transporter Freight Quotation — Enquiry ${v.enquiry_number ?? enquiry.enquiry_number}: Route ${v.from_station ?? 'Origin'} to ${v.to_station ?? 'Destination'}, Vehicle ${v.vehicle_type ?? 'Required Truck'} (${v.vehicle_quantity ?? '1'}), Goods ${v.goods_description ?? 'Cargo'}, Approx Weight ${v.approx_weight ?? 'TBD'}, Loading Date ${v.loading_date ?? 'TBD'}. Please reply with your freight rate and vehicle availability. Contact: ${v.company_contact ?? v.company_name ?? ''}`,
            );
        }
    }, [
        open,
        availableTemplates,
        applyTemplate,
        commContext.variables,
        enquiry.enquiry_number,
        message,
    ]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();
        const timer = setTimeout(async () => {
            setLoading(true);
            try {
                const url = new URL(searchUrl, window.location.origin);
                if (searchQuery.trim() !== '') {
                    url.searchParams.set('q', searchQuery.trim());
                }
                url.searchParams.set('page', String(page));
                url.searchParams.set('per_page', '8');
                const response = await fetch(url.toString(), {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (response.ok) {
                    const json = (await response.json()) as {
                        data: TransporterSearchOption[];
                        meta: {
                            current_page: number;
                            last_page: number;
                            total: number;
                        };
                    };
                    setResults(json.data ?? []);
                    setTotalPages(Math.max(1, json.meta?.last_page ?? 1));
                    setTotalCount(json.meta?.total ?? 0);
                }
            } catch {
                // Ignore aborted searches
            } finally {
                setLoading(false);
            }
        }, 180);

        return () => {
            controller.abort();
            clearTimeout(timer);
        };
    }, [open, page, searchQuery, searchUrl]);

    const selectedIds = useMemo(
        () => new Set(selectedTransporters.map((t) => t.id)),
        [selectedTransporters],
    );

    const toggleTransporter = (item: TransporterSearchOption) => {
        setSelectedTransporters((prev) =>
            prev.some((p) => p.id === item.id)
                ? prev.filter((p) => p.id !== item.id)
                : [...prev, item],
        );
    };

    const selectAllVisible = () => {
        setSelectedTransporters((prev) => {
            const next = [...prev];
            for (const item of results) {
                if (!next.some((existing) => existing.id === item.id)) {
                    next.push(item);
                }
            }
            return next;
        });
    };

    const toggleChannel = (channel: ChannelKey) => {
        setSelectedChannels((prev) =>
            prev.includes(channel)
                ? prev.filter((c) => c !== channel)
                : [...prev, channel],
        );
    };

    const dispatchCount = selectedTransporters.length * selectedChannels.length;

    const handleSubmit = () => {
        setSubmitting(true);
        setErrorMessage(null);

        router.post(
            storeUrl,
            {
                transporter_party_ids: selectedTransporters.map((t) => t.id),
                channels: selectedChannels,
                template_id: templateId || null,
                message,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSubmitting(false);
                    setSelectedTransporters([]);
                    setConfirmStep(false);
                    onOpenChange(false);
                },
                onError: (errors) => {
                    setSubmitting(false);
                    const first = Object.values(errors)[0];
                    setErrorMessage(
                        typeof first === 'string'
                            ? first
                            : 'Could not queue quotation requests. Check transporter contact, consent, and channel availability.',
                    );
                },
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] max-w-3xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {confirmStep
                            ? 'Confirm Quotation Request'
                            : 'Request Quotations from Transporters'}
                    </DialogTitle>
                    <DialogDescription>
                        {confirmStep
                            ? 'Review selected transporters, channels, and message before queueing requests.'
                            : `Enquiry ${enquiry.enquiry_number} · ${enquiry.route_label}. Select only active Transporter masters; no customer freight or internal pricing is shared.`}
                    </DialogDescription>
                </DialogHeader>

                {errorMessage ? (
                    <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
                        {errorMessage}
                    </div>
                ) : null}

                {!confirmStep ? (
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <Label htmlFor="transporter-search-input">
                                    Search Active Transporters
                                </Label>
                                <div className="flex items-center gap-2">
                                    <span className="text-xs text-muted-foreground">
                                        {totalCount} eligible transporters
                                    </span>
                                    {results.length > 0 ? (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={selectAllVisible}
                                        >
                                            Select visible
                                        </Button>
                                    ) : null}
                                </div>
                            </div>
                            <div className="relative">
                                <Search className="pointer-events-none absolute top-2.5 left-3 size-4 text-muted-foreground" />
                                <Input
                                    id="transporter-search-input"
                                    value={searchQuery}
                                    onChange={(e) => {
                                        setSearchQuery(e.target.value);
                                        setPage(1);
                                    }}
                                    placeholder="Search by transporter name or mobile number..."
                                    className="pl-9"
                                />
                            </div>

                            {selectedTransporters.length > 0 ? (
                                <div className="flex flex-wrap gap-1.5 rounded-md border bg-muted/30 p-2">
                                    {selectedTransporters.map((item) => (
                                        <Badge
                                            key={item.id}
                                            variant="secondary"
                                            className="flex items-center gap-1 pr-1"
                                        >
                                            <span>{item.name}</span>
                                            <button
                                                type="button"
                                                aria-label={`Remove ${item.name}`}
                                                onClick={() =>
                                                    toggleTransporter(item)
                                                }
                                                className="rounded-full p-0.5 hover:bg-muted"
                                            >
                                                <X className="size-3" />
                                            </button>
                                        </Badge>
                                    ))}
                                </div>
                            ) : null}

                            <div className="divide-y rounded-md border">
                                {loading ? (
                                    <div className="flex items-center justify-center gap-2 py-6 text-sm text-muted-foreground">
                                        <Loader2 className="size-4 animate-spin" />
                                        Loading transporters...
                                    </div>
                                ) : results.length === 0 ? (
                                    <div className="py-6 text-center text-sm text-muted-foreground">
                                        No active transporters matched your
                                        search.
                                    </div>
                                ) : (
                                    results.map((item) => {
                                        const checked = selectedIds.has(
                                            item.id,
                                        );
                                        return (
                                            <label
                                                key={item.id}
                                                className="flex cursor-pointer items-center justify-between gap-3 px-3 py-2 hover:bg-muted/40"
                                            >
                                                <div className="flex items-center gap-3">
                                                    <Checkbox
                                                        checked={checked}
                                                        onCheckedChange={() =>
                                                            toggleTransporter(
                                                                item,
                                                            )
                                                        }
                                                    />
                                                    <div>
                                                        <div className="text-sm font-medium">
                                                            {item.name}
                                                        </div>
                                                        <div className="text-xs text-muted-foreground">
                                                            {[
                                                                item.contact_number,
                                                                item.email,
                                                                item.city,
                                                            ]
                                                                .filter(Boolean)
                                                                .join(' · ') ||
                                                                'No contact details'}
                                                        </div>
                                                    </div>
                                                </div>
                                                <div className="flex flex-wrap items-center gap-1">
                                                    {(
                                                        [
                                                            'whatsapp',
                                                            'sms',
                                                            'email',
                                                        ] as ChannelKey[]
                                                    ).map((ch) => {
                                                        const el =
                                                            item.channels[ch];
                                                        return (
                                                            <Badge
                                                                key={ch}
                                                                variant={
                                                                    el.consented
                                                                        ? 'outline'
                                                                        : 'secondary'
                                                                }
                                                                className="text-[11px]"
                                                            >
                                                                {
                                                                    CHANNEL_LABELS[
                                                                        ch
                                                                    ]
                                                                }
                                                                {el.consented
                                                                    ? ' ✓'
                                                                    : el.has_contact
                                                                      ? ' (No consent)'
                                                                      : ' (No contact)'}
                                                            </Badge>
                                                        );
                                                    })}
                                                </div>
                                            </label>
                                        );
                                    })
                                )}
                            </div>

                            {totalPages > 1 ? (
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span>
                                        Page {page} of {totalPages}
                                    </span>
                                    <div className="flex gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={page <= 1}
                                            onClick={() =>
                                                setPage((p) =>
                                                    Math.max(1, p - 1),
                                                )
                                            }
                                        >
                                            Previous
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={page >= totalPages}
                                            onClick={() =>
                                                setPage((p) =>
                                                    Math.min(totalPages, p + 1),
                                                )
                                            }
                                        >
                                            Next
                                        </Button>
                                    </div>
                                </div>
                            ) : null}
                        </div>

                        <div className="grid gap-4 md:grid-cols-2">
                            <div className="space-y-2">
                                <Label>Communication Channels</Label>
                                <div className="space-y-1.5 rounded-md border p-3">
                                    {(
                                        [
                                            'whatsapp',
                                            'sms',
                                            'email',
                                        ] as ChannelKey[]
                                    ).map((ch) => {
                                        const avail =
                                            commContext.channel_availability[
                                                ch
                                            ];
                                        const credits =
                                            commContext.available_credits[ch];
                                        const enabled = avail.available;
                                        return (
                                            <label
                                                key={ch}
                                                className="flex cursor-pointer items-center justify-between gap-2 text-sm"
                                            >
                                                <span className="flex items-center gap-2">
                                                    <Checkbox
                                                        checked={selectedChannels.includes(
                                                            ch,
                                                        )}
                                                        disabled={!enabled}
                                                        onCheckedChange={() =>
                                                            toggleChannel(ch)
                                                        }
                                                    />
                                                    <span>
                                                        {CHANNEL_LABELS[ch]}
                                                    </span>
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {enabled
                                                        ? `Credits: ${(credits / 1_000_000).toFixed(2)}`
                                                        : (avail.reason ??
                                                          'Unavailable')}
                                                </span>
                                            </label>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="quote-req-template">
                                    Message Template
                                </Label>
                                <select
                                    id="quote-req-template"
                                    value={templateId}
                                    onChange={(e) =>
                                        applyTemplate(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {availableTemplates.length === 0 ? (
                                        <option value="">
                                            Default Quotation Request
                                        </option>
                                    ) : null}
                                    {availableTemplates.map((tpl) => (
                                        <option key={tpl.id} value={tpl.id}>
                                            [{CHANNEL_LABELS[tpl.channel]}]{' '}
                                            {tpl.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="quote-req-message">
                                Message Preview (Sanitized — Transporter Details
                                Only)
                            </Label>
                            <textarea
                                id="quote-req-message"
                                rows={5}
                                value={message}
                                onChange={(e) => setMessage(e.target.value)}
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                    </div>
                ) : (
                    <div className="space-y-4">
                        <div className="grid gap-3 rounded-md border bg-muted/30 p-3 text-sm md:grid-cols-3">
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Selected Transporters
                                </div>
                                <div className="font-semibold">
                                    {selectedTransporters.length}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Selected Channels
                                </div>
                                <div className="font-semibold">
                                    {selectedChannels
                                        .map((c) => CHANNEL_LABELS[c])
                                        .join(', ')}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Total Delivery Requests
                                </div>
                                <div className="font-semibold">
                                    {dispatchCount}
                                </div>
                            </div>
                        </div>

                        <div className="space-y-1">
                            <div className="text-xs font-medium text-muted-foreground">
                                Recipients
                            </div>
                            <div className="flex flex-wrap gap-1.5">
                                {selectedTransporters.map((t) => (
                                    <Badge key={t.id} variant="outline">
                                        {t.name}
                                    </Badge>
                                ))}
                            </div>
                        </div>

                        <div className="space-y-1">
                            <div className="text-xs font-medium text-muted-foreground">
                                Message Preview
                            </div>
                            <div className="rounded-md border bg-muted/20 p-3 text-sm whitespace-pre-wrap">
                                {message}
                            </div>
                        </div>
                    </div>
                )}

                <DialogFooter className="gap-2">
                    {confirmStep ? (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={submitting}
                                onClick={() => setConfirmStep(false)}
                            >
                                Back
                            </Button>
                            <Button
                                type="button"
                                disabled={submitting}
                                onClick={handleSubmit}
                            >
                                {submitting ? (
                                    <Loader2 className="mr-2 size-4 animate-spin" />
                                ) : (
                                    <Send className="mr-2 size-4" />
                                )}
                                Confirm & Send Requests
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="button"
                                disabled={
                                    selectedTransporters.length === 0 ||
                                    selectedChannels.length === 0 ||
                                    message.trim() === ''
                                }
                                onClick={() => setConfirmStep(true)}
                            >
                                <Check className="mr-2 size-4" />
                                Review ({selectedTransporters.length})
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
