import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { TripInvoiceChargesConfirmationDialog } from '@/components/invoices/trip/trip-invoice-charges-confirmation-dialog';
import type { TripInvoiceChargePreviewLine } from '@/components/invoices/trip/use-trip-invoice-charge-preview';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';

type ChargeRow = {
    charge_type: string;
    description: string;
    amount: string;
};

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        charges: Array<{
            charge_type: string;
            description: string;
            amount: string | null;
        }>;
    };
    chargeTypeOptions: Array<{ value: string; label: string }>;
    chargesPreviewUrl: string;
    permissions: { can_edit_charges: boolean; can_view_freight: boolean };
    sampleBanner?: string | null;
};

function chargeLabel(
    options: Array<{ value: string; label: string }>,
    chargeType: string,
): string {
    return (
        options.find((option) => option.value === chargeType)?.label ??
        chargeType
    );
}

export default function TripInvoiceEditCharges({
    invoice,
    chargeTypeOptions,
    chargesPreviewUrl,
    permissions,
    sampleBanner,
}: Props) {
    const mayViewFreight = permissions.can_view_freight;
    const visit = useConfirmationVisit();
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [editRemark, setEditRemark] = useState('');
    const [clientErrors, setClientErrors] = useState<Record<string, string>>(
        {},
    );
    const [charges, setCharges] = useState<ChargeRow[]>(
        invoice.charges.length > 0
            ? invoice.charges.map((charge) => ({
                  charge_type: charge.charge_type,
                  description: charge.description,
                  amount: charge.amount ?? '',
              }))
            : [
                  {
                      charge_type: chargeTypeOptions[0]?.value ?? 'other',
                      description: '',
                      amount: '',
                  },
              ],
    );

    const errors = { ...visit.errors, ...clientErrors };
    const previousCharges: TripInvoiceChargePreviewLine[] = invoice.charges.map(
        (charge) => ({
            charge_type: charge.charge_type,
            label: chargeLabel(chargeTypeOptions, charge.charge_type),
            description: charge.description,
            amount: charge.amount,
        }),
    );

    const updateCharge = (index: number, patch: Partial<ChargeRow>) => {
        setCharges((current) =>
            current.map((charge, chargeIndex) =>
                chargeIndex === index ? { ...charge, ...patch } : charge,
            ),
        );
    };

    const review = () => {
        const missing: Record<string, string> = {};
        if (editRemark.trim() === '') {
            missing.edit_remark =
                'Enter the reason for changing additional charges.';
        }
        charges.forEach((charge, index) => {
            if (charge.description.trim() === '') {
                missing[`charges.${index}.description`] =
                    'Enter a description for each charge.';
            }
            if (
                mayViewFreight &&
                (charge.amount === '' || Number(charge.amount) <= 0)
            ) {
                missing[`charges.${index}.amount`] =
                    'Enter an amount greater than zero for each charge.';
            }
        });
        setClientErrors(missing);
        if (Object.keys(missing).length > 0) {
            return;
        }
        visit.clearErrors();
        setConfirmOpen(true);
    };

    const confirm = () => {
        visit.submit(
            'patch',
            `/trip-invoices/${invoice.id}/charges`,
            {
                edit_remark: editRemark.trim(),
                charges,
            },
            { onSuccess: () => setConfirmOpen(false) },
        );
    };

    return (
        <>
            <Head title={`Edit charges — ${invoice.invoice_number}`} />
            <PageShell
                width="form"
                title={`Edit additional charges — ${invoice.invoice_number}`}
                description="Adjust supplemental charge lines before settlement."
            >
                {sampleBanner ? (
                    <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        {sampleBanner}
                    </p>
                ) : null}
                {!permissions.can_edit_charges ? (
                    <p className="text-sm text-muted-foreground">
                        Additional charges are locked or not editable.
                    </p>
                ) : (
                    <div className="flex w-full min-w-0 flex-col gap-4">
                        {errorMessages(errors).length > 0 && !confirmOpen ? (
                            <ul className="list-disc space-y-1 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                                {errorMessages(errors).map((message) => (
                                    <li key={message}>{message}</li>
                                ))}
                            </ul>
                        ) : null}
                        <div className="flex flex-col gap-1.5">
                            <Label htmlFor="edit_remark" required>
                                Edit reason
                            </Label>
                            <textarea
                                id="edit_remark"
                                name="edit_remark"
                                required
                                rows={3}
                                value={editRemark}
                                onChange={(event) =>
                                    setEditRemark(event.target.value)
                                }
                                className="rounded-md border px-2 py-1 text-sm"
                                placeholder="Reason for changing additional charges"
                            />
                            {errors.edit_remark ? (
                                <span className="text-sm text-destructive">
                                    {errors.edit_remark}
                                </span>
                            ) : null}
                        </div>
                        {charges.map((charge, index) => (
                            <div
                                key={index}
                                className="grid gap-3 rounded border p-3 md:grid-cols-3"
                            >
                                <div className="space-y-1">
                                    <Label htmlFor={`charge_type_${index}`}>
                                        Charge Type
                                    </Label>
                                    <select
                                        id={`charge_type_${index}`}
                                        name={`charges[${index}][charge_type]`}
                                        value={charge.charge_type}
                                        onChange={(event) =>
                                            updateCharge(index, {
                                                charge_type: event.target.value,
                                            })
                                        }
                                        className="h-9 w-full rounded-md border px-2 py-1 text-sm"
                                    >
                                        {chargeTypeOptions.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label
                                        htmlFor={`charge_description_${index}`}
                                        required
                                    >
                                        Description
                                    </Label>
                                    <input
                                        id={`charge_description_${index}`}
                                        name={`charges[${index}][description]`}
                                        placeholder="Description"
                                        value={charge.description}
                                        onChange={(event) =>
                                            updateCharge(index, {
                                                description: event.target.value,
                                            })
                                        }
                                        required
                                        className="h-9 w-full rounded-md border px-2 py-1 text-sm"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label
                                        htmlFor={`charge_amount_${index}`}
                                        required
                                    >
                                        Amount
                                    </Label>
                                    <input
                                        id={`charge_amount_${index}`}
                                        name={`charges[${index}][amount]`}
                                        type="number"
                                        step="0.01"
                                        min="0.01"
                                        value={charge.amount}
                                        onChange={(event) =>
                                            updateCharge(index, {
                                                amount: event.target.value,
                                            })
                                        }
                                        required
                                        disabled={!mayViewFreight}
                                        className="h-9 w-full rounded-md border px-2 py-1 text-sm"
                                    />
                                </div>
                            </div>
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                setCharges((current) => [
                                    ...current,
                                    {
                                        charge_type:
                                            chargeTypeOptions[0]?.value ??
                                            'other',
                                        description: '',
                                        amount: '',
                                    },
                                ])
                            }
                        >
                            Add charge
                        </Button>
                        <div className="flex gap-2">
                            <Button type="button" onClick={review}>
                                Review charges
                            </Button>
                            <Button asChild variant="ghost">
                                <Link href={`/trip-invoices/${invoice.id}`}>
                                    Cancel
                                </Link>
                            </Button>
                        </div>
                    </div>
                )}
            </PageShell>

            {confirmOpen ? (
                <TripInvoiceChargesConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    previewUrl={chargesPreviewUrl}
                    invoiceNumber={invoice.invoice_number}
                    editRemark={editRemark.trim()}
                    charges={charges}
                    previousCharges={previousCharges}
                    canViewFreight={mayViewFreight}
                    processing={visit.processing}
                    errors={visit.errors}
                    onConfirm={confirm}
                />
            ) : null}
        </>
    );
}
