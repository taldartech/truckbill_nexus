import { Form, Head, Link } from '@inertiajs/react';
import { useRef, useState } from 'react';
import {
    InvoiceConfirmationDialog,
    type InvoiceConfirmationReview,
} from '@/components/broker/invoice-confirmation-dialog';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { DateInput } from '@/components/ui/date-input';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import { formatDisplayDate } from '@/lib/dates';

type Props = {
    invoice: {
        id: string;
        invoice_number: string;
        manual_invoice_number: string | null;
        invoice_date_iso: string | null;
        due_date_iso: string | null;
        billing_customer_name: string | null;
        custom_invoice_type: string | null;
        taxable_total: string | null;
        gst_amount: string | null;
        invoice_total: string | null;
    };
    permissions: { can_view_freight: boolean; can_edit: boolean };
    urls: {
        show: string;
        index: string;
        update: string;
        destroy: string;
    };
};

/** Custom invoices only: Bilty invoices are edited on the unified FTL invoice screen. */
export default function BrokerInvoiceEdit({ invoice, urls }: Props) {
    const [manualNumber, setManualNumber] = useState(
        invoice.manual_invoice_number ?? '',
    );
    const [invoiceDate, setInvoiceDate] = useState(
        invoice.invoice_date_iso ?? '',
    );
    const [dueDate, setDueDate] = useState(invoice.due_date_iso ?? '');
    const [remark, setRemark] = useState('');
    const submitAllowed = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [submitting, setSubmitting] = useState(false);

    const dateLabel = (value: unknown): string =>
        value ? formatDisplayDate(value as string) : '';

    const review: InvoiceConfirmationReview = {
        mode: 'edit',
        title: `Confirm Invoice Update — ${invoice.invoice_number}`,
        details: [
            { label: 'Invoice No.', value: invoice.invoice_number },
            {
                label: 'Invoice Date',
                value: invoiceDate ? formatDisplayDate(invoiceDate) : null,
            },
            {
                label: 'Payment Terms',
                value: dueDate
                    ? `Due ${formatDisplayDate(dueDate)}`
                    : 'Default credit period',
            },
            { label: 'Type', value: 'Custom invoice' },
        ],
        customer: {
            name: invoice.billing_customer_name,
            gstin: null,
            address: null,
            state: null,
        },
        changes: [
            ...diffScalarFields(
                {
                    manual_invoice_number: invoice.manual_invoice_number ?? '',
                    invoice_date: invoice.invoice_date_iso ?? '',
                    due_date: invoice.due_date_iso ?? '',
                },
                {
                    manual_invoice_number: manualNumber,
                    invoice_date: invoiceDate,
                    due_date: dueDate,
                },
                [
                    {
                        key: 'manual_invoice_number',
                        label: 'Manual Invoice No.',
                    },
                    {
                        key: 'invoice_date',
                        label: 'Invoice Date',
                        format: dateLabel,
                    },
                    { key: 'due_date', label: 'Due Date', format: dateLabel },
                ],
            ),
        ],
        editRemark: remark,
    };

    const handleBeforeSubmit = (): boolean => {
        if (!submitAllowed.current) {
            setConfirmErrors([]);
            setConfirmOpen(true);

            return false;
        }
        submitAllowed.current = false;

        return true;
    };

    return (
        <>
            <Head title={`Edit Invoice ${invoice.invoice_number}`} />
            <LrfPage
                title={`Edit Invoice ${invoice.invoice_number}`}
                subtitle={`Customer: ${invoice.billing_customer_name ?? '—'}`}
                backHref={urls.show}
                backLabel="Back to invoice"
            >
                <Form
                    id="broker-invoice-edit-form"
                    action={urls.update}
                    method="put"
                    className="space-y-3"
                    onBefore={handleBeforeSubmit}
                    onStart={() => setSubmitting(true)}
                    onFinish={() => setSubmitting(false)}
                    onSuccess={() => setConfirmOpen(false)}
                    onError={(errors) =>
                        setConfirmErrors([...new Set(Object.values(errors))])
                    }
                >
                    {({ processing, errors }) => (
                        <>
                            <LrfSection
                                step={1}
                                title="Invoice details"
                                description="Manual reference, dates, and edit remark."
                                tone="optional"
                            >
                                <div className="grid gap-4 md:grid-cols-3">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="manual_invoice_number">
                                            Manual invoice number
                                        </Label>
                                        <Input
                                            id="manual_invoice_number"
                                            name="manual_invoice_number"
                                            maxLength={64}
                                            value={manualNumber}
                                            onChange={(e) =>
                                                setManualNumber(e.target.value)
                                            }
                                            placeholder="Leave blank to clear"
                                        />
                                        <InputError
                                            message={
                                                errors.manual_invoice_number
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="invoice_date" required>
                                            Invoice date
                                        </Label>
                                        <DateInput
                                            id="invoice_date"
                                            name="invoice_date"
                                            required
                                            value={invoiceDate}
                                            onChange={(e) =>
                                                setInvoiceDate(e.target.value)
                                            }
                                        />
                                        <InputError
                                            message={errors.invoice_date}
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="due_date">
                                            Due date
                                        </Label>
                                        <DateInput
                                            id="due_date"
                                            name="due_date"
                                            value={dueDate}
                                            onChange={(e) =>
                                                setDueDate(e.target.value)
                                            }
                                        />
                                        <InputError message={errors.due_date} />
                                    </div>
                                </div>

                                <div className="mt-4 space-y-1.5">
                                    <Label htmlFor="remark">Edit remark</Label>
                                    <Input
                                        id="remark"
                                        name="remark"
                                        value={remark}
                                        onChange={(e) =>
                                            setRemark(e.target.value)
                                        }
                                        placeholder="Optional reason for editing"
                                    />
                                    <InputError message={errors.remark} />
                                </div>

                                <div className="mt-4 flex gap-2">
                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                    >
                                        Save invoice
                                    </Button>
                                    <Button asChild variant="ghost">
                                        <Link href={urls.show}>Cancel</Link>
                                    </Button>
                                </div>
                            </LrfSection>
                        </>
                    )}
                </Form>

                <InvoiceConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    review={review}
                    processing={submitting}
                    errors={confirmErrors}
                    onConfirm={() => {
                        submitAllowed.current = true;
                        setConfirmErrors([]);
                        const formElement = document.getElementById(
                            'broker-invoice-edit-form',
                        ) as HTMLFormElement | null;
                        formElement?.requestSubmit();
                    }}
                />
            </LrfPage>
        </>
    );
}
