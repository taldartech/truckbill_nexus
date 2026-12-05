import type { FormDataConvertible } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { CheckCircle2, Loader2 } from 'lucide-react';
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
import { formatInr } from '@/lib/money';
import type { EnquiryWorkspaceData } from './types';

export type CombinedConversionReview = {
    customerName: string;
    consignorName: string;
    consigneeName: string;
    vehicleLabel: string;
    driverLabel: string;
    weightsSummary: string;
    customerFreightTotal: number;
    additionalChargesTotal: number;
    transporterName: string;
    payeeName: string;
    transporterFreightTotal: number;
    tdsPercent: string;
    estimatedGrossProfit: number;
    canViewFreight: boolean;
    bookingDetailsPayload: Record<string, FormDataConvertible>;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    enquiry: EnquiryWorkspaceData;
    convertUrl: string;
    review: CombinedConversionReview;
    includeLorryHire?: boolean;
};

function generateIdempotencyKey(): string {
    if (
        typeof crypto !== 'undefined' &&
        typeof crypto.randomUUID === 'function'
    ) {
        return `enq-conv-${crypto.randomUUID()}`;
    }
    return `enq-conv-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export function CombinedConversionDialog({
    open,
    onOpenChange,
    enquiry,
    convertUrl,
    review,
    includeLorryHire = true,
}: Props) {
    const [idempotencyKey, setIdempotencyKey] = useState(
        generateIdempotencyKey,
    );
    const [submitting, setSubmitting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    useEffect(() => {
        if (open) {
            setIdempotencyKey(generateIdempotencyKey());
            setErrorMessage(null);
            setSubmitting(false);
        }
    }, [open]);

    const handleSubmit = () => {
        if (submitting) {
            return;
        }
        setSubmitting(true);
        setErrorMessage(null);

        router.post(
            convertUrl,
            {
                workflow_context: 'broker',
                idempotency_key: idempotencyKey,
                booking_details: review.bookingDetailsPayload,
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
                            : 'Conversion failed. Check all mandatory booking fields.',
                    );
                },
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {includeLorryHire
                            ? 'Confirm Create Bilty & Lorry Hire'
                            : 'Confirm Create Bilty'}
                    </DialogTitle>
                    <DialogDescription>
                        {includeLorryHire
                            ? 'Both the Broker Bilty and Lorry Hire will be created atomically in a single transaction and linked to '
                            : 'The Broker Bilty will be created and linked to '}
                        <strong>{enquiry.enquiry_number}</strong>.
                    </DialogDescription>
                </DialogHeader>

                {errorMessage ? (
                    <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
                        {errorMessage}
                    </div>
                ) : null}

                <div className="space-y-4 text-sm">
                    <div className="rounded-lg border p-3">
                        <div className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Enquiry
                        </div>
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Enquiry Number
                                </span>
                                <div className="font-semibold">
                                    {enquiry.enquiry_number}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Customer
                                </span>
                                <div className="font-medium">
                                    {review.customerName}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Route
                                </span>
                                <div className="font-medium">
                                    {enquiry.route_label}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Goods & Weights
                                </span>
                                <div className="font-medium">
                                    {review.weightsSummary}
                                </div>
                            </div>
                        </div>
                    </div>

                    <div className="rounded-lg border p-3">
                        <div className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Bilty (Unified LR)
                        </div>
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Vehicle
                                </span>
                                <div className="font-medium">
                                    {review.vehicleLabel}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Driver
                                </span>
                                <div className="font-medium">
                                    {review.driverLabel ||
                                        'Temporary / Not Specified'}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Consignor
                                </span>
                                <div className="font-medium">
                                    {review.consignorName}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Consignee
                                </span>
                                <div className="font-medium">
                                    {review.consigneeName}
                                </div>
                            </div>
                            {review.canViewFreight ? (
                                <>
                                    <div>
                                        <span className="text-xs text-muted-foreground">
                                            Customer Freight
                                        </span>
                                        <div className="font-semibold">
                                            {formatInr(
                                                review.customerFreightTotal,
                                            )}
                                        </div>
                                    </div>
                                    <div>
                                        <span className="text-xs text-muted-foreground">
                                            Additional Charges
                                        </span>
                                        <div className="font-medium">
                                            {formatInr(
                                                review.additionalChargesTotal,
                                            )}
                                        </div>
                                    </div>
                                </>
                            ) : null}
                        </div>
                    </div>

                    {includeLorryHire ? (
                        <div className="rounded-lg border p-3">
                            <div className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Lorry Hire & Financial Summary
                            </div>
                            <div className="grid gap-2 sm:grid-cols-2">
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Finalized Transporter
                                    </span>
                                    <div className="font-semibold">
                                        {review.transporterName}
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-muted-foreground">
                                        Agency Payee (Inherited)
                                    </span>
                                    <div className="font-medium">
                                        {review.payeeName}
                                    </div>
                                </div>
                                {review.canViewFreight ? (
                                    <>
                                        <div>
                                            <span className="text-xs text-muted-foreground">
                                                Agreed Transporter Freight
                                            </span>
                                            <div className="font-semibold">
                                                {formatInr(
                                                    review.transporterFreightTotal,
                                                )}
                                            </div>
                                        </div>
                                        <div>
                                            <span className="text-xs text-muted-foreground">
                                                Applicable TDS %
                                            </span>
                                            <div className="font-medium">
                                                {review.tdsPercent}%
                                            </div>
                                        </div>
                                        <div className="sm:col-span-2">
                                            <span className="text-xs text-muted-foreground">
                                                Estimated Gross Profit / Loss
                                            </span>
                                            <div
                                                className={
                                                    review.estimatedGrossProfit >=
                                                    0
                                                        ? 'text-base font-semibold text-emerald-700'
                                                        : 'text-base font-semibold text-destructive'
                                                }
                                            >
                                                {formatInr(
                                                    review.estimatedGrossProfit,
                                                )}
                                            </div>
                                        </div>
                                    </>
                                ) : null}
                            </div>
                        </div>
                    ) : null}
                </div>

                <DialogFooter className="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={submitting}
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        disabled={submitting}
                        onClick={handleSubmit}
                    >
                        {submitting ? (
                            <Loader2 className="mr-2 size-4 animate-spin" />
                        ) : (
                            <CheckCircle2 className="mr-2 size-4" />
                        )}
                        {includeLorryHire
                            ? 'Create Bilty & Lorry Hire'
                            : 'Create Bilty'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
