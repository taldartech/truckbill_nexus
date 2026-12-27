import type { Errors } from '@inertiajs/core';
import { FileText, IndianRupee, ReceiptText, Truck } from 'lucide-react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import type { ConfirmationColumn } from '@/components/form-confirmation/confirmation-data-table';
import {
    ConfirmationDialog,
    ConfirmationReasonField,
} from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import type { ConfirmationInfoItem } from '@/components/form-confirmation/confirmation-layout';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { errorMessages } from '@/components/form-confirmation/use-confirmation-visit';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatKgAsMt,
    formatWeightKg,
} from '@/lib/display-format';
import { parseNumeric } from '@/lib/operational-weight';
import { cn } from '@/lib/utils';
import {
    FtlFinalAmount,
    FtlFinancialSummaryList,
    ftlSupplyLabel,
} from './ftl-invoice-summary';
import type {
    FtlBilty,
    FtlBiltyGroup,
    FtlCharge,
    FtlCustomer,
    FtlDeduction,
    FtlInvoiceDetails,
    FtlPreviousState,
    FtlTotals,
    FtlWeightDisplay,
} from './types';

/**
 * Rows per page keep the review inside the viewport at 1280×800 and 1366×768 (Rules §49). The
 * edit review shares its column with the change comparison, so it pages sooner.
 */
const BILTY_PAGE_SIZE = 5;
const EDIT_BILTY_PAGE_SIZE = 3;

type SelectedBilty = FtlBilty & { group_label: string };

function selectedBilties(
    groups: FtlBiltyGroup[],
    selected: ReadonlySet<string>,
): SelectedBilty[] {
    return groups.flatMap((group) =>
        group.bilties
            .filter((bilty) => selected.has(bilty.id))
            .map((bilty) => ({ ...bilty, group_label: group.label })),
    );
}

function groupChips(rows: SelectedBilty[]) {
    const chips = new Map<string, { count: number; net: number }>();
    for (const row of rows) {
        const chip = chips.get(row.group_label) ?? { count: 0, net: 0 };
        chip.count += 1;
        chip.net += parseNumeric(row.net_amount) ?? 0;
        chips.set(row.group_label, chip);
    }

    return [...chips.entries()];
}

/** `compact` drops Truck and Route so the edit review fits beside the change comparison. */
function biltyColumns(
    canViewFreight: boolean,
    compact: boolean,
    weightDisplay: FtlWeightDisplay,
): ConfirmationColumn<SelectedBilty>[] {
    const columns: ConfirmationColumn<SelectedBilty>[] = [
        {
            key: 'memo',
            header: 'Memo / POD',
            render: (row) => (
                <span
                    className={cn(
                        'font-medium whitespace-nowrap',
                        row.memo_number === null && 'text-amber-700',
                    )}
                >
                    {row.group_label}
                </span>
            ),
        },
        {
            key: 'lr',
            header: 'Bilty No',
            render: (row) => (
                <span className="font-medium whitespace-nowrap">
                    {row.lr_number}
                    <span className="ml-1 text-xs text-muted-foreground">
                        {row.workflow_label}
                    </span>
                </span>
            ),
        },
        {
            key: 'date',
            header: 'Bilty Date',
            render: (row) => (
                <span className="whitespace-nowrap">
                    {formatDisplayDate(row.lr_date)}
                </span>
            ),
        },
        ...(compact
            ? []
            : [
                  {
                      key: 'truck',
                      header: 'Truck No',
                      render: (row: SelectedBilty) => row.vehicle_number ?? '—',
                  },
                  {
                      key: 'route',
                      header: 'From → To',
                      render: (row: SelectedBilty) => (
                          <span className="whitespace-nowrap">
                              {row.from ?? '—'} → {row.to ?? '—'}
                          </span>
                      ),
                  },
              ]),
        {
            key: 'weight',
            header:
                weightDisplay === 'kg'
                    ? 'Charged Weight (KG)'
                    : 'Charged Weight',
            align: 'right',
            render: (row) =>
                weightDisplay === 'kg'
                    ? formatWeightKg(row.charged_weight_kg)
                    : formatKgAsMt(row.charged_weight_kg),
        },
    ];

    if (canViewFreight) {
        columns.push({
            key: 'net',
            header: 'Net Billable',
            align: 'right',
            render: (row) => (
                <FinancialValue value={row.net_amount} role="customerFreight" />
            ),
        });
    }

    return columns;
}

function invoiceInfoItems(
    customer: FtlCustomer,
    details: FtlInvoiceDetails,
    totals: FtlTotals,
    particularsLabel: string,
    compact: boolean,
): ConfirmationInfoItem[] {
    const items: ConfirmationInfoItem[] = [
        { label: 'Invoice Number', value: details.invoice_number },
        {
            label: 'Invoice Date',
            value: formatDisplayDate(details.invoice_date),
        },
        {
            label: 'Due Date',
            value: details.due_date
                ? formatDisplayDate(details.due_date)
                : 'As per credit days',
        },
        { label: 'Supply', value: ftlSupplyLabel(totals) },
        { label: 'Particulars', value: particularsLabel },
        { label: 'Customer', value: customer.name },
        { label: 'Customer GSTIN', value: customer.gstin ?? '' },
    ];

    // Edit review keeps TDS on the financial summary only so the dialog fits §49.
    if (!compact) {
        items.push(
            {
                label: 'Invoice TDS %',
                value:
                    totals.invoice_tds_rate_percent !== null
                        ? `${totals.invoice_tds_rate_percent}%`
                        : '—',
            },
            {
                label: 'TDS Basis (Freight)',
                value: formatAmount(totals.tds_basis_freight),
            },
            {
                label: 'Billing Address',
                value:
                    [customer.address, customer.city, customer.state]
                        .filter(Boolean)
                        .join(', ') || '',
                span: 'full',
            },
        );
    }

    items.push({
        label: 'Remarks',
        value: details.remark.trim() !== '' ? details.remark : null,
        span: 'full',
    });

    return items;
}

function changeRow(
    label: string,
    previous: string,
    next: string,
    group?: string,
): ChangeReview[] {
    return previous === next
        ? []
        : [{ label, previous, next, changeType: 'modified', group }];
}

/** Field | Previous | Revised rows for an invoice revision; only changed values are listed. */
function revisionChanges(
    previous: FtlPreviousState,
    details: FtlInvoiceDetails,
    rows: SelectedBilty[],
    totals: FtlTotals,
    canViewFreight: boolean,
): ChangeReview[] {
    const previousIds = new Set(previous.bilties.map((bilty) => bilty.id));
    const nextIds = new Set(rows.map((row) => row.id));
    const added = rows.filter((row) => !previousIds.has(row.id));
    const removed = previous.bilties.filter((bilty) => !nextIds.has(bilty.id));
    const text = (value: string | null) => value?.trim() || '—';

    const changes: ChangeReview[] = [
        ...changeRow(
            'Invoice Date',
            formatDisplayDate(previous.invoice_date),
            formatDisplayDate(details.invoice_date),
            'Invoice',
        ),
        ...changeRow(
            'Due Date',
            formatDisplayDate(previous.due_date),
            formatDisplayDate(details.due_date || null),
            'Invoice',
        ),
        ...changeRow(
            'Remarks',
            text(previous.remark),
            text(details.remark),
            'Invoice',
        ),
        ...changeRow(
            'Bilties',
            String(previous.totals.bilty_count),
            String(rows.length),
            'Bilties',
        ),
    ];

    if (added.length > 0) {
        changes.push({
            label: `Added (${added.length})`,
            previous: '—',
            next: added.map((row) => row.lr_number).join(', '),
            changeType: 'added',
            group: 'Bilties',
        });
    }
    if (removed.length > 0) {
        changes.push({
            label: `Removed (${removed.length})`,
            previous: removed.map((bilty) => bilty.lr_number).join(', '),
            next: '—',
            changeType: 'removed',
            group: 'Bilties',
        });
    }

    if (canViewFreight) {
        const money: [string, string | null, string | null][] = [
            ['Freight', previous.totals.freight_total, totals.freight_total],
            [
                'Additional Charges',
                previous.totals.charges_total,
                totals.charges_total,
            ],
            [
                'Invoice Charges',
                previous.totals.invoice_charges_total ?? '0.00',
                totals.invoice_charges_total,
            ],
            [
                'Invoice Deductions',
                previous.totals.invoice_deductions_total ?? '0.00',
                totals.invoice_deductions_total ?? '0.00',
            ],
            [
                'Bilty Deductions',
                previous.totals.deduction_total,
                totals.deduction_total,
            ],
            [
                'Taxable Amount',
                previous.totals.taxable_total,
                totals.taxable_total,
            ],
            ['GST', previous.totals.gst_amount, totals.gst_amount],
            [
                'Final Invoice Amount',
                previous.totals.invoice_total,
                totals.invoice_total,
            ],
        ];
        for (const [label, before, after] of money) {
            changes.push(
                ...changeRow(
                    label,
                    formatAmount(before),
                    formatAmount(after),
                    'Financial Difference',
                ),
            );
        }
    }

    return changes;
}

function SelectedBiltiesSection({
    rows,
    canViewFreight,
    compact,
    weightDisplay,
}: {
    rows: SelectedBilty[];
    canViewFreight: boolean;
    compact: boolean;
    weightDisplay: FtlWeightDisplay;
}) {
    const chips = compact ? undefined : (
        <ul
            className="flex flex-wrap justify-end gap-1.5 text-xs"
            aria-label="Bilties by Memo / POD"
        >
            {groupChips(rows).map(([label, chip]) => (
                <li
                    key={label}
                    className={cn(
                        'rounded-full border px-2 py-0.5',
                        label === 'NO POD'
                            ? 'border-amber-300 bg-amber-50 text-amber-900'
                            : 'border-border bg-background',
                    )}
                >
                    <span className="font-semibold">
                        {label === 'NO POD' ? 'NO POD' : `Memo ${label}`}
                    </span>{' '}
                    · {chip.count} {chip.count === 1 ? 'Bilty' : 'Bilties'}
                    {canViewFreight ? ` · ${formatAmount(chip.net)}` : ''}
                </li>
            ))}
        </ul>
    );

    return (
        <ConfirmationSection
            title="Selected Bilties"
            icon={Truck}
            tone="route"
            aside={chips}
            className="space-y-1 p-2"
        >
            <ConfirmationDataTable
                columns={biltyColumns(canViewFreight, compact, weightDisplay)}
                rows={rows}
                rowKey={(row) => row.id}
                pageSize={compact ? EDIT_BILTY_PAGE_SIZE : BILTY_PAGE_SIZE}
                caption="Selected Bilties"
                testId="ftl-confirmation-bilties"
            />
        </ConfirmationSection>
    );
}

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mode: 'create' | 'edit';
    customer: FtlCustomer;
    details: FtlInvoiceDetails;
    groups: FtlBiltyGroup[];
    selected: ReadonlySet<string>;
    totals: FtlTotals;
    previous: FtlPreviousState | null;
    charges?: FtlCharge[];
    chargeTypeOptions?: Array<{ value: string; label: string }>;
    deductions?: FtlDeduction[];
    particularsLabel: string;
    canViewFreight: boolean;
    weightDisplay?: FtlWeightDisplay;
    processing: boolean;
    errors: Errors;
    onConfirm: (editRemark?: string) => void;
};

/**
 * Invoice confirmation (Rules §49, invoice tone): invoice information, the selected Bilties in
 * Memo / POD order with NO POD last, and the server-calculated financial summary. Edits place the
 * Previous | Revised comparison and the Bilties beside the invoice information, summary and
 * mandatory Edit Remark so a standard revision fits without scrolling.
 */
export function FtlInvoiceConfirmationDialog({
    open,
    onOpenChange,
    mode,
    customer,
    details,
    groups,
    selected,
    totals,
    previous,
    charges = [],
    chargeTypeOptions = [],
    deductions = [],
    particularsLabel,
    canViewFreight,
    weightDisplay = 'mt',
    processing,
    errors,
    onConfirm,
}: Props) {
    const rows = selectedBilties(groups, selected);
    const isEdit = mode === 'edit';
    const messages = errorMessages(errors);
    const changes =
        isEdit && previous
            ? revisionChanges(previous, details, rows, totals, canViewFreight)
            : [];

    const invoiceInformation = (
        <ConfirmationSection
            title="Invoice Information"
            icon={FileText}
            tone="business"
            className="space-y-1 p-2"
        >
            <ConfirmationInfoGrid
                columns={isEdit ? 2 : 3}
                compact
                items={invoiceInfoItems(
                    customer,
                    details,
                    totals,
                    particularsLabel,
                    isEdit,
                )}
            />
        </ConfirmationSection>
    );
    const financialSummary = (
        <ConfirmationSection
            title="Financial Summary"
            icon={IndianRupee}
            tone="financial"
            className="space-y-1 p-2"
            aside={
                isEdit && canViewFreight ? (
                    <FtlFinalAmount totals={totals} inline />
                ) : undefined
            }
        >
            <FtlFinancialSummaryList
                totals={totals}
                canViewFreight={canViewFreight}
                showFinalAmount={!isEdit}
                weightDisplay={weightDisplay}
                compact
            />
        </ConfirmationSection>
    );

    const chargeLabels = Object.fromEntries(
        chargeTypeOptions.map((option) => [option.value, option.label]),
    );
    const invoiceCharges =
        charges.length > 0 ? (
            <ConfirmationSection
                title="Invoice Charges"
                icon={ReceiptText}
                tone="financial"
            >
                <ConfirmationDataTable
                    columns={[
                        {
                            key: 'type',
                            header: 'Charge',
                            render: (row: FtlCharge) =>
                                chargeLabels[row.charge_type] ??
                                row.charge_type,
                        },
                        {
                            key: 'description',
                            header: 'Description',
                            render: (row: FtlCharge) => row.description,
                        },
                        {
                            key: 'tax_treatment',
                            header: 'Tax Treatment',
                            render: () => 'Before GST',
                        },
                        ...(canViewFreight
                            ? [
                                  {
                                      key: 'amount',
                                      header: 'Amount',
                                      align: 'right' as const,
                                      render: (row: FtlCharge) =>
                                          formatAmount(row.amount),
                                  },
                              ]
                            : []),
                    ]}
                    rows={charges}
                    rowKey={(row, index) => `${row.charge_type}-${index}`}
                    caption="Invoice Charges"
                    testId="ftl-confirmation-charges"
                />
            </ConfirmationSection>
        ) : null;
    const invoiceDeductions =
        deductions.length > 0 ? (
            <ConfirmationSection
                title="Deductions / Discounts"
                icon={ReceiptText}
                tone="financial"
            >
                <ConfirmationDataTable
                    columns={[
                        {
                            key: 'description',
                            header: 'Description',
                            render: (row: FtlDeduction) => row.description,
                        },
                        {
                            key: 'tax_treatment',
                            header: 'Tax Treatment',
                            render: () => 'Before GST',
                        },
                        ...(canViewFreight
                            ? [
                                  {
                                      key: 'amount',
                                      header: 'Amount',
                                      align: 'right' as const,
                                      render: (row: FtlDeduction) =>
                                          formatAmount(row.amount),
                                  },
                              ]
                            : []),
                    ]}
                    rows={deductions}
                    rowKey={(row, index) => `${row.description}-${index}`}
                    caption="Invoice Deductions"
                    testId="ftl-confirmation-deductions"
                />
            </ConfirmationSection>
        ) : null;
    const bilties = (
        <SelectedBiltiesSection
            rows={rows}
            canViewFreight={canViewFreight}
            compact={isEdit}
            weightDisplay={weightDisplay}
        />
    );

    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="invoice"
            size={isEdit ? 'fullscreen' : 'xl'}
            title={isEdit ? 'Confirm Invoice Changes' : 'Confirm Invoice'}
            description={`${customer.name} · ${rows.length} ${rows.length === 1 ? 'Bilty' : 'Bilties'}`}
            confirmLabel={
                isEdit ? 'Confirm & Update Invoice' : 'Confirm & Create Invoice'
            }
            dismissLabel="Back to Edit"
            processing={processing}
            onConfirm={onConfirm}
            reason={
                isEdit
                    ? {
                          label: 'Edit Remark',
                          placeholder: 'Why is this invoice being revised?',
                          error: errors.edit_remark ?? null,
                      }
                    : undefined
            }
            inlineReason={isEdit}
            error={
                messages.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The invoice"
                        outcome={isEdit ? 'updated' : 'created'}
                        errors={messages}
                    />
                ) : undefined
            }
        >
            {isEdit ? (
                <div
                    className="grid gap-1.5 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]"
                    data-testid="ftl-invoice-confirmation"
                >
                    <div className="min-w-0 space-y-1.5">
                        <ConfirmationSection
                            title="Changes"
                            tone="warning"
                            className="space-y-1 p-2"
                        >
                            {changes.length > 0 ? (
                                <ChangeComparisonTable
                                    changes={changes}
                                    compact
                                />
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    No changes to the invoice values.
                                </p>
                            )}
                        </ConfirmationSection>
                        {bilties}
                        {invoiceCharges}
                        {invoiceDeductions}
                    </div>
                    <div className="min-w-0 space-y-1.5">
                        {invoiceInformation}
                        {financialSummary}
                        <ConfirmationReasonField />
                    </div>
                </div>
            ) : (
                <div
                    className="space-y-1.5"
                    data-testid="ftl-invoice-confirmation"
                >
                    <div className="grid gap-1.5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                        {invoiceInformation}
                        {financialSummary}
                    </div>
                    {bilties}
                    {invoiceCharges}
                    {invoiceDeductions}
                </div>
            )}
        </ConfirmationDialog>
    );
}
