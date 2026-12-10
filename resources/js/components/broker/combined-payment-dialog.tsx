import { useForm, useHttp } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import {
    PaymentConfirmationDialog,
    type PaymentConfirmationReview,
} from '@/components/broker/payment-confirmation-dialog';
import {
    Fact,
    FieldError,
    LegacyPayPanel,
    type PaymentModeOption,
} from '@/components/broker/voucher-payment-dialog';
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
import { formatAmount, formatPercent } from '@/lib/display-format';
import { formatInr } from '@/lib/money';
import { cn } from '@/lib/utils';

type Option = { value: string; label: string };

export type CombinedPaymentHistoryRow = {
    id: string;
    payment_date: string | null;
    payment_type: string;
    payment_mode: string | null;
    payment_mode_value?: string | null;
    bank_cash_account_id?: string | null;
    account: string | null;
    amount: string | null;
    offset_amount: string | null;
    remark: string | null;
    created_by: string | null;
    status: string | null;
    status_label: string | null;
    next_status: string | null;
    next_status_label: string | null;
    status_url: string | null;
    lines: Array<{
        lr_number: string | null;
        hire_number: string | null;
        balance: string | null;
        allocation: string | null;
        cash: string | null;
        offset: string | null;
    }>;
    vouchers: Array<{
        id: string;
        voucher_number: string;
        hire_number: string | null;
        lr_number: string | null;
        amount: string | null;
        status: string;
        status_label: string;
        show_url: string;
    }>;
};

type PayContext = {
    group: {
        id: string;
        group_number: string;
        vehicle_registration: string | null;
    };
    payee: {
        name: string | null;
        mobile: string | null;
        short_name: string | null;
        beneficiary_id: string | null;
        bank_name: string | null;
        bank_account_masked: string | null;
        bank_ifsc: string | null;
        tds_percent: string | null;
    };
    book_balance: string | null;
    group_payable: string | null;
    members: Array<{
        lorry_hire_id: string;
        hire_number: string;
        lr_number: string | null;
        balance: string | null;
    }>;
    previous_payments: CombinedPaymentHistoryRow[];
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

type Preview = {
    payment_amount: string | null;
    offset_amount: string | null;
    group_payable: string | null;
    lines: Array<{
        lorry_hire_id: string;
        lr_number: string | null;
        hire_number: string | null;
        balance: string | null;
        allocation: string | null;
        cash: string | null;
        offset: string | null;
    }>;
};

type PaymentForm = {
    amount: string;
    payment_type: string;
    payment_mode: string;
    voucher_date: string;
    bank_cash_account_id: string;
    pump_vendor_party_id: string;
    pump_reference: string;
    remark: string;
    idempotency_key: string;
    confirm_duplicate: boolean;
};

export type CombinedPaymentUrls = {
    pay_context: string;
    pay_preview: string;
    pay: string;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    urls: CombinedPaymentUrls;
};

const ADJUST_IN_ADVANCE = 'adjust_in_advance';

function toNumber(value: string | null | undefined): number | null {
    if (value === null || value === undefined || value.trim() === '') {
        return null;
    }
    const parsed = Number(value);

    return Number.isFinite(parsed) ? parsed : null;
}

function newIdempotencyKey(): string {
    return typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random()}`;
}

/**
 * Legacy Combined Payment: one amount split across the group's Lorry Hires by the server.
 * Negative member balances are applied to siblings so no voucher is ever negative.
 */
export function CombinedPaymentDialog({ open, onOpenChange, urls }: Props) {
    const [context, setContext] = useState<PayContext | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [showClientErrors, setShowClientErrors] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [quickBankOpen, setQuickBankOpen] = useState(false);
    const [bankAccounts, setBankAccounts] = useState<
        Array<{ id: string; name: string }>
    >([]);
    const contextRequest = useHttp<Record<string, never>, PayContext>({});
    const previewRequest = useHttp<{ amount: string }, Preview>({
        amount: '',
    });

    const form = useForm<PaymentForm>({
        amount: '',
        payment_type: 'advance',
        payment_mode: '',
        voucher_date: '',
        bank_cash_account_id: '',
        pump_vendor_party_id: '',
        pump_reference: '',
        remark: '',
        idempotency_key: '',
        confirm_duplicate: false,
    });

    useEffect(() => {
        if (!open) {
            setContext(null);
            setLoadError(null);
            setPreview(null);
            setPreviewError(null);
            setShowClientErrors(false);
            setConfirmOpen(false);
            form.reset();
            form.clearErrors();
            return;
        }
        let active = true;
        void contextRequest.get(urls.pay_context, {
            onSuccess: (payload) => {
                if (!active) {
                    return;
                }
                setContext(payload);
                setBankAccounts(payload.bank_cash_accounts);
                form.setData((current) => ({
                    ...current,
                    voucher_date: current.voucher_date || payload.today,
                    idempotency_key:
                        current.idempotency_key || newIdempotencyKey(),
                }));
            },
            onError: (errors) => {
                if (!active) {
                    return;
                }
                setLoadError(
                    Object.values(errors)[0] ??
                        'This Linked Bilty cannot be paid together yet.',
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
        // Reload only when the dialog opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, urls.pay_context]);

    const amount = toNumber(form.data.amount);
    const groupPayable = toNumber(context?.group_payable ?? null);
    const bookBalance = toNumber(context?.book_balance ?? null);
    const isAdjustment = form.data.payment_mode === ADJUST_IN_ADVANCE;

    useEffect(() => {
        if (!context || amount === null || amount <= 0) {
            setPreview(null);
            setPreviewError(null);
            return;
        }
        const timer = window.setTimeout(() => {
            previewRequest.transform(() => ({ amount: form.data.amount }));
            void previewRequest.post(urls.pay_preview, {
                onSuccess: (response) => {
                    setPreview(response);
                    setPreviewError(null);
                },
                onError: (errors) => {
                    setPreview(null);
                    setPreviewError(
                        Object.values(errors)[0] ??
                            'Unable to allocate this amount.',
                    );
                },
                onHttpException: () => {
                    setPreview(null);
                    setPreviewError('Unable to preview the allocation.');

                    return false;
                },
            });
        }, 300);

        return () => window.clearTimeout(timer);
        // Preview follows the entered amount only.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [context, form.data.amount, urls.pay_preview]);

    const clientErrors = useMemo(() => {
        const errors: Record<string, string> = {};
        if (amount === null) {
            errors.amount = 'Enter the Combined Payment amount.';
        } else if (amount <= 0) {
            errors.amount =
                'Combined Payment amount must be greater than zero.';
        } else if (groupPayable !== null && amount > groupPayable + 0.0001) {
            errors.amount = `Combined Payment cannot exceed the group payable balance of ${formatInr(groupPayable)}.`;
        } else if (
            isAdjustment &&
            bookBalance !== null &&
            amount > bookBalance + 0.0001
        ) {
            errors.amount = `Adjustment cannot exceed the available Book Balance of ${formatInr(bookBalance)}.`;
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
    }, [amount, bookBalance, form.data, groupPayable, isAdjustment]);

    const errorFor = (key: string): string | undefined => {
        const serverErrors = form.errors as Record<string, string | undefined>;
        const immediate = key === 'amount' && form.data.amount !== '';

        return (
            serverErrors[key] ??
            (showClientErrors || immediate ? clientErrors[key] : undefined)
        );
    };

    const label = (options: Option[] | undefined, value: string): string =>
        options?.find((option) => option.value === value)?.label ?? '—';

    const review = () => {
        setShowClientErrors(true);
        if (Object.keys(clientErrors).length === 0 && preview !== null) {
            setConfirmErrors([]);
            setConfirmOpen(true);
        }
    };

    const submit = () => {
        setConfirmErrors([]);
        form.post(urls.pay, {
            preserveScroll: true,
            onSuccess: () => {
                setConfirmOpen(false);
                onOpenChange(false);
            },
            onError: (errors) => {
                const { confirm_duplicate: _duplicate, ...others } = errors;
                setConfirmErrors([...new Set(Object.values(others))]);
            },
        });
    };

    const paymentReview = (
        payment: PayContext,
        allocation: Preview,
    ): PaymentConfirmationReview => {
        const mode = form.data.payment_mode;

        return {
            title: `Confirm Combined Payment — Linked Bilty ${payment.group.group_number}`,
            payee: {
                name: payment.payee.name,
                mobile: payment.payee.mobile,
                shortName: payment.payee.short_name,
                beneficiaryId: payment.payee.beneficiary_id,
                tdsPercent: payment.payee.tds_percent,
                truck: payment.group.vehicle_registration,
                bank: payment.payee.bank_name
                    ? {
                          name: payment.payee.bank_name,
                          account: payment.payee.bank_account_masked,
                          ifsc: payment.payee.bank_ifsc,
                      }
                    : null,
            },
            details: {
                date: form.data.voucher_date,
                paymentType: label(
                    payment.payment_type_options,
                    form.data.payment_type,
                ),
                paymentMode: label(payment.payment_mode_options, mode),
                accountLabel: mode === 'cash' ? 'Cash Account' : 'Bank Account',
                account:
                    bankAccounts.find(
                        (account) =>
                            account.id === form.data.bank_cash_account_id,
                    )?.name ?? null,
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
            rows: allocation.lines.map((line) => {
                const existing = toNumber(line.balance);
                const allocated = toNumber(line.allocation) ?? 0;

                return {
                    key: line.lorry_hire_id,
                    biltyNumber: line.lr_number,
                    hireNumber: line.hire_number ?? '—',
                    existingBalance: existing,
                    allocated: toNumber(line.cash) ?? 0,
                    adjustment: toNumber(line.offset) ?? 0,
                    remaining: existing === null ? null : existing - allocated,
                };
            }),
            showAdjustments: hasOffsets,
            bookBalance: isAdjustment ? bookBalance : null,
        };
    };

    const accountOptions: ComboboxOption[] = bankAccounts.map((account) => ({
        id: account.id,
        label: account.name,
    }));
    const hasOffsets = (toNumber(preview?.offset_amount ?? null) ?? 0) > 0;
    const previewByHire = new Map(
        (preview?.lines ?? []).map((line) => [line.lorry_hire_id, line]),
    );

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
                    className="fb-pay-dialog gap-0 overflow-hidden border border-slate-200 p-0 sm:max-w-6xl"
                    data-testid="combined-payment-modal"
                >
                    <DialogHeader className="border-b border-slate-200 bg-slate-50 px-4 py-3 text-left">
                        <DialogTitle className="text-base font-extrabold text-slate-900">
                            {context
                                ? `Combined Payment — Linked Bilty ${context.group.group_number}`
                                : 'Combined Payment'}
                        </DialogTitle>
                    </DialogHeader>

                    {loadError ? (
                        <p
                            role="alert"
                            className="m-4 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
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
                            id="combined-payment-form"
                            className="fb-pay-dialog__body space-y-0"
                            onSubmit={(event) => {
                                event.preventDefault();
                                review();
                            }}
                        >
                            <LegacyPayPanel
                                title="Transporter Details"
                                testId="combined-panel-transporter"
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
                                        label="Bank"
                                        value={context.payee.bank_name}
                                    />
                                    <Fact
                                        label="Account"
                                        value={
                                            context.payee.bank_account_masked
                                        }
                                    />
                                    <Fact
                                        label="IFSC"
                                        value={context.payee.bank_ifsc}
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
                                        value={
                                            context.group.vehicle_registration
                                        }
                                        accent
                                    />
                                    <Fact
                                        label="Book Balance"
                                        value={formatAmount(
                                            context.book_balance,
                                        )}
                                    />
                                    <Fact
                                        label="Group Payable"
                                        value={formatAmount(
                                            context.group_payable,
                                        )}
                                        accent
                                    />
                                </div>
                            </LegacyPayPanel>

                            <LegacyPayPanel
                                title="Previous Combined Payments"
                                testId="combined-panel-previous"
                                flush
                            >
                                {context.previous_payments.length === 0 ? (
                                    <p className="px-3 py-2 text-sm text-slate-500">
                                        No Combined Payments recorded for this
                                        Linked Bilty yet.
                                    </p>
                                ) : (
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-sm">
                                            <thead className="bg-slate-50 text-left text-xs text-slate-600">
                                                <tr>
                                                    <th className="px-2 py-1">
                                                        Date
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        Type / Mode
                                                    </th>
                                                    <th className="px-2 py-1">
                                                        Vouchers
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
                                                            <td className="px-2 py-1 text-nowrap">
                                                                {payment.payment_date ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {
                                                                    payment.payment_type
                                                                }
                                                                {payment.payment_mode
                                                                    ? ` / ${payment.payment_mode}`
                                                                    : ''}
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {payment.vouchers
                                                                    .map(
                                                                        (
                                                                            voucher,
                                                                        ) =>
                                                                            voucher.voucher_number,
                                                                    )
                                                                    .join(
                                                                        ', ',
                                                                    ) || '—'}
                                                            </td>
                                                            <td className="px-2 py-1">
                                                                {payment.status_label ??
                                                                    '—'}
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
                                title="Payment Allocation"
                                testId="combined-panel-allocation"
                                flush
                                alloc
                            >
                                <div className="flex flex-wrap items-end gap-3 border-b border-slate-100 px-3 py-3">
                                    <div className="w-full max-w-xs space-y-1">
                                        <Label
                                            htmlFor="combined_amount"
                                            required
                                        >
                                            Combined Payment Amount
                                        </Label>
                                        <Input
                                            id="combined_amount"
                                            type="number"
                                            min="0.01"
                                            step="0.01"
                                            inputMode="decimal"
                                            className="text-end tabular-nums"
                                            aria-invalid={
                                                errorFor('amount')
                                                    ? true
                                                    : undefined
                                            }
                                            value={form.data.amount}
                                            onChange={(event) => {
                                                form.setData((current) => ({
                                                    ...current,
                                                    amount: event.target.value,
                                                    confirm_duplicate: false,
                                                }));
                                                form.clearErrors('amount');
                                            }}
                                        />
                                    </div>
                                    <p className="pb-2 text-xs text-slate-500">
                                        Split across the Lorry Hires in
                                        proportion to their balances.
                                        {previewRequest.processing
                                            ? ' Calculating…'
                                            : ''}
                                    </p>
                                </div>
                                <FieldError
                                    message={
                                        errorFor('amount') ??
                                        previewError ??
                                        undefined
                                    }
                                />
                                <div className="table-responsive overflow-x-auto">
                                    <table className="fb-pay-table mb-0 w-full">
                                        <thead>
                                            <tr>
                                                <th className="px-3 py-2">
                                                    FR No.
                                                </th>
                                                <th className="px-3 py-2">
                                                    LR Number
                                                </th>
                                                <th className="px-3 py-2 text-end">
                                                    Balance Amount
                                                </th>
                                                <th className="px-3 py-2 text-end">
                                                    Allocation
                                                </th>
                                                {hasOffsets ? (
                                                    <th className="px-3 py-2 text-end">
                                                        Negative Adjusted
                                                    </th>
                                                ) : null}
                                                <th className="px-3 py-2 text-end">
                                                    Payment Amount
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {context.members.map((member) => {
                                                const line = previewByHire.get(
                                                    member.lorry_hire_id,
                                                );
                                                const negative =
                                                    (toNumber(member.balance) ??
                                                        0) < 0;

                                                return (
                                                    <tr
                                                        key={
                                                            member.lorry_hire_id
                                                        }
                                                        className="border-t border-slate-100"
                                                    >
                                                        <td className="px-3 py-2 font-medium">
                                                            {member.hire_number}
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {member.lr_number ??
                                                                '—'}
                                                        </td>
                                                        <td
                                                            className={cn(
                                                                'px-3 py-2 text-end tabular-nums',
                                                                negative &&
                                                                    'text-destructive',
                                                            )}
                                                        >
                                                            {formatAmount(
                                                                member.balance,
                                                            )}
                                                            {negative ? (
                                                                <span className="ml-1 text-[11px]">
                                                                    (excess)
                                                                </span>
                                                            ) : null}
                                                        </td>
                                                        <td className="px-3 py-2 text-end tabular-nums">
                                                            {line
                                                                ? formatAmount(
                                                                      line.allocation,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        {hasOffsets ? (
                                                            <td className="px-3 py-2 text-end tabular-nums">
                                                                {line
                                                                    ? formatAmount(
                                                                          line.offset,
                                                                      )
                                                                    : '—'}
                                                            </td>
                                                        ) : null}
                                                        <td className="px-3 py-2 text-end font-semibold tabular-nums">
                                                            {line
                                                                ? formatAmount(
                                                                      line.cash,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                                <div className="fb-pay-total">
                                    <span>Total Payment Amount</span>
                                    <strong>
                                        {preview
                                            ? formatAmount(
                                                  preview.payment_amount,
                                              )
                                            : formatInr(amount ?? 0)}
                                    </strong>
                                </div>
                            </LegacyPayPanel>

                            <LegacyPayPanel
                                title="Payment Details"
                                testId="combined-panel-payment-details"
                            >
                                <div className="fb-pay-fields fb-pay-fields--4">
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="combined_payment_type"
                                            required
                                        >
                                            Payment Type
                                        </Label>
                                        <select
                                            id="combined_payment_type"
                                            value={form.data.payment_type}
                                            onChange={(event) =>
                                                form.setData(
                                                    'payment_type',
                                                    event.target.value,
                                                )
                                            }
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
                                            htmlFor="combined_payment_mode"
                                            required
                                        >
                                            Payment Mode
                                        </Label>
                                        <select
                                            id="combined_payment_mode"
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
                                                Select mode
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
                                            htmlFor="combined_payment_date"
                                            required
                                        >
                                            Payment Date
                                        </Label>
                                        <Input
                                            id="combined_payment_date"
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

                                    {isAdjustment ? (
                                        <p className="rounded-md border border-[#bae6fd] bg-[#f0f9ff] px-3 py-2 text-sm text-slate-700 sm:col-span-2 lg:col-span-3">
                                            Available Book Balance{' '}
                                            <strong>
                                                {formatAmount(
                                                    context.book_balance,
                                                )}
                                            </strong>
                                            . Adjusts the transporter advance;
                                            no Bank or Cash payment.
                                        </p>
                                    ) : null}

                                    {form.data.payment_mode === 'bank' ||
                                    form.data.payment_mode === 'cash' ? (
                                        <div className="sm:col-span-2">
                                            <SearchableCombobox
                                                id="combined_bank_cash_account_id"
                                                name="bank_cash_account_id"
                                                label={
                                                    form.data.payment_mode ===
                                                    'cash'
                                                        ? 'Cash Account'
                                                        : 'Bank Account'
                                                }
                                                required={false}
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
                                                emptyMessage="No accounts in this branch."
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
                                                id="combined_pump_vendor_party_id"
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
                                                createLabel="+ Add"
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

                                    <div className="space-y-1 sm:col-span-2">
                                        <Label htmlFor="combined_remark">
                                            Remarks / Reference
                                        </Label>
                                        <Input
                                            id="combined_remark"
                                            value={form.data.remark}
                                            maxLength={2000}
                                            onChange={(event) =>
                                                form.setData(
                                                    'remark',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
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
                                form="combined-payment-form"
                                size="sm"
                                disabled={
                                    form.processing || previewRequest.processing
                                }
                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                Submit Combined Payment
                            </Button>
                        ) : null}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {context && preview ? (
                <PaymentConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    review={paymentReview(context, preview)}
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
