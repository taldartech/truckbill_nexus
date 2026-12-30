import { router } from '@inertiajs/react';
import { Loader2, Send } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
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
import { Label } from '@/components/ui/label';
import { useExternalChannels } from '@/lib/whatsapp-availability';
import type { ExternalChannel } from '@/lib/whatsapp-availability';
import {
    type BookingDetailsPayload,
    type EnquiryWorkspaceData,
    type QuotationCommContext,
    renderCommunicationTemplate,
} from './types';

type ChannelKey = ExternalChannel;

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    enquiry: EnquiryWorkspaceData;
    bookingDetails: BookingDetailsPayload;
    commContext: QuotationCommContext;
    storeUrl: string;
};

const CHANNEL_LABELS: Record<ChannelKey, string> = {
    whatsapp: 'WhatsApp',
    sms: 'SMS',
    email: 'Email',
};

export function RequestPendingDetailsDialog({
    open,
    onOpenChange,
    enquiry,
    bookingDetails,
    commContext,
    storeUrl,
}: Props) {
    const requestableFields = useMemo(
        () =>
            bookingDetails.requestable_fields ??
            bookingDetails.readiness?.requestable_pending_fields ?? [
                { key: 'truck_number', label: 'Truck Number / Registration' },
                { key: 'driver_name', label: 'Driver Name' },
                { key: 'driver_mobile', label: 'Driver Mobile Number' },
                {
                    key: 'vehicle_rc',
                    label: 'Vehicle Registration (RC) Details',
                },
                {
                    key: 'reporting_eta',
                    label: 'Expected Vehicle Reporting Date & Time',
                },
                {
                    key: 'supporting_documents',
                    label: 'Applicable Driver / Vehicle Documents',
                },
            ],
        [
            bookingDetails.requestable_fields,
            bookingDetails.readiness?.requestable_pending_fields,
        ],
    );

    const channels = useExternalChannels();
    const [selectedFields, setSelectedFields] = useState<string[]>([]);
    const [channel, setChannel] = useState<ChannelKey>(() => {
        if (
            commContext.pending_details_channel_availability.whatsapp.available
        ) {
            return 'whatsapp';
        }
        if (commContext.pending_details_channel_availability.email.available) {
            return 'email';
        }
        return 'sms';
    });
    const [templateId, setTemplateId] = useState('');
    const [customMessage, setCustomMessage] = useState('');
    const [confirmStep, setConfirmStep] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const channelTemplates = useMemo(
        () =>
            commContext.pending_details_templates.filter(
                (t) => t.channel === channel,
            ),
        [commContext.pending_details_templates, channel],
    );

    useEffect(() => {
        if (!open) {
            setConfirmStep(false);
            setErrorMessage(null);
            return;
        }
        const suggested =
            bookingDetails.readiness?.suggested_transporter_request_fields ??
            [];
        const missingKeys = (
            bookingDetails.readiness?.missing_fields ?? []
        ).map((m) => (typeof m === 'string' ? m : m.key));
        const preselected = requestableFields
            .filter((f) => {
                if (suggested.includes(f.key)) {
                    return true;
                }
                if (f.key === 'truck_number') {
                    return (
                        !bookingDetails.draft?.vehicle_id ||
                        missingKeys.includes('vehicle_id')
                    );
                }
                if (f.key === 'driver_name' || f.key === 'driver_mobile') {
                    return (
                        !bookingDetails.draft?.driver_party_id ||
                        missingKeys.includes('driver_party_id')
                    );
                }
                return false;
            })
            .map((f) => f.key);
        setSelectedFields(
            preselected.length > 0
                ? preselected
                : ['truck_number', 'driver_name', 'driver_mobile'],
        );
    }, [
        open,
        bookingDetails.draft?.vehicle_id,
        bookingDetails.draft?.driver_party_id,
        bookingDetails.readiness?.missing_fields,
        bookingDetails.readiness?.suggested_transporter_request_fields,
        requestableFields,
    ]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const selectedLabels = requestableFields
            .filter((f) => selectedFields.includes(f.key))
            .map((f) => f.label)
            .join(', ');

        const tpl =
            channelTemplates.find((t) => t.id === templateId) ??
            channelTemplates[0] ??
            null;
        if (tpl) {
            setTemplateId(tpl.id);
            setCustomMessage(
                renderCommunicationTemplate(tpl.body, {
                    ...commContext.variables,
                    agreed_freight:
                        bookingDetails.finalized_quotation?.agreed_freight ??
                        bookingDetails.finalized_quotation?.quoted_freight ??
                        '',
                    requested_fields:
                        selectedLabels || 'Vehicle & Driver details',
                    requested_details:
                        selectedLabels || 'Vehicle & Driver details',
                    route: `${commContext.variables.from_station} to ${commContext.variables.to_station}`,
                }),
            );
        } else {
            const v = commContext.variables;
            setCustomMessage(
                `Enquiry ${enquiry.enquiry_number} Confirmed (${v.from_station ?? 'Origin'} to ${v.to_station ?? 'Destination'}). Please share pending booking details: ${selectedLabels || 'Truck Number, Driver Name, Driver Mobile Number'}. Contact: ${v.company_contact ?? v.company_name ?? ''}`,
            );
        }
    }, [
        open,
        channel,
        templateId,
        channelTemplates,
        selectedFields,
        requestableFields,
        commContext.variables,
        bookingDetails.finalized_quotation,
        enquiry.enquiry_number,
    ]);

    const toggleField = (key: string) => {
        setSelectedFields((prev) =>
            prev.includes(key) ? prev.filter((k) => k !== key) : [...prev, key],
        );
    };

    const handleSend = () => {
        setSubmitting(true);
        setErrorMessage(null);

        router.post(
            storeUrl,
            {
                channel,
                requested_fields: selectedFields,
                template_id: templateId || null,
                message: customMessage,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSubmitting(false);
                    onOpenChange(false);
                },
                onError: (errors) => {
                    setSubmitting(false);
                    const first = Object.values(errors)[0];
                    setErrorMessage(
                        typeof first === 'string'
                            ? first
                            : 'Could not send pending details request.',
                    );
                },
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-xl">
                <DialogHeader>
                    <DialogTitle>
                        {confirmStep
                            ? 'Confirm Pending Details Request'
                            : 'Request Pending Booking Details'}
                    </DialogTitle>
                    <DialogDescription>
                        Request missing vehicle and driver details from{' '}
                        <strong>
                            {bookingDetails.finalized_quotation
                                ?.transporter_name ?? 'Finalized Transporter'}
                        </strong>
                        . Confidential customer freight is never shared.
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
                            <Label>Fields to Request from Transporter</Label>
                            <div className="grid gap-2 rounded-md border p-3 sm:grid-cols-2">
                                {requestableFields.map((field) => (
                                    <label
                                        key={field.key}
                                        className="flex cursor-pointer items-center gap-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={selectedFields.includes(
                                                field.key,
                                            )}
                                            onCheckedChange={() =>
                                                toggleField(field.key)
                                            }
                                        />
                                        <span>{field.label}</span>
                                    </label>
                                ))}
                            </div>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label htmlFor="pending-details-channel">
                                    Communication Channel
                                </Label>
                                <select
                                    id="pending-details-channel"
                                    value={channel}
                                    onChange={(e) =>
                                        setChannel(e.target.value as ChannelKey)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {channels.map((ch) => (
                                        <option
                                            key={ch}
                                            value={ch}
                                            disabled={
                                                !commContext
                                                    .pending_details_channel_availability[
                                                    ch
                                                ].available
                                            }
                                        >
                                            {CHANNEL_LABELS[ch]}
                                            {commContext
                                                .pending_details_channel_availability[
                                                ch
                                            ].available
                                                ? ''
                                                : ' (Unavailable)'}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="pending-details-template">
                                    Template
                                </Label>
                                <select
                                    id="pending-details-template"
                                    value={templateId}
                                    onChange={(e) =>
                                        setTemplateId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    {channelTemplates.length === 0 ? (
                                        <option value="">
                                            Default Pending Details Message
                                        </option>
                                    ) : null}
                                    {channelTemplates.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="pending-details-message">
                                Message Preview
                            </Label>
                            <textarea
                                id="pending-details-message"
                                rows={4}
                                readOnly={channel === 'whatsapp'}
                                value={customMessage}
                                onChange={(e) =>
                                    setCustomMessage(e.target.value)
                                }
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                    </div>
                ) : (
                    <div className="space-y-3 rounded-md border bg-muted/20 p-3 text-sm">
                        <div>
                            <span className="text-xs text-muted-foreground">
                                Recipient
                            </span>
                            <div className="font-semibold">
                                {
                                    bookingDetails.finalized_quotation
                                        ?.transporter_name
                                }{' '}
                                via {CHANNEL_LABELS[channel]}
                            </div>
                        </div>
                        <div>
                            <span className="text-xs text-muted-foreground">
                                Message
                            </span>
                            <div className="mt-1 rounded border bg-background p-2.5 text-xs whitespace-pre-wrap">
                                {customMessage}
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
                                onClick={handleSend}
                            >
                                {submitting ? (
                                    <Loader2 className="mr-2 size-4 animate-spin" />
                                ) : (
                                    <Send className="mr-2 size-4" />
                                )}
                                Confirm & Send Request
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
                                    selectedFields.length === 0 ||
                                    customMessage.trim() === ''
                                }
                                onClick={() => setConfirmStep(true)}
                            >
                                Review Request
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
