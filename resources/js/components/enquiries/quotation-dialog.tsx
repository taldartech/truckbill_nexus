import { router } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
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
import { FREIGHT_RATE_TYPE_OPTIONS } from '@/lib/freight-rate-type-options';
import type { EnquiryQuotationItem, NamedMasterOption } from './types';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    storeUrl: string;
    partiesOptionsUrl?: string | null;
    partiesStoreUrl?: string | null;
    vehicleTypes: NamedMasterOption[];
    defaultVehicleTypeId?: string | null;
    editingQuotation?: EnquiryQuotationItem | null;
    prefilledTransporter?: { id: string; name: string } | null;
};

const todayIso = () => new Date().toISOString().slice(0, 10);

export function QuotationDialog({
    open,
    onOpenChange,
    storeUrl,
    partiesOptionsUrl,
    partiesStoreUrl,
    vehicleTypes,
    defaultVehicleTypeId,
    editingQuotation,
    prefilledTransporter,
}: Props) {
    const isRevision = Boolean(editingQuotation);

    const [transporterPartyId, setTransporterPartyId] = useState('');
    const [quotationDate, setQuotationDate] = useState(todayIso());
    const [quotedFreight, setQuotedFreight] = useState('');
    const [rateBasis, setRateBasis] = useState('fixed_amount');
    const [rateSemantics, setRateSemantics] = useState('weight_mt');
    const [vehicleTypeId, setVehicleTypeId] = useState('');
    const [availability, setAvailability] = useState('');
    const [remarks, setRemarks] = useState('');
    const [revisionRemark, setRevisionRemark] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }
        setErrorMessage(null);
        setRevisionRemark('');

        if (editingQuotation) {
            setTransporterPartyId(editingQuotation.transporter_party_id);
            setQuotationDate(editingQuotation.quotation_date ?? todayIso());
            setQuotedFreight(editingQuotation.quoted_freight ?? '');
            setRateBasis(editingQuotation.rate_basis || 'fixed_amount');
            setRateSemantics(editingQuotation.rate_semantics || 'weight_mt');
            setVehicleTypeId(
                editingQuotation.vehicle_type_id ?? defaultVehicleTypeId ?? '',
            );
            setAvailability(editingQuotation.expected_delivery_duration ?? '');
            setRemarks(editingQuotation.remarks ?? '');
        } else {
            setTransporterPartyId(prefilledTransporter?.id ?? '');
            setQuotationDate(todayIso());
            setQuotedFreight('');
            setRateBasis('fixed_amount');
            setRateSemantics('weight_mt');
            setVehicleTypeId(defaultVehicleTypeId ?? '');
            setAvailability('');
            setRemarks('');
        }
    }, [open, editingQuotation, prefilledTransporter, defaultVehicleTypeId]);

    const initialTransporterOptions: PartyOption[] = prefilledTransporter
        ? [{ id: prefilledTransporter.id, name: prefilledTransporter.name }]
        : [];

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        setSubmitting(true);
        setErrorMessage(null);

        const payload = {
            transporter_party_id: transporterPartyId,
            quotation_date: quotationDate,
            quoted_freight: quotedFreight,
            rate_basis: rateBasis,
            rate_semantics:
                rateBasis === 'per_charged_weight' ||
                rateBasis === 'per_actual_weight'
                    ? rateSemantics
                    : null,
            vehicle_type_id: vehicleTypeId || null,
            expected_delivery_duration: availability || null,
            remarks: remarks || null,
            ...(isRevision ? { remark: revisionRemark } : {}),
        };

        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setSubmitting(false);
                onOpenChange(false);
            },
            onError: (errors: Record<string, string>) => {
                setSubmitting(false);
                const first = Object.values(errors)[0];
                setErrorMessage(
                    typeof first === 'string'
                        ? first
                        : 'Could not save quotation. Verify all fields.',
                );
            },
        };

        if (editingQuotation) {
            router.patch(editingQuotation.update_url, payload, options);
        } else {
            router.post(storeUrl, payload, options);
        }
    };

    const isWeightRate =
        rateBasis === 'per_charged_weight' || rateBasis === 'per_actual_weight';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {isRevision
                            ? 'Revise Transporter Quotation'
                            : 'Record Transporter Quotation'}
                    </DialogTitle>
                    <DialogDescription>
                        {isRevision
                            ? `Revising quote from ${editingQuotation?.transporter_name ?? 'Transporter'}. Audit revision history preserves the previous rate.`
                            : 'Enter a transporter freight quote received via phone, WhatsApp, SMS, or email.'}
                    </DialogDescription>
                </DialogHeader>

                {errorMessage ? (
                    <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
                        {errorMessage}
                    </div>
                ) : null}

                <form onSubmit={handleSubmit} className="space-y-3">
                    {isRevision ? (
                        <div>
                            <Label>Transporter</Label>
                            <Input
                                value={editingQuotation?.transporter_name ?? ''}
                                disabled
                            />
                        </div>
                    ) : (
                        <SearchablePartySelect
                            id="quotation-transporter-select"
                            name="transporter_party_id"
                            label="Transporter"
                            role="transporter"
                            searchUrl={partiesOptionsUrl}
                            createStoreUrl={partiesStoreUrl}
                            createRole="transporter"
                            options={initialTransporterOptions}
                            value={transporterPartyId}
                            onValueChange={setTransporterPartyId}
                            required
                        />
                    )}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="quotation-date">
                                Quotation Date
                            </Label>
                            <Input
                                id="quotation-date"
                                type="date"
                                value={quotationDate}
                                onChange={(e) =>
                                    setQuotationDate(e.target.value)
                                }
                                required
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="quotation-freight">
                                Quoted Freight (INR)
                            </Label>
                            <Input
                                id="quotation-freight"
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={quotedFreight}
                                onChange={(e) =>
                                    setQuotedFreight(e.target.value)
                                }
                                placeholder="e.g. 24000"
                                required
                            />
                        </div>
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="quotation-rate-type">
                                Rate Type
                            </Label>
                            <select
                                id="quotation-rate-type"
                                value={rateBasis}
                                onChange={(e) => setRateBasis(e.target.value)}
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                {FREIGHT_RATE_TYPE_OPTIONS.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>

                        {isWeightRate ? (
                            <div className="space-y-1">
                                <Label htmlFor="quotation-rate-unit">
                                    Weight Rate Unit
                                </Label>
                                <select
                                    id="quotation-rate-unit"
                                    value={rateSemantics}
                                    onChange={(e) =>
                                        setRateSemantics(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    <option value="weight_mt">Per MT</option>
                                    <option value="weight_kg">Per KG</option>
                                </select>
                            </div>
                        ) : (
                            <div className="space-y-1">
                                <Label htmlFor="quotation-vehicle-type">
                                    Applicable Vehicle Type
                                </Label>
                                <select
                                    id="quotation-vehicle-type"
                                    value={vehicleTypeId}
                                    onChange={(e) =>
                                        setVehicleTypeId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                >
                                    <option value="">
                                        Any / Enquiry Default
                                    </option>
                                    {vehicleTypes.map((vt) => (
                                        <option key={vt.id} value={vt.id}>
                                            {vt.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                    </div>

                    {isWeightRate ? (
                        <div className="space-y-1">
                            <Label htmlFor="quotation-vehicle-type-weight">
                                Applicable Vehicle Type
                            </Label>
                            <select
                                id="quotation-vehicle-type-weight"
                                value={vehicleTypeId}
                                onChange={(e) =>
                                    setVehicleTypeId(e.target.value)
                                }
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                <option value="">Any / Enquiry Default</option>
                                {vehicleTypes.map((vt) => (
                                    <option key={vt.id} value={vt.id}>
                                        {vt.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    ) : null}

                    <div className="space-y-1">
                        <Label htmlFor="quotation-availability">
                            Expected Vehicle Availability
                        </Label>
                        <Input
                            id="quotation-availability"
                            value={availability}
                            onChange={(e) => setAvailability(e.target.value)}
                            placeholder="e.g. Tomorrow morning 10 AM / Ready at station"
                        />
                    </div>

                    <div className="space-y-1">
                        <Label htmlFor="quotation-remarks">Remarks</Label>
                        <textarea
                            id="quotation-remarks"
                            rows={2}
                            value={remarks}
                            onChange={(e) => setRemarks(e.target.value)}
                            placeholder="Notes on loading terms, detention, etc."
                            className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        />
                    </div>

                    {isRevision ? (
                        <div className="space-y-1">
                            <Label htmlFor="quotation-revision-remark">
                                Revision Reason (Required)
                            </Label>
                            <Input
                                id="quotation-revision-remark"
                                value={revisionRemark}
                                onChange={(e) =>
                                    setRevisionRemark(e.target.value)
                                }
                                placeholder="Why is this quotation being revised?"
                                required
                            />
                        </div>
                    ) : null}

                    <DialogFooter className="pt-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={submitting}
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                submitting ||
                                !transporterPartyId ||
                                !quotedFreight ||
                                (isRevision && revisionRemark.trim() === '')
                            }
                        >
                            {submitting ? (
                                <Loader2 className="mr-2 size-4 animate-spin" />
                            ) : null}
                            {isRevision ? 'Save Revision' : 'Record Quotation'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
