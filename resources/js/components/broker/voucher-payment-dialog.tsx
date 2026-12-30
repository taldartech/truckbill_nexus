import { Link, useForm, useHttp } from '@inertiajs/react';
import { Check, IndianRupee, Pencil } from 'lucide-react';
import { type ReactNode, useEffect, useMemo, useState } from 'react';
import {
    PaymentConfirmationDialog,
    type PaymentConfirmationReview,
} from '@/components/broker/payment-confirmation-dialog';
import { QuickCreateBankCashSheet } from '@/components/masters/quick-create-bank-cash-sheet';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    type PartyOption,
    SearchablePartySelect,
} from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NumericInput } from '@/components/numeric-input';
import { cn } from '@/lib/utils';
import { formatAmount, formatPercent } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type Option = { value: string; label: string };

/** Payment mode with the server-derived status a new voucher starts in. */
export type PaymentModeOption = Option & { initial_status_label?: string };

type ContextHire = {
    id: string;
    hire_number: string;
    lr_number: string | null;
    freight_total: string | null;
    paid_amount: string | null;
    active_voucher_amount: string | null;
    remaining_payable: string | null;
    shortage_damage_amount: string | null;
};

type PaymentContext = {
    payee: {
        name: string | null;
        mobile: string | null;
        short_name: string | null;
        beneficiary_id: string | null;
        tds_percent: string | null;
    };
    vehicle_registration: string | null;
    book_balance: string | null;
    hires: ContextHire[];
    previous_payments: Array<{
        id: string;
        voucher_number: string;
        hire_number: string;
        lr_number?: string | null;
        voucher_date: string | null;
        payment_type: string;
        payment_mode: string | null;
        amount: string | null;
        status: string;
        bank_cash_account_name?: string | null;
        pump_reference?: string | null;
        is_combined?: boolean;
        urls?: { show?: string };
    }>;
    payment_type_options: Option[];
    payment_mode_options: PaymentModeOption[];
    bank_cash_accounts: Array<{ id: string; name: string }>;
    pump_vendors: PartyOption[];
    today: string;
    bank_cash_store_url: string;
    parties_options_url: string;
    parties_store_url: string | null;
    permissions: {
        can_create_bank_cash: boolean;
        can_create_party: boolean;
    };
};

type PaymentForm = {
    lines: Array<{ lorry_hire_id: string; amount: string }>;
    payment_type: string;
    payment_mode: string;
    voucher_date: string;
    bank_cash_account_id: string;
    pump_vendor_party_id: string;
    pump_reference: string;
    remark: string;
    confirm_duplicate: boolean;
};

export type VoucherPaymentUrls = {
    payment_context: string;
    voucher_store: string;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    hireIds: string[];
    urls: VoucherPaymentUrls;
    onRecorded?: (hireIds: string[]) => void;
};

const ADJUST_IN_ADVANCE = 'adjust_in_advance';

function toNumber(value: string | null | undefined): number | null {
    if (value === null || value === undefined || value.trim() === '') {
        return null;
    }
    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : null;
}

function sum(values: Array<number | null>): number {
    return values.reduce<number>((total, value) => total + (value ?? 0), 0);
}

/**
 * Legacy rule: Final when every hire is paid in full, otherwise Advance.
 */
function derivePaymentType(
    hires: ContextHire[],
    lines: PaymentForm['lines'],
): string {
    const settlesAll = lines.every((line) => {
        const remaining = toNumber(
            hires.find((hire) => hire.id === line.lorry_hire_id)
                ?.remaining_payable ?? null,
        );
        const amount = toNumber(line.amount);

        return (
            remaining !== null &&
            amount !== null &&
            Math.abs(remaining - amount) < 0.005
        );
    });

    return settlesAll ? 'final' : 'advance';
}

export function VoucherPaymentDialog({
    open,
    onOpenChange,
    hireIds,
    urls,
    onRecorded,
}: Props) {
    const [context, setContext] = useState<PaymentContext | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [typeTouched, setTypeTouched] = useState(false);
    const [showClientErrors, setShowClientErrors] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [quickBankOpen, setQuickBankOpen] = useState(false);
    const [bankAccounts, setBankAccounts] = useState<
        Array<{ id: string; name: string }>
    >([]);
    const contextRequest = useHttp<Record<string, never>, PaymentContext>({});

    const form = useForm<PaymentForm>({
        lines: [],
        payment_type: 'advance',
        payment_mode: '',
        voucher_date: '',
        bank_cash_account_id: '',
        pump_vendor_party_id: '',
        pump_reference: '',
        remark: '',
        confirm_duplicate: false,
    });

    const hireKey = hireIds.join(',');

    useEffect(() => {
        if (!open) {
            setContext(null);
            setLoadError(null);
            setTypeTouched(false);
            setShowClientErrors(false);
            setConfirmOpen(false);
            form.reset();
            form.clearErrors();
            return;
        }
        if (hireKey === '') {
            return;
        }
        setContext(null);
        setLoadError(null);
        setTypeTouched(false);
        setShowClientErrors(false);
        form.clearErrors();
        let active = true;
        const query = new URLSearchParams();
        for (const id of hireKey.split(',')) {
            query.append('hire_ids[]', id);
        }
        void contextRequest.get(`${urls.payment_context}?${query}`, {
            onSuccess: (payload) => {
                if (!active) {
                    return;
                }
                setContext(payload);
                setBankAccounts(payload.bank_cash_accounts);
                form.setData({
                    lines: payload.hires.map((hire) => ({
                        lorry_hire_id: hire.id,
                        amount: '',
                    })),
                    payment_type: 'advance',
                    payment_mode: '',
                    voucher_date: payload.today,
                    bank_cash_account_id: '',
                    pump_vendor_party_id: '',
                    pump_reference: '',
                    remark: '',
                    confirm_duplicate: false,
                });
            },
            onError: (errors) => {
                if (!active) {
                    return;
                }
                setLoadError(
                    Object.values(errors)[0] ??
                        'These Lorry Hires cannot be paid together.',
                );
            },
            onHttpException: () => {
                if (!active) {
                    return false;
                }
                setLoadError('Unable to load payment details. Try again.');

                return false;
            },
            onNetworkError: () => {
                if (!active) {
                    return false;
                }
                setLoadError(
                    'Network error while loading payment details. Try again.',
                );

                return false;
            },
        });
        return () => {
            active = false;
        };
        // Reload only when the dialog opens for a different hire selection.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, hireKey]);

    const hires = useMemo(() => context?.hires ?? [], [context]);
    const isBulk = hires.length > 1;
    const isAdjustment = form.data.payment_mode === ADJUST_IN_ADVANCE;
    const bookBalance = toNumber(context?.book_balance ?? null);
    const totalRemaining = sum(
        hires.map((hire) => toNumber(hire.remaining_payable)),
    );
    const totalPayment = sum(
        form.data.lines.map((line) => toNumber(line.amount)),
    );
    const maxAdjustment =
        bookBalance === null ? null : Math.min(bookBalance, totalRemaining);

    const clientErrors = useMemo(() => {
        const errors: Record<string, string> = {};
        form.data.lines.forEach((line, index) => {
            const hire = hires.find((row) => row.id === line.lorry_hire_id);
            const amount = toNumber(line.amount);
            const remaining = toNumber(hire?.remaining_payable ?? null);
            if (amount === null) {
                errors[`lines.${index}.amount`] = 'Enter the payment amount.';
            } else if (amount <= 0) {
                errors[`lines.${index}.amount`] =
                    'Payment amount must be greater than zero.';
            } else if (remaining !== null && amount > remaining + 0.0001) {
                errors[`lines.${index}.amount`] =
                    `Payment amount cannot exceed the remaining payable of ${formatInr(remaining)}.`;
            } else if (
                isAdjustment &&
                !isBulk &&
                bookBalance !== null &&
                amount > bookBalance + 0.0001
            ) {
                errors[`lines.${index}.amount`] =
                    `Adjustment amount cannot exceed the available Book Balance of ${formatInr(bookBalance)}.`;
            }
        });
        if (
            isAdjustment &&
            isBulk &&
            bookBalance !== null &&
            totalPayment > bookBalance + 0.0001
        ) {
            errors.lines = `Total adjustment of ${formatInr(totalPayment)} cannot exceed the available Book Balance of ${formatInr(bookBalance)}.`;
        }
        if (form.data.payment_mode === '') {
            errors.payment_mode = 'Select the payment mode.';
        }
        if (
            form.data.payment_mode === 'paid_to_pump' &&
            form.data.pump_vendor_party_id === ''
        ) {
            errors.pump_vendor_party_id = 'Select the Pump for Paid to Pump.';
        }
        if (form.data.voucher_date === '') {
            errors.voucher_date = 'Select the payment date.';
        }

        return errors;
    }, [form.data, hires, isAdjustment, isBulk, bookBalance, totalPayment]);

    const isImmediate = (key: string): boolean => {
        if (key === 'lines') {
            return true;
        }
        const match = /^lines\.(\d+)\.amount$/.exec(key);

        return (
            match !== null && form.data.lines[Number(match[1])]?.amount !== ''
        );
    };
    const errorFor = (key: string): string | undefined => {
        const serverErrors = form.errors as Record<string, string | undefined>;

        return (
            serverErrors[key] ??
            (showClientErrors || isImmediate(key)
                ? clientErrors[key]
                : undefined)
        );
    };
    const hasClientErrors = Object.keys(clientErrors).length > 0;

    const setLineAmount = (index: number, amount: string) => {
        const lines = form.data.lines.map((line, position) =>
            position === index ? { ...line, amount } : line,
        );
        form.setData((current) => ({
            ...current,
            lines,
            confirm_duplicate: false,
            payment_type: typeTouched
                ? current.payment_type
                : derivePaymentType(hires, lines),
        }));
        form.clearErrors(`lines.${index}.amount` as keyof PaymentForm);
    };

    const label = (options: Option[] | undefined, value: string): string =>
        options?.find((option) => option.value === value)?.label ?? '—';

    const review = () => {
        setShowClientErrors(true);
        if (!hasClientErrors) {
            setConfirmErrors([]);
            setConfirmOpen(true);
        }
    };

    const submit = () => {
        setConfirmErrors([]);
        form.post(urls.voucher_store, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setConfirmOpen(false);
                onOpenChange(false);
                onRecorded?.(hires.map((hire) => hire.id));
            },
            onError: (errors) => {
                const { confirm_duplicate: _duplicate, ...others } = errors;
                setConfirmErrors([...new Set(Object.values(others))]);
            },
        });
    };

    const paymentReview = (
        payment: PaymentContext,
    ): PaymentConfirmationReview => {
        const mode = form.data.payment_mode;
        const usesAccount = mode === 'bank' || mode === 'cash';

        return {
            title: isBulk
                ? `Confirm Payment — ${hires.length} Lorry Hires`
                : `Confirm Voucher Payment — ${hires[0]?.hire_number ?? ''}`,
            payee: {
                name: payment.payee.name,
                mobile: payment.payee.mobile,
                shortName: payment.payee.short_name,
                beneficiaryId: payment.payee.beneficiary_id,
                tdsPercent: payment.payee.tds_percent,
                truck: payment.vehicle_registration,
                bank: null,
            },
            details: {
                date: form.data.voucher_date,
                paymentType: label(
                    payment.payment_type_options,
                    form.data.payment_type,
                ),
                paymentMode: label(payment.payment_mode_options, mode),
                accountLabel: mode === 'cash' ? 'Cash Account' : 'Bank Account',
                account: usesAccount
                    ? (bankAccounts.find(
                          (account) =>
                              account.id === form.data.bank_cash_account_id,
                      )?.name ?? null)
                    : null,
                pumpReference:
                    mode === 'paid_to_pump'
                        ? form.data.pump_reference.trim()
                        : null,
                initialStatus:
                    payment.payment_mode_options.find(
                        (option) => option.value === mode,
                    )?.initial_status_label ?? null,
                remark: form.data.remark.trim() || null,
            },
            rows: form.data.lines.map((line) => {
                const hire = hires.find((row) => row.id === line.lorry_hire_id);
                const existing = toNumber(hire?.remaining_payable ?? null);
                const allocated = toNumber(line.amount) ?? 0;

                return {
                    key: line.lorry_hire_id,
                    biltyNumber: hire?.lr_number ?? null,
                    hireNumber: hire?.hire_number ?? '—',
                    existingBalance: existing,
                    allocated,
                    adjustment: 0,
                    remaining: existing === null ? null : existing - allocated,
                };
            }),
            showAdjustments: false,
            bookBalance: isAdjustment ? bookBalance : null,
        };
    };

    const accountOptions: ComboboxOption[] = bankAccounts.map((account) => ({
        id: account.id,
        label: account.name,
    }));

    const title = isBulk
        ? `Voucher Payment — ${hires.length} Lorry Hires`
        : `Voucher Payment — ${hires[0]?.hire_number ?? ''}`;

    return (
        <>
            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (!form.processing) {
                        onOpenChange(next);
                    }
                }}
            >
                <DialogContent
                    className={cn(
                        'fb-pay-dialog gap-0 overflow-hidden border border-slate-200 p-0',
                        isBulk ? 'sm:max-w-6xl' : 'sm:max-w-3xl',
                    )}
                    data-testid="voucher-payment-modal"
                >
                    <DialogHeader className="border-b border-slate-200 bg-slate-50 px-4 py-3 text-left">
                        <DialogTitle className="text-base font-extrabold text-slate-900">
                            {context ? title : 'Voucher Payment'}
                        </DialogTitle>
                    </DialogHeader>

                    {loadError ? (
                        <p
                            role="alert"
                            className="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                        >
                            {loadError}
                        </p>
                    ) : null}

                    {!context && !loadError ? (
                        <p className="py-6 text-center text-sm text-slate-500">
                            Loading payment details…
                        </p>
                    ) : null}

                    {context ? (
                        <form
                            id="voucher-payment-form"
                            className="fb-pay-dialog__body space-y-0"
                            noValidate
                            onSubmit={(event) => {
                                event.preventDefault();
                                review();
                            }}
                        >
                            <LegacyPayPanel
                                title="Previous Payments"
                                testId="voucher-panel-previous-payments"
                                flush
                            >
                                {context.previous_payments.length === 0 ? (
                                    <p className="text-sm text-slate-500">
                                        No previous payments for the selected
                                        Lorry Hire(s).
                                    </p>
                                ) : (
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-sm">
                                            <thead className="bg-slate-50 text-left text-xs text-slate-600">
                                                <tr>
                                                    <th className="px-2 py-1">
                                                        Voucher
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        FR No
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        Date
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        Type / Mode
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        Account / Pump
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        Status
                                                    </th>
                                                    <th className="px-2 py-1 text-end">
                                                        Amount
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {context.previous_payments.map(
                                                    (payment) => (
                                                        <tr
                                                            key={payment.id}
                                                            className="border-t border-slate-100"
                                                        >
                                                            <td className="px-2 py-1">
                                                                {payment.urls
                                                                    ?.show ? (
                                                                    <Link
                                                                        href={
                                                                            payment
                                                                                .urls
                                                                                .show
                                                                        }
                                                                        className="font-medium text-[#2FB36F] underline-offset-2 hover:underline"
                                                                    >
                                                                        {
                                                                            payment.voucher_number
                                                                        }
                                                                    </Link>
                                                                ) : (
                                                                    payment.voucher_number
                                                                )}
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {
                                                                    payment.hire_number
                                                                }
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {payment.voucher_date ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {
                                                                    payment.payment_type
                                                                }{' '}
                                                                /{' '}
                                                                {payment.payment_mode ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {payment.pump_reference
                                                                    ? `Pump: ${payment.pump_reference}`
                                                                    : (payment.bank_cash_account_name ??
                                                                      '—')}
                                                            </td>
                                                            <td className="px-2 py-1 capitalize">
                                                                <span>
                                                                    {payment.status.replace(
                                                                        '_',
                                                                        ' ',
                                                                    )}
                                                                </span>
                                                                {payment.is_combined ? (
                                                                    <span className="ml-1.5 rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-medium text-emerald-800 normal-case">
                                                                        Combined
                                                                    </span>
                                                                ) : null}
                                                            </td>
                                                            <td className="px-2 py-1 text-end tabular-nums">
                                                                {formatAmount(
                                                                    payment.amount,
                                                                )}
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                            </LegacyPayPanel>

                            <LegacyPayPanel
                                title="Transporter Details"
                                testId="voucher-panel-transporter"
                            >
                                <div className="fb-pay-facts fb-pay-facts--7">
                                    <Fact
                                        label="Transporter"
                                        value={context.payee.name}
                                    />
                                    <Fact
                                        label="Mobile"
                                        value={context.payee.mobile}
                                    />
                                    <Fact
                                        label="Short Name"
                                        value={context.payee.short_name}
                                    />
                                    <Fact
                                        label="Beneficiary ID"
                                        value={context.payee.beneficiary_id}
                                    />
                                    <Fact
                                        label="TDS Percentage"
                                        value={formatPercent(
                                            context.payee.tds_percent,
                                        )}
                                    />
                                    <Fact
                                        label="Truck Number"
                                        value={context.vehicle_registration}
                                        accent
                                    />
                                    <Fact
                                        label="Book Balance"
                                        value={formatAmount(
                                            context.book_balance,
                                        )}
                                    />
                                </div>
                            </LegacyPayPanel>

                            <LegacyPayPanel
                                title="Payment Allocation"
                                testId="voucher-panel-allocation"
                                flush
                                alloc
                                icon={
                                    <IndianRupee
                                        className="size-3.5 text-[#2FB36F]"
                                        aria-hidden
                                    />
                                }
                            >
                                <div className="table-responsive overflow-x-auto">
                                    <table className="fb-pay-table mb-0 w-full table-fixed">
                                        <thead>
                                            <tr>
                                                <th className="w-[16%] px-3 py-2">
                                                    FR No.
                                                </th>
                                                <th className="w-[22%] px-3 py-2">
                                                    LR Number
                                                </th>
                                                <th className="w-[24%] px-3 py-2">
                                                    Balance Amount
                                                </th>
                                                <th className="px-3 py-2">
                                                    Payment Amount
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {form.data.lines.map(
                                                (line, index) => {
                                                    const hire = hires.find(
                                                        (row) =>
                                                            row.id ===
                                                            line.lorry_hire_id,
                                                    );
                                                    const error = errorFor(
                                                        `lines.${index}.amount`,
                                                    );

                                                    return (
                                                        <tr
                                                            key={
                                                                line.lorry_hire_id
                                                            }
                                                            className="border-t border-slate-100 align-top"
                                                        >
                                                            <td className="px-3 py-2 font-medium">
                                                                {displayHireNumber(
                                                                    hire?.hire_number,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {hire?.lr_number ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-3 py-2 tabular-nums">
                                                                {formatAmount(
                                                                    hire?.remaining_payable,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                <NumericInput
                                                                    decimals={2}
                                                                    className="w-full tabular-nums"
                                                                    aria-label={`Payment amount for ${hire?.hire_number ?? 'Lorry Hire'}`}
                                                                    aria-invalid={
                                                                        error
                                                                            ? true
                                                                            : undefined
                                                                    }
                                                                    value={
                                                                        line.amount
                                                                    }
                                                                    onChange={(
                                                                        next,
                                                                    ) =>
                                                                        setLineAmount(
                                                                            index,
                                                                            next,
                                                                        )
                                                                    }
                                                                />
                                                                {error ? (
                                                                    <p
                                                                        role="alert"
                                                                        className="mt-1 text-xs text-destructive"
                                                                    >
                                                                        {error}
                                                                    </p>
                                                                ) : null}
                                                            </td>
                                                        </tr>
                                                    );
                                                },
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                                <div className="fb-pay-total">
                                    <span>Total Payment Amount</span>
                                    <strong>{formatInr(totalPayment)}</strong>
                                </div>
                                {errorFor('lines') ? (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {errorFor('lines')}
                                    </p>
                                ) : null}
                            </LegacyPayPanel>

                            <LegacyPayPanel
                                title="Payment Details"
                                testId="voucher-panel-payment-details"
                                icon={
                                    <Pencil
                                        className="size-3.5 text-[#2FB36F]"
                                        aria-hidden
                                    />
                                }
                            >
                                <div className="fb-pay-fields fb-pay-fields--4">
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="voucher_payment_type"
                                            required
                                        >
                                            Payment Type
                                        </Label>
                                        <select
                                            id="voucher_payment_type"
                                            value={form.data.payment_type}
                                            onChange={(event) => {
                                                setTypeTouched(true);
                                                form.setData(
                                                    'payment_type',
                                                    event.target.value,
                                                );
                                            }}
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            {context.payment_type_options.map(
                                                (option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                        <FieldError
                                            message={errorFor('payment_type')}
                                        />
                                    </div>

                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="voucher_payment_mode"
                                            required
                                        >
                                            Payment Mode
                                        </Label>
                                        <select
                                            id="voucher_payment_mode"
                                            name="payment_mode"
                                            value={form.data.payment_mode}
                                            onChange={(event) => {
                                                const nextMode =
                                                    event.target.value;
                                                form.setData((current) => ({
                                                    ...current,
                                                    payment_mode: nextMode,
                                                    ...(nextMode !==
                                                    'paid_to_pump'
                                                        ? {
                                                              pump_vendor_party_id:
                                                                  '',
                                                              pump_reference:
                                                                  '',
                                                          }
                                                        : {}),
                                                    confirm_duplicate: false,
                                                }));
                                                form.clearErrors();
                                            }}
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            <option value="">
                                                Select Payment Mode
                                            </option>
                                            {context.payment_mode_options.map(
                                                (option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                        <FieldError
                                            message={errorFor('payment_mode')}
                                        />
                                    </div>

                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="voucher_payment_date"
                                            required={false}
                                        >
                                            Payment Date
                                        </Label>
                                        <Input
                                            id="voucher_payment_date"
                                            type="date"
                                            value={form.data.voucher_date}
                                            onChange={(event) =>
                                                form.setData(
                                                    'voucher_date',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <FieldError
                                            message={errorFor('voucher_date')}
                                        />
                                    </div>

                                    <div className="space-y-1">
                                        <Label htmlFor="voucher_remark">
                                            Remarks
                                        </Label>
                                        <Input
                                            id="voucher_remark"
                                            value={form.data.remark}
                                            placeholder="Enter remarks"
                                            onChange={(event) =>
                                                form.setData(
                                                    'remark',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>

                                    {isAdjustment ? (
                                        <p
                                            className="rounded-md border border-[#bae6fd] bg-[#f0f9ff] px-3 py-2 text-sm text-slate-700 sm:col-span-2 lg:col-span-3"
                                            data-testid="adjustment-limit"
                                        >
                                            Available Book Balance{' '}
                                            <strong>
                                                {formatAmount(
                                                    context.book_balance,
                                                )}
                                            </strong>{' '}
                                            · Maximum adjustment{' '}
                                            <strong>
                                                {formatAmount(maxAdjustment)}
                                            </strong>
                                            . Posts Dr Transporter Payable / Cr
                                            Transporter Advance; no Bank or Cash
                                            payment.
                                        </p>
                                    ) : null}

                                    {form.data.payment_mode === 'bank' ||
                                    form.data.payment_mode === 'cash' ? (
                                        <div className="sm:col-span-2">
                                            <SearchableCombobox
                                                id="voucher_bank_cash_account_id"
                                                name="bank_cash_account_id"
                                                label={
                                                    form.data.payment_mode ===
                                                    'cash'
                                                        ? 'Cash Account'
                                                        : 'Bank Account'
                                                }
                                                options={accountOptions}
                                                value={
                                                    form.data
                                                        .bank_cash_account_id
                                                }
                                                onValueChange={(next) =>
                                                    form.setData(
                                                        'bank_cash_account_id',
                                                        next,
                                                    )
                                                }
                                                placeholder="Search account…"
                                                emptyMessage="No bank accounts in this branch."
                                                error={errorFor(
                                                    'bank_cash_account_id',
                                                )}
                                                addAction={
                                                    context.permissions
                                                        .can_create_bank_cash
                                                        ? {
                                                              label: '+ Add',
                                                              onClick: () =>
                                                                  setQuickBankOpen(
                                                                      true,
                                                                  ),
                                                          }
                                                        : undefined
                                                }
                                            />
                                        </div>
                                    ) : null}

                                    {form.data.payment_mode ===
                                    'paid_to_pump' ? (
                                        <div>
                                            <SearchablePartySelect
                                                id="voucher_pump_vendor_party_id"
                                                name="pump_vendor_party_id"
                                                label="Pump Name"
                                                required
                                                options={context.pump_vendors}
                                                searchUrl={
                                                    context.parties_options_url
                                                }
                                                role="pump_vendor"
                                                createStoreUrl={
                                                    context.permissions
                                                        .can_create_party
                                                        ? context.parties_store_url
                                                        : null
                                                }
                                                createLabel="Add"
                                                value={
                                                    form.data
                                                        .pump_vendor_party_id
                                                }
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
                                                    errorFor(
                                                        'pump_vendor_party_id',
                                                    ) ??
                                                    errorFor('pump_reference')
                                                }
                                            />
                                        </div>
                                    ) : null}
                                </div>

                                {form.errors.confirm_duplicate ? (
                                    <div
                                        role="alert"
                                        className="space-y-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                                    >
                                        <p>{form.errors.confirm_duplicate}</p>
                                        <label className="flex items-center gap-2 font-medium">
                                            <input
                                                type="checkbox"
                                                className="size-4"
                                                checked={
                                                    form.data.confirm_duplicate
                                                }
                                                onChange={(event) =>
                                                    form.setData(
                                                        'confirm_duplicate',
                                                        event.target.checked,
                                                    )
                                                }
                                            />
                                            This is not a duplicate — record it
                                        </label>
                                    </div>
                                ) : null}
                            </LegacyPayPanel>
                        </form>
                    ) : null}

                    <DialogFooter className="fb-pay-dialog__footer">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={form.processing}
                            onClick={() => onOpenChange(false)}
                        >
                            Close
                        </Button>
                        {context ? (
                            <Button
                                type="submit"
                                form="voucher-payment-form"
                                size="sm"
                                disabled={form.processing}
                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                <Check className="size-3.5" aria-hidden />
                                Submit Payment
                            </Button>
                        ) : null}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {context ? (
                <PaymentConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    review={paymentReview(context)}
                    processing={form.processing}
                    errors={confirmErrors}
                    duplicate={
                        form.errors.confirm_duplicate
                            ? {
                                  message: form.errors.confirm_duplicate,
                                  confirmed: form.data.confirm_duplicate,
                                  onConfirmedChange: (confirmed) =>
                                      form.setData(
                                          'confirm_duplicate',
                                          confirmed,
                                      ),
                              }
                            : null
                    }
                    onConfirm={submit}
                />
            ) : null}

            {quickBankOpen && context ? (
                <QuickCreateBankCashSheet
                    open={quickBankOpen}
                    onOpenChange={setQuickBankOpen}
                    storeUrl={context.bank_cash_store_url}
                    onCreated={(account) => {
                        setBankAccounts((current) =>
                            current.some((row) => row.id === account.id)
                                ? current
                                : [
                                      ...current,
                                      { id: account.id, name: account.name },
                                  ],
                        );
                        form.setData('bank_cash_account_id', account.id);
                        setQuickBankOpen(false);
                    }}
                />
            ) : null}
        </>
    );
}

function displayHireNumber(hireNumber?: string | null): string {
    if (!hireNumber) {
        return '—';
    }

    return hireNumber.startsWith('#') ? hireNumber : `#${hireNumber}`;
}

export function LegacyPayPanel({
    title,
    testId,
    children,
    flush = false,
    alloc = false,
    icon,
}: {
    title: string;
    testId: string;
    children: ReactNode;
    flush?: boolean;
    alloc?: boolean;
    icon?: ReactNode;
}) {
    return (
        <section
            data-testid={testId}
            className={
                alloc ? 'fb-pay-panel fb-pay-panel--alloc' : 'fb-pay-panel'
            }
        >
            <div className="fb-pay-panel__head">
                {icon}
                {title}
            </div>
            <div
                className={
                    flush ? 'fb-pay-panel__body--flush' : 'fb-pay-panel__body'
                }
            >
                {children}
            </div>
        </section>
    );
}

export function Fact({
    label,
    value,
    accent = false,
}: {
    label: string;
    value: string | null;
    accent?: boolean;
}) {
    return (
        <div className="fb-pay-fact">
            <span className="fb-pay-fact__label">{label}</span>
            <div
                className={
                    accent
                        ? 'fb-pay-fact__value fb-pay-fact__value--accent'
                        : 'fb-pay-fact__value'
                }
            >
                {value ?? '—'}
            </div>
        </div>
    );
}

export function FieldError({ message }: { message?: string }) {
    return message ? (
        <p role="alert" className="text-xs text-destructive">
            {message}
        </p>
    ) : null;
}
