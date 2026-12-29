import { CircleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import type { ConfirmationSummaryItem } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationSummaryCards,
    FinancialValue,
} from '@/components/form-confirmation/confirmation-financials';
import { Skeleton } from '@/components/ui/skeleton';
import {
    formatAmount,
    formatKgAsMt,
    formatPercent,
    formatWeightKg,
} from '@/lib/display-format';
import { KG_PER_MT, parseNumeric } from '@/lib/operational-weight';
import { cn } from '@/lib/utils';
import type { FtlTotals, FtlWeightDisplay } from './types';

export function ftlSupplyLabel(totals: FtlTotals): string {
    if (totals.supply_type === 'intra_state') {
        return 'Intra-state (CGST + SGST)';
    }
    if (totals.supply_type === 'inter_state') {
        return 'Inter-state (IGST)';
    }

    return 'GST not charged';
}

function rateSuffix(rate: string | null): string {
    return rate !== null && parseNumeric(rate)
        ? ` (${formatPercent(rate)})`
        : '';
}

/** GST lines as charged: CGST + SGST intra-state, IGST inter-state, or a single nil GST line. */
export function ftlGstItems(totals: FtlTotals): ConfirmationSummaryItem[] {
    const hint =
        totals.tax_liability === 'rcm'
            ? 'Reverse charge — payable by the customer'
            : undefined;

    if (totals.supply_type === 'intra_state') {
        return [
            {
                label: `CGST${rateSuffix(totals.cgst_rate)}`,
                value: totals.cgst_amount,
                role: 'gst',
                hint,
            },
            {
                label: `SGST${rateSuffix(totals.sgst_rate)}`,
                value: totals.sgst_amount,
                role: 'gst',
                hint,
            },
        ];
    }
    if (totals.supply_type === 'inter_state') {
        return [
            {
                label: `IGST${rateSuffix(totals.igst_rate)}`,
                value: totals.igst_amount,
                role: 'gst',
                hint,
            },
        ];
    }

    return [
        {
            label: 'GST',
            value: totals.gst_amount,
            role: 'gst',
            hint: 'Not charged for this GST registration',
        },
    ];
}

/** Server-calculated invoice summary figures, shared by the form and the confirmation. */
export function ftlSummaryItems(
    totals: FtlTotals,
    canViewFreight: boolean,
    weightDisplay: FtlWeightDisplay = 'mt',
): ConfirmationSummaryItem[] {
    const chargedKg = parseNumeric(totals.charged_weight_kg) ?? 0;
    const counts: ConfirmationSummaryItem[] = [
        {
            label: 'Total Bilties',
            value: totals.bilty_count,
            format: 'quantity',
        },
        weightDisplay === 'kg'
            ? {
                  label: 'Charged Weight (KG)',
                  value: chargedKg,
                  format: 'weightKg',
              }
            : {
                  label: 'Charged Weight',
                  value: chargedKg / KG_PER_MT,
                  format: 'weightMt',
              },
    ];
    if (!canViewFreight) {
        return counts;
    }

    return [
        ...counts,
        {
            label: 'Freight',
            value: totals.freight_total,
            role: 'customerFreight',
        },
        { label: 'Bilty Additional Charges', value: totals.charges_total },
        {
            label: 'Invoice Charges',
            value: totals.invoice_charges_total,
        },
        {
            label: 'Invoice Deductions / Discounts',
            value: totals.invoice_deductions_total ?? '0.00',
            role: 'deduction',
        },
        {
            label: 'Bilty Deductions',
            value: totals.deduction_total,
            role: 'deduction',
        },
        { label: 'Taxable Amount', value: totals.taxable_total },
        {
            label: 'GST %',
            value: totals.gst_rate_percent,
            format: 'percent',
            role: 'gst',
        },
        ...ftlGstItems(totals),
        { label: 'Round Off', value: totals.round_off },
        {
            label: 'Invoice TDS %',
            value: totals.invoice_tds_rate_percent,
            format: 'percent',
            role: 'tds',
        },
        {
            label: 'TDS Basis (Freight)',
            value: totals.tds_basis_freight,
            role: 'tds',
        },
    ];
}

/** Prominent server-calculated invoice total; `inline` fits a section header. */
export function FtlFinalAmount({
    totals,
    inline = false,
}: {
    totals: FtlTotals;
    inline?: boolean;
}) {
    return (
        <div
            className={cn(
                'flex items-center justify-between gap-3 rounded-md border-2 border-[#2D8CFF] bg-[#2D8CFF]/5',
                inline ? 'px-2.5 py-0.5' : 'px-3 py-2',
            )}
            data-testid="ftl-confirmation-final-amount"
        >
            <span
                className={cn(
                    'font-semibold uppercase',
                    inline ? 'text-xs' : 'text-sm',
                )}
            >
                Final Invoice Amount
            </span>
            <span
                className={cn(
                    'font-bold text-[#1F6FD1] tabular-nums',
                    inline ? 'text-base' : 'text-xl',
                )}
            >
                {formatAmount(totals.invoice_total)}
            </span>
        </div>
    );
}

/** Label / value list of the invoice figures for confirmations (GST lines as charged). */
export function FtlFinancialSummaryList({
    totals,
    canViewFreight,
    showFinalAmount = true,
    weightDisplay = 'mt',
    compact = false,
}: {
    totals: FtlTotals;
    canViewFreight: boolean;
    /** Edit reviews show the total in the section header instead. */
    showFinalAmount?: boolean;
    weightDisplay?: FtlWeightDisplay;
    compact?: boolean;
}) {
    const rows: {
        label: string;
        value: ReactNode;
        className?: string;
    }[] = [
        { label: 'Total Bilties', value: totals.bilty_count },
        {
            label:
                weightDisplay === 'kg'
                    ? 'Charged Weight (KG)'
                    : 'Charged Weight',
            value:
                weightDisplay === 'kg'
                    ? formatWeightKg(totals.charged_weight_kg)
                    : formatKgAsMt(totals.charged_weight_kg),
        },
    ];

    if (canViewFreight) {
        rows.push(
            {
                label: 'Freight',
                value: (
                    <FinancialValue
                        value={totals.freight_total}
                        role="customerFreight"
                    />
                ),
            },
            {
                label: 'Bilty Additional Charges',
                value: formatAmount(totals.charges_total),
            },
            {
                label: 'Invoice Charges',
                value: formatAmount(totals.invoice_charges_total),
            },
            {
                label: 'Invoice Deductions / Discounts',
                value: (
                    <FinancialValue
                        value={totals.invoice_deductions_total ?? '0.00'}
                        role="deduction"
                    />
                ),
            },
            {
                label: 'Bilty Deductions',
                value: (
                    <FinancialValue
                        value={totals.deduction_total}
                        role="deduction"
                    />
                ),
            },
            {
                label: 'Taxable Amount',
                value: formatAmount(totals.taxable_total),
                className: 'font-semibold',
            },
            {
                label: 'GST %',
                value: (
                    <FinancialValue
                        value={totals.gst_rate_percent}
                        role="gst"
                        format="percent"
                    />
                ),
            },
            ...ftlGstItems(totals).map((item) => ({
                label: item.label,
                value: <FinancialValue value={item.value} role="gst" />,
            })),
            { label: 'Round Off', value: formatAmount(totals.round_off) },
            {
                label: 'Invoice TDS %',
                value: (
                    <FinancialValue
                        value={totals.invoice_tds_rate_percent}
                        role="tds"
                        format="percent"
                    />
                ),
            },
            {
                label: 'TDS Basis (Freight)',
                value: (
                    <FinancialValue
                        value={totals.tds_basis_freight}
                        role="tds"
                    />
                ),
            },
        );
    }

    return (
        <div className="space-y-2">
            <dl
                className={cn(
                    'grid text-sm sm:grid-cols-2',
                    compact ? 'gap-x-4' : 'gap-x-6',
                )}
            >
                {rows.map((row) => (
                    <div
                        key={row.label}
                        className={cn(
                            'flex items-baseline justify-between gap-3 border-b border-border/60',
                            compact ? 'py-0.5' : 'py-1',
                        )}
                    >
                        <dt className="text-muted-foreground">{row.label}</dt>
                        <dd
                            className={cn(
                                'text-right tabular-nums',
                                row.className,
                            )}
                        >
                            {row.value}
                        </dd>
                    </div>
                ))}
            </dl>
            {canViewFreight && showFinalAmount ? (
                <FtlFinalAmount totals={totals} />
            ) : null}
        </div>
    );
}

/** Live summary of the current selection; the server preview is the only source of amounts. */
export function FtlInvoiceSummary({
    totals,
    loading,
    error,
    canViewFreight,
    weightDisplay = 'mt',
}: {
    totals: FtlTotals | null;
    loading: boolean;
    error: string | null;
    canViewFreight: boolean;
    weightDisplay?: FtlWeightDisplay;
}) {
    if (error) {
        return (
            <p
                role="alert"
                className="flex items-center gap-2 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm"
            >
                <CircleAlert
                    className="size-4 shrink-0 text-destructive"
                    aria-hidden
                />
                {error}
            </p>
        );
    }
    if (totals === null) {
        return loading ? (
            <div
                className="grid grid-cols-2 gap-2 sm:grid-cols-6"
                aria-busy="true"
                aria-label="Calculating invoice amounts"
                data-testid="ftl-invoice-preview-loading"
            >
                {Array.from({ length: 6 }, (_, index) => (
                    <Skeleton key={index} className="h-14 rounded-lg" />
                ))}
            </div>
        ) : null;
    }

    return (
        <div
            className="space-y-2"
            aria-busy={loading || undefined}
            data-testid="ftl-invoice-summary"
        >
            <ConfirmationSummaryCards
                items={ftlSummaryItems(totals, canViewFreight, weightDisplay)}
                testId="ftl-summary-cards"
            />
            {canViewFreight ? (
                <div
                    className="flex flex-wrap items-center justify-between gap-2 rounded-lg border-2 border-[#2D8CFF] bg-[#2D8CFF]/5 px-4 py-3"
                    data-testid="ftl-final-amount"
                >
                    <span className="text-sm font-semibold tracking-wide uppercase">
                        Final Invoice Amount
                    </span>
                    <span className="text-2xl font-bold text-[#1F6FD1] tabular-nums">
                        {formatAmount(totals.invoice_total)}
                    </span>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Freight and invoice amounts are hidden for your role.
                </p>
            )}
        </div>
    );
}
