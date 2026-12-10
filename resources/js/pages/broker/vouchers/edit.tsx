import { Head, Link, useForm } from '@inertiajs/react';
import { ReceiptText } from 'lucide-react';
import { useState } from 'react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { ConfirmationSummaryCards } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationEditRemark,
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import InputError from '@/components/input-error';
import {
    type PartyOption,
    SearchablePartySelect,
} from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type Props = {
    voucher: {
        id: string;
        voucher_number: string;
        status: string;
        amount: string;
        payment_type: string;
        payment_mode: string;
        voucher_date: string;
        bank_cash_account_id: string;
        pump_vendor_party_id: string;
        pump_reference: string;
        remark: string;
        max_amount: string | null;
        hire_number: string | null;
        lr_number: string | null;
        transporter_name: string | null;
    };
    paymentTypeOptions: Array<{ value: string; label: string }>;
    paymentModeOptions: Array<{ value: string; label: string }>;
    bankCashAccounts: Array<{ id: string; name: string }>;
    pumpVendors: PartyOption[];
    urls: {
        show: string;
        update: string;
        parties_options: string;
        parties_store: string | null;
    };
};

export default function VoucherEdit({
    voucher,
    paymentTypeOptions,
    paymentModeOptions,
    bankCashAccounts,
    pumpVendors,
    urls,
}: Props) {
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const form = useForm({
        amount: voucher.amount,
        payment_type: voucher.payment_type,
        payment_mode: voucher.payment_mode,
        voucher_date: voucher.voucher_date,
        bank_cash_account_id: voucher.bank_cash_account_id,
        pump_vendor_party_id: voucher.pump_vendor_party_id,
        pump_reference: voucher.pump_reference,
        remark: voucher.remark,
    });

    const optionLabel =
        (options: Array<{ value: string; label: string }>) =>
        (value: unknown): string =>
            options.find((option) => option.value === value)?.label ?? '';
    const accountName = (value: unknown): string =>
        bankCashAccounts.find((account) => account.id === value)?.name ?? '';
    const reviewedFields = {
        amount: voucher.amount,
        voucher_date: voucher.voucher_date,
        payment_type: voucher.payment_type,
        payment_mode: voucher.payment_mode,
        bank_cash_account_id: voucher.bank_cash_account_id,
        pump_reference: voucher.pump_reference,
    };
    const changes = diffScalarFields(
        reviewedFields,
        {
            amount: form.data.amount,
            voucher_date: form.data.voucher_date,
            payment_type: form.data.payment_type,
            payment_mode: form.data.payment_mode,
            bank_cash_account_id:
                form.data.payment_mode === 'bank'
                    ? form.data.bank_cash_account_id
                    : '',
            pump_reference:
                form.data.payment_mode === 'paid_to_pump'
                    ? form.data.pump_reference
                    : '',
        },
        [
            {
                key: 'amount',
                label: 'Payment Amount',
                format: (value) => formatAmount(value as string),
            },
            {
                key: 'voucher_date',
                label: 'Voucher Date',
                format: (value) => formatDisplayDate(value as string),
            },
            {
                key: 'payment_type',
                label: 'Payment Type',
                format: optionLabel(paymentTypeOptions),
            },
            {
                key: 'payment_mode',
                label: 'Payment Mode',
                format: optionLabel(paymentModeOptions),
            },
            {
                key: 'bank_cash_account_id',
                label: 'Bank / Cash Account',
                format: accountName,
            },
            { key: 'pump_reference', label: 'Pump Name / Reference' },
        ],
    );
    const outstandingCards =
        voucher.max_amount === null
            ? []
            : [
                  {
                      label: 'Outstanding Before Edit',
                      value: (
                          Number(voucher.max_amount) - Number(voucher.amount)
                      ).toFixed(2),
                      role: 'outstanding' as const,
                  },
                  {
                      label: 'Revised Payment',
                      value: form.data.amount,
                      role: 'payment' as const,
                  },
                  {
                      label: 'Remaining Outstanding',
                      value: (
                          Number(voucher.max_amount) -
                          Number(form.data.amount || 0)
                      ).toFixed(2),
                      role: 'outstanding' as const,
                  },
              ];

    const openConfirmation = (event: React.FormEvent) => {
        event.preventDefault();
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    const submitUpdate = () => {
        form.put(urls.update, {
            onSuccess: () => setConfirmOpen(false),
            onError: (errors) =>
                setConfirmErrors([...new Set(Object.values(errors))]),
        });
    };

    return (
        <>
            <Head title={`Edit Voucher ${voucher.voucher_number}`} />
            <LrfPage
                title={`Edit Voucher ${voucher.voucher_number}`}
                subtitle={`${voucher.hire_number ?? 'Lorry Hire'}${voucher.transporter_name ? ` · ${voucher.transporter_name}` : ''}`}
                backHref={urls.show}
                backLabel="Back to voucher"
            >
                <form onSubmit={openConfirmation} className="space-y-4">
                    <LrfSection
                        step={1}
                        tone="receipt"
                        title="Voucher payment details"
                        description="Adjust payment amount, mode, date or reference before settlement."
                    >
                        <div className="grid gap-4 md:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="amount" required>
                                    Payment amount
                                    {voucher.max_amount
                                        ? ` (Max ${formatAmount(voucher.max_amount)})`
                                        : ''}
                                </Label>
                                <NumericInput
                                    decimals={2}
                                    min={0.01}
                                    id="amount"
                                    name="amount"
                                    value={form.data.amount}
                                    onChange={(value) =>
                                        form.setData('amount', value)
                                    }
                                    required
                                />
                                <InputError message={form.errors.amount} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="voucher_date" required>
                                    Voucher date
                                </Label>
                                <Input
                                    id="voucher_date"
                                    name="voucher_date"
                                    type="date"
                                    value={form.data.voucher_date}
                                    onChange={(e) =>
                                        form.setData(
                                            'voucher_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={form.errors.voucher_date}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="payment_type" required>
                                    Payment type
                                </Label>
                                <select
                                    id="payment_type"
                                    name="payment_type"
                                    value={form.data.payment_type}
                                    onChange={(e) =>
                                        form.setData(
                                            'payment_type',
                                            e.target.value,
                                        )
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    required
                                >
                                    {paymentTypeOptions.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={form.errors.payment_type}
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="payment_mode" required>
                                    Payment mode
                                </Label>
                                <select
                                    id="payment_mode"
                                    name="payment_mode"
                                    value={form.data.payment_mode}
                                    onChange={(e) => {
                                        const nextMode = e.target.value;
                                        form.setData((current) => ({
                                            ...current,
                                            payment_mode: nextMode,
                                            ...(nextMode !== 'paid_to_pump'
                                                ? {
                                                      pump_vendor_party_id: '',
                                                      pump_reference: '',
                                                  }
                                                : {}),
                                        }));
                                    }}
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    required
                                >
                                    {paymentModeOptions.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={form.errors.payment_mode}
                                />
                            </div>

                            {form.data.payment_mode === 'bank' ? (
                                <div className="space-y-2">
                                    <Label htmlFor="bank_cash_account_id">
                                        Bank account
                                    </Label>
                                    <select
                                        id="bank_cash_account_id"
                                        name="bank_cash_account_id"
                                        value={form.data.bank_cash_account_id}
                                        onChange={(e) =>
                                            form.setData(
                                                'bank_cash_account_id',
                                                e.target.value,
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        <option value="">Select bank</option>
                                        {bankCashAccounts.map((acc) => (
                                            <option key={acc.id} value={acc.id}>
                                                {acc.name}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={
                                            form.errors.bank_cash_account_id
                                        }
                                    />
                                </div>
                            ) : null}

                            {form.data.payment_mode === 'paid_to_pump' ? (
                                <div className="space-y-2">
                                    <SearchablePartySelect
                                        id="pump_vendor_party_id"
                                        name="pump_vendor_party_id"
                                        label="Pump Name"
                                        required
                                        options={pumpVendors}
                                        searchUrl={urls.parties_options}
                                        role="pump_vendor"
                                        createStoreUrl={urls.parties_store}
                                        createLabel="+ Add"
                                        value={form.data.pump_vendor_party_id}
                                        onPartyChange={(party) => {
                                            form.setData((current) => ({
                                                ...current,
                                                pump_vendor_party_id:
                                                    party?.id ?? '',
                                                pump_reference:
                                                    party?.name ?? '',
                                            }));
                                            form.clearErrors(
                                                'pump_vendor_party_id',
                                                'pump_reference',
                                            );
                                        }}
                                        emptyMessage="No pump vendors in this branch."
                                        error={
                                            form.errors.pump_vendor_party_id ??
                                            form.errors.pump_reference
                                        }
                                    />
                                    {form.data.pump_vendor_party_id === '' &&
                                    form.data.pump_reference !== '' ? (
                                        <p className="text-xs text-muted-foreground">
                                            Current pump reference:{' '}
                                            {form.data.pump_reference}
                                        </p>
                                    ) : null}
                                </div>
                            ) : null}

                            <div className="space-y-2 md:col-span-2">
                                <Label htmlFor="remark" required>
                                    Edit remark
                                </Label>
                                <textarea
                                    id="remark"
                                    name="remark"
                                    rows={3}
                                    value={form.data.remark}
                                    onChange={(e) =>
                                        form.setData('remark', e.target.value)
                                    }
                                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                    required
                                />
                                <InputError message={form.errors.remark} />
                            </div>
                        </div>
                    </LrfSection>

                    <div className="flex items-center justify-end gap-3">
                        <Button asChild variant="outline">
                            <Link href={urls.show}>Cancel</Link>
                        </Button>
                        <Button
                            type="submit"
                            variant="primary"
                            disabled={form.processing}
                        >
                            Save changes
                        </Button>
                    </div>
                </form>

                <ConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    tone="update"
                    size="medium"
                    title={`Confirm Voucher Update — ${voucher.voucher_number}`}
                    processing={form.processing}
                    error={
                        confirmErrors.length > 0 ? (
                            <ConfirmationErrorSummary
                                subject="The voucher"
                                errors={confirmErrors}
                            />
                        ) : undefined
                    }
                    onConfirm={submitUpdate}
                >
                    <ConfirmationSection
                        title="Voucher"
                        icon={ReceiptText}
                        tone="financial"
                    >
                        <ConfirmationInfoGrid
                            columns={2}
                            items={[
                                {
                                    label: 'Voucher No.',
                                    value: voucher.voucher_number,
                                },
                                {
                                    label: 'Payee',
                                    value: voucher.transporter_name,
                                },
                                {
                                    label: 'Lorry Hire No.',
                                    value: voucher.hire_number,
                                },
                                {
                                    label: 'Bilty No.',
                                    value: voucher.lr_number,
                                },
                            ]}
                        />
                    </ConfirmationSection>
                    {changes.length > 0 ? (
                        <ChangeComparisonTable changes={changes} />
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No field changes detected.
                        </p>
                    )}
                    <ConfirmationSummaryCards
                        items={outstandingCards}
                        testId="voucher-edit-summary"
                    />
                    <ConfirmationEditRemark remark={form.data.remark} />
                </ConfirmationDialog>
            </LrfPage>
        </>
    );
}
