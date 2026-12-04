import { router } from '@inertiajs/react';
import {
    CheckCircle2,
    Edit3,
    Plus,
    RefreshCw,
    Send,
    Sparkles,
} from 'lucide-react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate, formatDisplayDateTime } from '@/lib/dates';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';
import { formatInr } from '@/lib/money';
import type {
    EnquiryQuotationItem,
    EnquiryWorkspaceData,
    TransporterRequestItem,
    WorkspaceCapabilities,
} from './types';

type Props = {
    enquiry: EnquiryWorkspaceData;
    capabilities: WorkspaceCapabilities;
    onOpenRequestQuotations: () => void;
    onOpenRecordQuotation: (
        prefill?: { id: string; name: string } | null,
    ) => void;
    onOpenReviseQuotation: (quotation: EnquiryQuotationItem) => void;
    onOpenFinalizeTransporter: (
        quotation: EnquiryQuotationItem,
        isChange: boolean,
    ) => void;
};

export function QuotationComparisonSection({
    enquiry,
    capabilities,
    onOpenRequestQuotations,
    onOpenRecordQuotation,
    onOpenReviseQuotation,
    onOpenFinalizeTransporter,
}: Props) {
    const [resendingLinkId, setResendingLinkId] = useState<string | null>(null);
    const [confirmResendLink, setConfirmResendLink] =
        useState<TransporterRequestItem | null>(null);

    const isClosed = ['converted', 'cancelled', 'rejected'].includes(
        enquiry.status,
    );
    const finalizedQuote =
        enquiry.quotations.find((q) => q.selection_status === 'preferred') ??
        null;

    const handleConfirmResend = () => {
        if (!confirmResendLink) {
            return;
        }
        setResendingLinkId(confirmResendLink.id);
        router.post(
            confirmResendLink.resend_url,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setResendingLinkId(null);
                    setConfirmResendLink(null);
                },
            },
        );
    };

    return (
        <section
            id="quotations"
            className="space-y-4 rounded-xl border bg-card p-5"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-base font-semibold">
                        Transporter Quotations
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        Send quotation requests via WhatsApp/SMS/Email, record
                        received quotations manually, and finalize the agreed
                        transporter.
                    </p>
                </div>

                {!isClosed ? (
                    <div className="flex flex-wrap items-center gap-2">
                        {capabilities.request_quotations ? (
                            <Button
                                type="button"
                                variant="default"
                                size="sm"
                                onClick={onOpenRequestQuotations}
                            >
                                <Send className="mr-1.5 size-3.5" />
                                Request Quotations
                            </Button>
                        ) : null}
                        {capabilities.record_quotations ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => onOpenRecordQuotation(null)}
                            >
                                <Plus className="mr-1.5 size-3.5" />
                                Record Quotation
                            </Button>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {enquiry.transporter_requests.length > 0 ? (
                <div className="space-y-2">
                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Requested Transporters (
                        {enquiry.transporter_requests.length})
                    </h3>
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead className="border-b bg-muted/40 text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Transporter
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Request Date
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Channel
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Delivery Status
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Quotation Status
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {enquiry.transporter_requests.map((req) => (
                                    <tr key={req.id}>
                                        <td className="px-3 py-2">
                                            <div className="font-medium">
                                                {req.transporter_name}
                                            </div>
                                            {req.transporter_contact ? (
                                                <div className="text-xs text-muted-foreground">
                                                    {req.transporter_contact}
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            {formatDisplayDateTime(
                                                req.requested_at,
                                            )}
                                        </td>
                                        <td className="px-3 py-2 uppercase">
                                            <Badge variant="outline">
                                                {req.channel}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2">
                                            <WorkspaceStatusBadge
                                                status={req.delivery_status}
                                            />
                                            {req.delivery_error ? (
                                                <div className="mt-0.5 text-[11px] text-destructive">
                                                    {req.delivery_error}
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            {req.quotation_status}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            <div className="flex justify-end gap-1.5">
                                                {!isClosed &&
                                                !req.has_quotation &&
                                                capabilities.record_quotations ? (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            onOpenRecordQuotation(
                                                                {
                                                                    id: req.transporter_party_id,
                                                                    name: req.transporter_name,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        Record Quotation
                                                    </Button>
                                                ) : null}
                                                {!isClosed &&
                                                capabilities.request_quotations ? (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        disabled={
                                                            resendingLinkId ===
                                                            req.id
                                                        }
                                                        onClick={() =>
                                                            setConfirmResendLink(
                                                                req,
                                                            )
                                                        }
                                                    >
                                                        <RefreshCw className="mr-1 size-3.5" />
                                                        Resend
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            ) : null}

            {confirmResendLink ? (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950">
                    <span>
                        Resend {confirmResendLink.channel.toUpperCase()}{' '}
                        quotation request to{' '}
                        <strong>{confirmResendLink.transporter_name}</strong>?
                        Consent and communication credits apply.
                    </span>
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setConfirmResendLink(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            onClick={handleConfirmResend}
                        >
                            Confirm Resend
                        </Button>
                    </div>
                </div>
            ) : null}

            {enquiry.quotations.length > 0 ? (
                <div className="space-y-2">
                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Quotation Comparison ({enquiry.quotations.length})
                    </h3>
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead className="border-b bg-muted/40 text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Transporter
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Quoted Freight
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Rate Type
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Vehicle Availability
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Quotation Date
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Remarks
                                    </th>
                                    <th className="px-3 py-2 text-left font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {enquiry.quotations.map((quote) => {
                                    const isFinalized =
                                        quote.selection_status === 'preferred';
                                    return (
                                        <tr
                                            key={quote.id}
                                            className={
                                                isFinalized
                                                    ? 'bg-emerald-50/50'
                                                    : quote.is_lowest_comparable
                                                      ? 'bg-sky-50/40'
                                                      : undefined
                                            }
                                        >
                                            <td className="px-3 py-2">
                                                <div className="flex flex-wrap items-center gap-1.5 font-medium">
                                                    <span>
                                                        {quote.transporter_name}
                                                    </span>
                                                    {quote.is_lowest_comparable &&
                                                    capabilities.view_freight ? (
                                                        <Badge className="bg-emerald-600 text-[10px] text-white">
                                                            <Sparkles className="mr-1 size-2.5" />
                                                            Lowest Comparable
                                                        </Badge>
                                                    ) : null}
                                                </div>
                                                {quote.vehicle_type_name ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        Vehicle:{' '}
                                                        {
                                                            quote.vehicle_type_name
                                                        }
                                                    </div>
                                                ) : null}
                                            </td>

                                            <td className="px-3 py-2 text-right font-mono text-sm">
                                                {!capabilities.view_freight ? (
                                                    <span className="text-xs text-muted-foreground">
                                                        Hidden
                                                    </span>
                                                ) : (
                                                    <div>
                                                        <div className="font-semibold">
                                                            {formatInr(
                                                                quote.quoted_freight ??
                                                                    '0',
                                                            )}
                                                        </div>
                                                        {quote.agreed_freight &&
                                                        quote.agreed_freight !==
                                                            quote.quoted_freight ? (
                                                            <div className="text-xs font-semibold text-emerald-700">
                                                                Agreed:{' '}
                                                                {formatInr(
                                                                    quote.agreed_freight,
                                                                )}
                                                            </div>
                                                        ) : null}
                                                        {quote.comparable_total &&
                                                        quote.rate_basis !==
                                                            'fixed_amount' ? (
                                                            <div className="text-[11px] text-muted-foreground">
                                                                Est:{' '}
                                                                {formatInr(
                                                                    quote.comparable_total,
                                                                )}
                                                            </div>
                                                        ) : quote.comparison_note ? (
                                                            <div className="text-[11px] text-amber-700">
                                                                {
                                                                    quote.comparison_note
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                )}
                                            </td>

                                            <td className="px-3 py-2 text-xs">
                                                {freightRateTypeLabel(
                                                    quote.rate_basis,
                                                )}
                                                {quote.rate_semantics ===
                                                'weight_kg'
                                                    ? ' (KG)'
                                                    : quote.rate_semantics ===
                                                        'weight_mt'
                                                      ? ' (MT)'
                                                      : ''}
                                            </td>

                                            <td className="px-3 py-2 text-xs">
                                                {quote.expected_delivery_duration ||
                                                    '—'}
                                            </td>

                                            <td className="px-3 py-2 text-xs">
                                                {formatDisplayDate(
                                                    quote.quotation_date,
                                                )}
                                            </td>

                                            <td className="px-3 py-2 text-xs">
                                                <div>
                                                    {quote.remarks || '—'}
                                                </div>
                                                {quote.revision_count > 0 ? (
                                                    <div className="text-[11px] text-muted-foreground">
                                                        Revised{' '}
                                                        {quote.revision_count}×
                                                    </div>
                                                ) : null}
                                            </td>

                                            <td className="px-3 py-2">
                                                {isFinalized ? (
                                                    <WorkspaceStatusBadge status="Transporter Finalized" />
                                                ) : (
                                                    <Badge variant="outline">
                                                        {quote.source ===
                                                        'requested'
                                                            ? 'Quoted'
                                                            : 'Direct Quote'}
                                                    </Badge>
                                                )}
                                            </td>

                                            <td className="px-3 py-2 text-right">
                                                {!isClosed ? (
                                                    <div className="flex justify-end gap-1.5">
                                                        {!isFinalized &&
                                                        capabilities.edit_quotations ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                onClick={() =>
                                                                    onOpenReviseQuotation(
                                                                        quote,
                                                                    )
                                                                }
                                                            >
                                                                <Edit3 className="mr-1 size-3.5" />
                                                                Revise
                                                            </Button>
                                                        ) : null}

                                                        {!isFinalized &&
                                                        capabilities.finalize_transporter ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="default"
                                                                onClick={() =>
                                                                    onOpenFinalizeTransporter(
                                                                        quote,
                                                                        Boolean(
                                                                            finalizedQuote,
                                                                        ),
                                                                    )
                                                                }
                                                            >
                                                                <CheckCircle2 className="mr-1 size-3.5" />
                                                                {finalizedQuote
                                                                    ? 'Switch Transporter'
                                                                    : 'Finalize Transporter'}
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                ) : null}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </div>
            ) : (
                <div className="rounded-lg border border-dashed p-5 text-center text-sm text-muted-foreground">
                    No transporter quotations recorded yet.{' '}
                    {!isClosed
                        ? 'Use Request Quotations to contact transporters or Record Quotation to enter a quote directly.'
                        : ''}
                </div>
            )}
        </section>
    );
}
