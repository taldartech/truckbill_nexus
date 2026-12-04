import { router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Loader2 } from 'lucide-react';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';
import { formatInr } from '@/lib/money';
import type { EnquiryQuotationItem, EnquiryWorkspaceData } from './types';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    enquiry: EnquiryWorkspaceData;
    quotation: EnquiryQuotationItem | null;
    isChangingExisting: boolean;
};

export function FinalizeTransporterDialog({
    open,
    onOpenChange,
    enquiry,
    quotation,
    isChangingExisting,
}: Props) {
    const [agreedFreight, setAgreedFreight] = useState('');
    const [remark, setRemark] = useState('');
    const [confirmStep, setConfirmStep] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    useEffect(() => {
        if (!open || !quotation) {
            setConfirmStep(false);
            setErrorMessage(null);
            return;
        }
        setAgreedFreight(
            quotation.agreed_freight ?? quotation.quoted_freight ?? '',
        );
        setRemark('');
        setConfirmStep(false);
        setErrorMessage(null);
    }, [open, quotation]);

    if (!quotation) {
        return null;
    }

    const handleConfirm = () => {
        setSubmitting(true);
        setErrorMessage(null);

        const targetUrl = isChangingExisting
            ? quotation.change_transporter_url
            : quotation.finalize_url;

        router.post(
            targetUrl,
            {
                agreed_freight: agreedFreight || null,
                remark: remark || null,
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
                            : 'Unable to finalize transporter.',
                    );
                },
            },
        );
    };

    const effectiveAgreed = agreedFreight || quotation.quoted_freight || '0';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {isChangingExisting
                            ? 'Change Finalized Transporter'
                            : 'Finalize Transporter'}
                    </DialogTitle>
                    <DialogDescription>
                        {isChangingExisting
                            ? 'Switch the finalized transporter before Bilty & Lorry Hire conversion. Original quotation history stays intact.'
                            : 'Confirm the transporter and optional negotiated freight rate. Original quoted freight is preserved.'}
                    </DialogDescription>
                </DialogHeader>

                {isChangingExisting ? (
                    <div className="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                        <span>
                            Changing the finalized transporter resets
                            transporter-specific pending booking details
                            (Vehicle, Driver, and Lorry Hire freight lines).
                            Customer, Consignor, Consignee, Goods, and Customer
                            Freight are preserved.
                        </span>
                    </div>
                ) : null}

                {errorMessage ? (
                    <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
                        {errorMessage}
                    </div>
                ) : null}

                {!confirmStep ? (
                    <div className="space-y-3">
                        <div className="grid gap-3 rounded-md border bg-muted/30 p-3 text-sm sm:grid-cols-2">
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Selected Transporter
                                </div>
                                <div className="font-semibold">
                                    {quotation.transporter_name}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Original Quoted Freight
                                </div>
                                <div className="font-semibold">
                                    {quotation.quoted_freight !== null
                                        ? formatInr(quotation.quoted_freight)
                                        : 'Restricted'}{' '}
                                    <span className="text-xs font-normal text-muted-foreground">
                                        (
                                        {freightRateTypeLabel(
                                            quotation.rate_basis,
                                        )}
                                        )
                                    </span>
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Vehicle Availability
                                </div>
                                <div>
                                    {quotation.expected_delivery_duration ||
                                        'Not specified'}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Quotation Remarks
                                </div>
                                <div>{quotation.remarks || '—'}</div>
                            </div>
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="final-agreed-freight">
                                Final Agreed Freight (INR)
                            </Label>
                            <Input
                                id="final-agreed-freight"
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={agreedFreight}
                                onChange={(e) =>
                                    setAgreedFreight(e.target.value)
                                }
                            />
                            <p className="text-xs text-muted-foreground">
                                Modify if a negotiated rate was finalized with
                                the transporter. This populates the Lorry Hire
                                payable rate (never Customer Freight).
                            </p>
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor="finalize-remark">
                                {isChangingExisting
                                    ? 'Change Reason (Required)'
                                    : 'Finalization Remark (Optional)'}
                            </Label>
                            <textarea
                                id="finalize-remark"
                                rows={2}
                                value={remark}
                                onChange={(e) => setRemark(e.target.value)}
                                placeholder={
                                    isChangingExisting
                                        ? 'Reason for changing finalized transporter...'
                                        : 'Optional confirmation note...'
                                }
                                required={isChangingExisting}
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                    </div>
                ) : (
                    <div className="space-y-3 rounded-md border bg-muted/20 p-3 text-sm">
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Enquiry
                                </span>
                                <div className="font-medium">
                                    {enquiry.enquiry_number}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Customer
                                </span>
                                <div className="font-medium">
                                    {enquiry.party_label}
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
                                    Goods & Vehicle
                                </span>
                                <div className="font-medium">
                                    {[
                                        enquiry.goods_type_name,
                                        enquiry.weight_mt
                                            ? `${enquiry.weight_mt} MT`
                                            : null,
                                        enquiry.vehicle_type_name,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ') || '—'}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Finalized Transporter
                                </span>
                                <div className="font-semibold">
                                    {quotation.transporter_name}
                                </div>
                            </div>
                            <div>
                                <span className="text-xs text-muted-foreground">
                                    Agreed Transporter Freight
                                </span>
                                <div className="font-semibold text-emerald-700">
                                    {formatInr(effectiveAgreed)} (
                                    {freightRateTypeLabel(quotation.rate_basis)}
                                    )
                                </div>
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
                                onClick={handleConfirm}
                            >
                                {submitting ? (
                                    <Loader2 className="mr-2 size-4 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="mr-2 size-4" />
                                )}
                                {isChangingExisting
                                    ? 'Confirm Transporter Change'
                                    : 'Confirm Finalize Transporter'}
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
                                    !agreedFreight ||
                                    (isChangingExisting && remark.trim() === '')
                                }
                                onClick={() => setConfirmStep(true)}
                            >
                                Review Confirmation
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
