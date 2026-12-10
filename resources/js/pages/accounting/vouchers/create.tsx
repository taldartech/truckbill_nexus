import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, router } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import {
    AccountingPostingConfirmationDialog,
    formTextReader,
    type AccountingPostingReview,
} from '@/components/accounting/accounting-confirmation-dialogs';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import {
    AccountingShortcutHelpButton,
    AccountingShortcutHelpDialog,
} from '@/components/accounting/accounting-shortcut-help-dialog';
import type { AccountingShortcutListing } from '@/components/accounting/accounting-shortcut-registry';
import { QuickCreateLedgerSheet } from '@/components/accounting/quick-create-ledger-sheet';
import { VoucherBillReferenceField } from '@/components/accounting/voucher-bill-reference-field';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { useAccountingShortcuts } from '@/hooks/use-accounting-shortcuts';
import { useBrokerPendingInvoices } from '@/hooks/use-broker-pending-invoices';
import { formatAmount } from '@/lib/display-format';

type Ledger = {
    id: string;
    name: string;
    bill_reference: 'receivable' | 'payable' | null;
};
type AccountGroup = { id: string; name: string; nature: string };

type Line = {
    gl_ledger_id: string;
    debit_amount: string;
    credit_amount: string;
    narration: string;
    broker_invoice_id: string;
};

const BILL_WISE_VOUCHER_TYPES = new Set([
    'payment',
    'receipt',
    'credit_note',
    'debit_note',
]);

function blankLine(): Line {
    return {
        gl_ledger_id: '',
        debit_amount: '',
        credit_amount: '',
        narration: '',
        broker_invoice_id: '',
    };
}

function creditsCustomerAdvance(
    voucherType: string,
    line: Line,
    ledger: Ledger | undefined,
): boolean {
    return (
        voucherType === 'receipt' &&
        ledger?.bill_reference === 'receivable' &&
        line.broker_invoice_id === '' &&
        Number(line.credit_amount || 0) > 0
    );
}

function lineIsBlank(line: Line): boolean {
    return (
        line.gl_ledger_id === '' &&
        line.debit_amount === '' &&
        line.credit_amount === '' &&
        line.narration.trim() === '' &&
        line.broker_invoice_id === ''
    );
}

const FORM_ID = 'accounting-voucher-form';

type Props = {
    voucherTypeOptions: Array<{ value: string; label: string }>;
    defaultVoucherType: string;
    ledgers: Ledger[];
    accountGroups: AccountGroup[];
    shortcuts: AccountingShortcutListing[];
    urls: { store: string; index: string; ledger_quick_create: string };
};

export default function AccountingVoucherCreate({
    voucherTypeOptions,
    defaultVoucherType,
    ledgers: initialLedgers,
    accountGroups,
    shortcuts,
    urls,
}: Props) {
    const [ledgers, setLedgers] = useState<Ledger[]>(initialLedgers);
    const [quickCreateOpen, setQuickCreateOpen] = useState(false);
    const [quickCreateLineIndex, setQuickCreateLineIndex] = useState(0);
    const [helpOpen, setHelpOpen] = useState(false);
    const [voucherType, setVoucherType] = useState(defaultVoucherType);
    const [lines, setLines] = useState<Line[]>([blankLine(), blankLine()]);
    const billWise = BILL_WISE_VOUCHER_TYPES.has(voucherType);
    const ledgerById = useMemo(
        () => new Map(ledgers.map((ledger) => [ledger.id, ledger])),
        [ledgers],
    );
    const pendingInvoices = useBrokerPendingInvoices(
        billWise
            ? lines
                  .filter(
                      (line) =>
                          ledgerById.get(line.gl_ledger_id)?.bill_reference,
                  )
                  .map((line) => line.gl_ledger_id)
            : [],
    );

    const totalDebit = lines.reduce(
        (sum, line) => sum + Number(line.debit_amount || 0),
        0,
    );
    const totalCredit = lines.reduce(
        (sum, line) => sum + Number(line.credit_amount || 0),
        0,
    );
    const debitLedgerIds = new Set(
        lines
            .filter(
                (line) =>
                    Number(line.debit_amount || 0) > 0 && line.gl_ledger_id,
            )
            .map((line) => line.gl_ledger_id),
    );
    const hasCircularLedger = lines.some(
        (line) =>
            Number(line.credit_amount || 0) > 0 &&
            line.gl_ledger_id &&
            debitLedgerIds.has(line.gl_ledger_id),
    );
    const balanced =
        Math.abs(totalDebit - totalCredit) < 0.005 &&
        totalDebit > 0 &&
        !hasCircularLedger;

    const handleAmountFocus = (index: number, side: 'debit' | 'credit') => {
        setLines((current) => {
            const target = current[index];
            if (!target || target.debit_amount || target.credit_amount) {
                return current;
            }
            const otherDebit = current.reduce(
                (sum, row, rowIndex) =>
                    rowIndex === index
                        ? sum
                        : sum + Number(row.debit_amount || 0),
                0,
            );
            const otherCredit = current.reduce(
                (sum, row, rowIndex) =>
                    rowIndex === index
                        ? sum
                        : sum + Number(row.credit_amount || 0),
                0,
            );
            const diff =
                side === 'credit'
                    ? otherDebit - otherCredit
                    : otherCredit - otherDebit;
            if (diff <= 0) {
                return current;
            }
            return current.map((row, rowIndex) =>
                rowIndex === index
                    ? {
                          ...row,
                          [side === 'debit' ? 'debit_amount' : 'credit_amount']:
                              diff.toFixed(2),
                      }
                    : row,
            );
        });
    };

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<AccountingPostingReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const openReview = () => {
        const formElement = document.getElementById(
            FORM_ID,
        ) as HTMLFormElement | null;
        if (!formElement || !formElement.reportValidity()) {
            return;
        }
        const field = formTextReader(formElement);
        const ledgerName = (id: string) =>
            ledgers.find((ledger) => ledger.id === id)?.name ?? '—';
        setConfirmErrors([]);
        setReview({
            title: 'Confirm Accounting Voucher',
            voucherType,
            voucherTypeLabel:
                voucherTypeOptions.find(
                    (option) => option.value === voucherType,
                )?.label ?? 'Voucher',
            dateLabel: 'Accounting Date',
            date: field('voucher_date'),
            narration: field('narration'),
            details:
                voucherType === 'payment' && field('challan_serial_no')
                    ? [
                          {
                              label: 'Tax Challan',
                              value: [
                                  field('challan_bsr_code'),
                                  field('challan_serial_no'),
                                  field('challan_head'),
                              ]
                                  .filter(Boolean)
                                  .join(' · '),
                          },
                      ]
                    : [],
            entries: lines.map((line) => ({
                ledger: creditsCustomerAdvance(
                    voucherType,
                    line,
                    ledgerById.get(line.gl_ledger_id),
                )
                    ? 'Customer Advances'
                    : ledgerName(line.gl_ledger_id),
                narration:
                    [line.narration.trim(), billReferenceLabel(line)]
                        .filter(Boolean)
                        .join(' · ') || null,
                debit: Number(line.debit_amount || 0),
                credit: Number(line.credit_amount || 0),
            })),
            hasCircularLedger,
            consequences: [
                'The voucher is posted immediately and numbered in the Day Book.',
                'Corrections after posting require a controlled reversal.',
            ],
        });
        setConfirmOpen(true);
    };

    const billReferenceLabel = (line: Line): string | null => {
        if (!billWise || !ledgerById.get(line.gl_ledger_id)?.bill_reference) {
            return null;
        }

        if (!line.broker_invoice_id) {
            return 'On Account';
        }

        const invoice = pendingInvoices[line.gl_ledger_id]?.invoices.find(
            (row) => row.id === line.broker_invoice_id,
        );

        return invoice
            ? `Against ${invoice.invoice_number}`
            : 'Against reference';
    };

    const openQuickCreate = (lineIndex: number) => {
        setQuickCreateLineIndex(lineIndex);
        setQuickCreateOpen(true);
    };

    const addLine = () => {
        setLines((current) => [...current, blankLine()]);
    };

    const removeLastBlankLine = () => {
        setLines((current) => {
            if (current.length <= 2) {
                return current;
            }

            const last = current[current.length - 1];
            if (!last || !lineIsBlank(last)) {
                return current;
            }

            return current.slice(0, -1);
        });
    };

    const focusedLineIndex = () => {
        const active = document.activeElement;
        if (!(active instanceof HTMLElement)) {
            return 0;
        }

        const select = active
            .closest('tr')
            ?.querySelector<HTMLSelectElement>(
                'select[id^="voucher-line-ledger-"]',
            );
        const match = select?.id.match(/(\d+)$/);

        return match ? Number(match[1]) : quickCreateLineIndex;
    };

    const canRemoveLastLine =
        lines.length > 2 && lineIsBlank(lines[lines.length - 1]);

    useAccountingShortcuts({
        surface: 'voucher-create',
        onVoucherType: setVoucherType,
        onReview: openReview,
        onBack: () => router.visit(urls.index),
        onAddLine: addLine,
        onRemoveLine: removeLastBlankLine,
        onQuickAddLedger: () => openQuickCreate(focusedLineIndex()),
        onHelp: () => setHelpOpen(true),
    });

    return (
        <>
            <Head title="New Accounting Voucher" />
            <AppIndexPage>
                <AppIndexListCard
                    title="New Voucher"
                    toolbar={
                        <>
                            <AccountingShortcutHelpButton
                                onClick={() => setHelpOpen(true)}
                            />
                            <AccountingBackAction
                                href={urls.index}
                                label="Back to Day Book"
                            />
                        </>
                    }
                >
                    <Form
                        ref={formRef}
                        id={FORM_ID}
                        action={urls.store}
                        method="post"
                        className="space-y-4 p-4"
                        options={{ preserveScroll: true }}
                        onBefore={() => {
                            if (submitAllowed.current) {
                                return true;
                            }
                            openReview();

                            return false;
                        }}
                        onStart={() => setSubmitting(true)}
                        onFinish={() => {
                            submitAllowed.current = false;
                            setSubmitting(false);
                        }}
                        onSuccess={() => setConfirmOpen(false)}
                        onError={(errors) =>
                            setConfirmErrors([
                                ...new Set(Object.values(errors)),
                            ])
                        }
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid gap-3 md:grid-cols-3">
                                    <div className="space-y-1">
                                        <Label htmlFor="voucher_type" required>
                                            Voucher Type
                                        </Label>
                                        <select
                                            id="voucher_type"
                                            name="voucher_type"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            value={voucherType}
                                            onChange={(event) =>
                                                setVoucherType(
                                                    event.target.value,
                                                )
                                            }
                                        >
                                            {voucherTypeOptions.map(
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
                                        <InputError
                                            message={errors.voucher_type}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="voucher_date" required>
                                            Date
                                        </Label>
                                        <Input
                                            id="voucher_date"
                                            name="voucher_date"
                                            type="date"
                                            required
                                        />
                                        <InputError
                                            message={errors.voucher_date}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="narration">
                                            Narration
                                        </Label>
                                        <Input
                                            id="narration"
                                            name="narration"
                                        />
                                        <InputError
                                            message={errors.narration}
                                        />
                                    </div>
                                </div>

                                {voucherType === 'payment' ? (
                                    <div className="grid gap-3 rounded-md border bg-muted/20 p-3 md:grid-cols-4">
                                        <div className="space-y-1">
                                            <Label htmlFor="challan_bsr_code">
                                                ITNS 281 BSR Code
                                            </Label>
                                            <Input
                                                id="challan_bsr_code"
                                                name="challan_bsr_code"
                                                placeholder="0210045"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="challan_serial_no">
                                                Challan Serial No
                                            </Label>
                                            <Input
                                                id="challan_serial_no"
                                                name="challan_serial_no"
                                                placeholder="00482"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="challan_tender_date">
                                                Tender Date
                                            </Label>
                                            <Input
                                                id="challan_tender_date"
                                                name="challan_tender_date"
                                                type="date"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="challan_head">
                                                Tax Head
                                            </Label>
                                            <Input
                                                id="challan_head"
                                                name="challan_head"
                                                placeholder="0021"
                                            />
                                        </div>
                                    </div>
                                ) : null}

                                <div className="space-y-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <Label required>Lines</Label>
                                        <div className="flex items-center gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={!canRemoveLastLine}
                                                onClick={removeLastBlankLine}
                                            >
                                                Remove line
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={addLine}
                                            >
                                                Add Line
                                            </Button>
                                        </div>
                                    </div>
                                    <InputError message={errors.lines} />
                                    <div className="overflow-x-auto rounded-md border">
                                        <table
                                            className={`w-full text-left text-sm ${billWise ? 'min-w-[920px]' : 'min-w-[720px]'}`}
                                        >
                                            <thead className="border-b bg-muted/40 text-muted-foreground">
                                                <tr>
                                                    <th className="px-3 py-2 font-medium">
                                                        Ledger
                                                    </th>
                                                    {billWise ? (
                                                        <th className="px-3 py-2 font-medium">
                                                            Bill Ref
                                                        </th>
                                                    ) : null}
                                                    <th className="px-3 py-2 font-medium">
                                                        Debit
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Credit
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Narration
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {lines.map((line, index) => (
                                                    <tr
                                                        key={index}
                                                        className="border-b last:border-0"
                                                    >
                                                        <td className="px-3 py-2">
                                                            <div className="space-y-1">
                                                                <div className="flex items-center justify-between gap-2">
                                                                    <Label
                                                                        htmlFor={`voucher-line-ledger-${index}`}
                                                                        className="text-xs text-muted-foreground"
                                                                        required
                                                                    >
                                                                        Ledger
                                                                    </Label>
                                                                    <button
                                                                        type="button"
                                                                        className="text-xs font-medium text-primary hover:underline"
                                                                        onClick={() =>
                                                                            openQuickCreate(
                                                                                index,
                                                                            )
                                                                        }
                                                                    >
                                                                        + Add
                                                                    </button>
                                                                </div>
                                                                <select
                                                                    id={`voucher-line-ledger-${index}`}
                                                                    name={`lines[${index}][gl_ledger_id]`}
                                                                    required
                                                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                                    value={
                                                                        line.gl_ledger_id
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) => {
                                                                        const value =
                                                                            event
                                                                                .target
                                                                                .value;
                                                                        setLines(
                                                                            (
                                                                                current,
                                                                            ) =>
                                                                                current.map(
                                                                                    (
                                                                                        row,
                                                                                        rowIndex,
                                                                                    ) =>
                                                                                        rowIndex ===
                                                                                        index
                                                                                            ? {
                                                                                                  ...row,
                                                                                                  gl_ledger_id:
                                                                                                      value,
                                                                                                  broker_invoice_id:
                                                                                                      '',
                                                                                              }
                                                                                            : row,
                                                                                ),
                                                                        );
                                                                    }}
                                                                >
                                                                    <option value="">
                                                                        Select
                                                                    </option>
                                                                    {ledgers.map(
                                                                        (
                                                                            ledger,
                                                                        ) => (
                                                                            <option
                                                                                key={
                                                                                    ledger.id
                                                                                }
                                                                                value={
                                                                                    ledger.id
                                                                                }
                                                                            >
                                                                                {
                                                                                    ledger.name
                                                                                }
                                                                            </option>
                                                                        ),
                                                                    )}
                                                                </select>
                                                                <InputError
                                                                    message={
                                                                        errors[
                                                                            `lines.${index}.gl_ledger_id`
                                                                        ]
                                                                    }
                                                                />
                                                            </div>
                                                        </td>
                                                        {billWise ? (
                                                            <td className="px-3 py-2">
                                                                {ledgerById.get(
                                                                    line.gl_ledger_id,
                                                                )
                                                                    ?.bill_reference ? (
                                                                    <VoucherBillReferenceField
                                                                        index={
                                                                            index
                                                                        }
                                                                        value={
                                                                            line.broker_invoice_id
                                                                        }
                                                                        note={
                                                                            creditsCustomerAdvance(
                                                                                voucherType,
                                                                                line,
                                                                                ledgerById.get(
                                                                                    line.gl_ledger_id,
                                                                                ),
                                                                            )
                                                                                ? 'On account credits Customer Advances.'
                                                                                : undefined
                                                                        }
                                                                        lookup={
                                                                            pendingInvoices[
                                                                                line
                                                                                    .gl_ledger_id
                                                                            ]
                                                                        }
                                                                        onChange={(
                                                                            value,
                                                                        ) =>
                                                                            setLines(
                                                                                (
                                                                                    current,
                                                                                ) =>
                                                                                    current.map(
                                                                                        (
                                                                                            row,
                                                                                            rowIndex,
                                                                                        ) =>
                                                                                            rowIndex ===
                                                                                            index
                                                                                                ? {
                                                                                                      ...row,
                                                                                                      broker_invoice_id:
                                                                                                          value,
                                                                                                  }
                                                                                                : row,
                                                                                    ),
                                                                            )
                                                                        }
                                                                    />
                                                                ) : (
                                                                    <span className="text-muted-foreground">
                                                                        —
                                                                    </span>
                                                                )}
                                                            </td>
                                                        ) : null}
                                                        <td className="px-3 py-2">
                                                            <NumericInput
                                                                decimals={2}
                                                                min={0}
                                                                name={`lines[${index}][debit_amount]`}
                                                                value={
                                                                    line.debit_amount
                                                                }
                                                                onFocus={() =>
                                                                    handleAmountFocus(
                                                                        index,
                                                                        'debit',
                                                                    )
                                                                }
                                                                onChange={(
                                                                    amount,
                                                                ) => {
                                                                    setLines(
                                                                        (
                                                                            current,
                                                                        ) =>
                                                                            current.map(
                                                                                (
                                                                                    row,
                                                                                    rowIndex,
                                                                                ) =>
                                                                                    rowIndex ===
                                                                                    index
                                                                                        ? {
                                                                                              ...row,
                                                                                              debit_amount:
                                                                                                  amount,
                                                                                              credit_amount:
                                                                                                  amount
                                                                                                      ? ''
                                                                                                      : row.credit_amount,
                                                                                          }
                                                                                        : row,
                                                                            ),
                                                                    );
                                                                }}
                                                            />
                                                            <InputError
                                                                message={
                                                                    errors[
                                                                        `lines.${index}.debit_amount`
                                                                    ]
                                                                }
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <NumericInput
                                                                decimals={2}
                                                                min={0}
                                                                name={`lines[${index}][credit_amount]`}
                                                                value={
                                                                    line.credit_amount
                                                                }
                                                                onFocus={() =>
                                                                    handleAmountFocus(
                                                                        index,
                                                                        'credit',
                                                                    )
                                                                }
                                                                onChange={(
                                                                    amount,
                                                                ) => {
                                                                    setLines(
                                                                        (
                                                                            current,
                                                                        ) =>
                                                                            current.map(
                                                                                (
                                                                                    row,
                                                                                    rowIndex,
                                                                                ) =>
                                                                                    rowIndex ===
                                                                                    index
                                                                                        ? {
                                                                                              ...row,
                                                                                              credit_amount:
                                                                                                  amount,
                                                                                              debit_amount:
                                                                                                  amount
                                                                                                      ? ''
                                                                                                      : row.debit_amount,
                                                                                          }
                                                                                        : row,
                                                                            ),
                                                                    );
                                                                }}
                                                            />
                                                            <InputError
                                                                message={
                                                                    errors[
                                                                        `lines.${index}.credit_amount`
                                                                    ]
                                                                }
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <Input
                                                                name={`lines[${index}][narration]`}
                                                                value={
                                                                    line.narration
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) => {
                                                                    const value =
                                                                        event
                                                                            .target
                                                                            .value;
                                                                    setLines(
                                                                        (
                                                                            current,
                                                                        ) =>
                                                                            current.map(
                                                                                (
                                                                                    row,
                                                                                    rowIndex,
                                                                                ) =>
                                                                                    rowIndex ===
                                                                                    index
                                                                                        ? {
                                                                                              ...row,
                                                                                              narration:
                                                                                                  value,
                                                                                          }
                                                                                        : row,
                                                                            ),
                                                                    );
                                                                }}
                                                            />
                                                            <InputError
                                                                message={
                                                                    errors[
                                                                        `lines.${index}.narration`
                                                                    ]
                                                                }
                                                            />
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                    <div className="text-sm">
                                        Debit {formatAmount(totalDebit)} ·
                                        Credit {formatAmount(totalCredit)}
                                        {hasCircularLedger ? (
                                            <span className="ml-2 text-destructive">
                                                Circular Entry Warning: Debit
                                                and Credit ledgers cannot be
                                                identical.
                                            </span>
                                        ) : !balanced ? (
                                            <span className="ml-2 text-destructive">
                                                Not balanced
                                            </span>
                                        ) : (
                                            <span className="ml-2 text-emerald-700">
                                                Balanced
                                            </span>
                                        )}
                                    </div>
                                </div>

                                <Button
                                    type="button"
                                    disabled={
                                        processing ||
                                        totalDebit + totalCredit === 0
                                    }
                                    onClick={openReview}
                                >
                                    Review Voucher
                                </Button>
                            </>
                        )}
                    </Form>
                </AppIndexListCard>
            </AppIndexPage>

            <AccountingPostingConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={review}
                processing={submitting}
                errors={confirmErrors}
                onConfirm={() => {
                    submitAllowed.current = true;
                    setConfirmErrors([]);
                    formRef.current?.submit();
                }}
            />

            <QuickCreateLedgerSheet
                open={quickCreateOpen}
                onOpenChange={setQuickCreateOpen}
                storeUrl={urls.ledger_quick_create}
                accountGroups={accountGroups}
                onCreated={(ledger) => {
                    setLedgers((current) =>
                        current.some((row) => row.id === ledger.id)
                            ? current
                            : [...current, ledger],
                    );
                    setLines((current) =>
                        current.map((row, rowIndex) =>
                            rowIndex === quickCreateLineIndex
                                ? {
                                      ...row,
                                      gl_ledger_id: ledger.id,
                                      broker_invoice_id: '',
                                  }
                                : row,
                        ),
                    );
                }}
            />

            <AccountingShortcutHelpDialog
                open={helpOpen}
                onOpenChange={setHelpOpen}
                shortcuts={shortcuts}
            />
        </>
    );
}
