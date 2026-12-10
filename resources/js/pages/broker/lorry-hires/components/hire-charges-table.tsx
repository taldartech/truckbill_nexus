import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import {
    formatAmount,
    formatKgAsMt,
    formatQuantity,
    formatRate,
} from '@/lib/display-format';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';
import type { HireRateBasis } from '@/lib/lorry-hire-financials';
import { parseNumeric } from '@/lib/operational-weight';
import { cn } from '@/lib/utils';

export type HireGoodsRow = HireRateBasis & { id: string; label: string };

export type HireLineDraft = {
    lr_goods_row_id: string;
    rate_type: string;
    rate: string;
};

export type CustomerFreightLine = {
    lr_goods_row_id: string;
    rate_type: string;
    rate: string | null;
    customer_freight_amount: string | null;
};

type Props = {
    goodsRows: HireGoodsRow[];
    lines: HireLineDraft[];
    lineFreights: Array<number | null>;
    rateTypeOptions: Array<{ value: string; label: string }>;
    /** Null hides every customer freight column (No-Freight View). */
    customerFreight: {
        lines: CustomerFreightLine[];
        total: string;
    } | null;
    transporterFreightTotal: number;
    lineError: (
        index: number,
        field: 'rate_type' | 'rate',
    ) => string | undefined;
    onChange: (index: number, patch: Partial<HireLineDraft>) => void;
};

const SELECT_CLASS =
    'flex h-9 w-full min-w-[9.5rem] rounded-md border border-input bg-background px-2 text-sm';

function rateUnitHint(rateType: string, semantics: string): string {
    switch (rateType) {
        case 'fixed_amount':
            return 'Total amount (₹)';
        case 'per_package_unit':
            return '₹ per unit';
        default:
            return semantics === 'weight_mt' ? '₹ per MT' : '₹ per KG';
    }
}

/** Per-goods customer freight (read-only, from the Bilty) beside the editable transporter freight. */
export function HireChargesTable({
    goodsRows,
    lines,
    lineFreights,
    rateTypeOptions,
    customerFreight,
    transporterFreightTotal,
    lineError,
    onChange,
}: Props) {
    const showCustomer = customerFreight !== null;
    const customerLineFor = (rowId: string) =>
        customerFreight?.lines.find((line) => line.lr_goods_row_id === rowId);

    return (
        <div className="lrf-custom-table-wrap lrf-hire-charges">
            <table
                className="lrf-custom-table lrf-hire-charges__table"
                data-testid="hire-charges-table"
            >
                <thead>
                    <tr className="lrf-hire-charges__groups">
                        <th colSpan={2} />
                        {showCustomer ? (
                            <th
                                colSpan={2}
                                className="lrf-hire-charges__group lrf-hire-charges__group--customer"
                            >
                                Customer Freight · from Bilty
                            </th>
                        ) : null}
                        <th
                            colSpan={3}
                            className="lrf-hire-charges__group lrf-hire-charges__group--transporter"
                        >
                            Transporter Freight · payable
                        </th>
                    </tr>
                    <tr>
                        <th>Goods</th>
                        <th className="text-right">Charged Weight</th>
                        {showCustomer ? (
                            <>
                                <th className="lrf-hire-charges__customer text-right">
                                    Rate
                                </th>
                                <th className="lrf-hire-charges__customer text-right">
                                    Amount
                                </th>
                            </>
                        ) : null}
                        <th className="lrf-hire-charges__transporter">
                            Rate Type
                        </th>
                        <th className="lrf-hire-charges__transporter">Rate</th>
                        <th className="lrf-hire-charges__transporter text-right">
                            Amount
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {goodsRows.map((row, index) => {
                        const draft = lines[index];
                        const customer = customerLineFor(row.id);
                        const hint = rateUnitHint(
                            draft.rate_type,
                            row.rate_semantics,
                        );
                        const customerAmount = parseNumeric(
                            customer?.customer_freight_amount,
                        );
                        const transporterAmount = lineFreights[index];
                        const isRateWarning =
                            showCustomer &&
                            customerAmount !== null &&
                            transporterAmount !== null &&
                            transporterAmount > customerAmount;

                        return (
                            <tr
                                key={row.id}
                                data-testid={`hire-charges-row-${index}`}
                            >
                                <td>
                                    <span className="font-semibold text-slate-800">
                                        {row.label}
                                    </span>
                                    <span className="lrf-pf__hint block">
                                        {formatQuantity(row.package_count)}{' '}
                                        units
                                    </span>
                                </td>
                                <td
                                    className="text-right tabular-nums"
                                    data-testid={`hire-charges-weight-${index}`}
                                >
                                    {formatKgAsMt(
                                        row.charged_weight ?? row.actual_weight,
                                    )}
                                </td>
                                {showCustomer ? (
                                    <>
                                        <td className="lrf-hire-charges__customer text-right tabular-nums">
                                            {formatRate(customer?.rate)}
                                            {customer ? (
                                                <span className="lrf-pf__hint block">
                                                    {freightRateTypeLabel(
                                                        customer.rate_type,
                                                    )}
                                                </span>
                                            ) : null}
                                        </td>
                                        <td
                                            className="lrf-hire-charges__customer text-right font-semibold tabular-nums"
                                            data-testid={`customer_freight_${index}`}
                                        >
                                            {formatAmount(
                                                customer?.customer_freight_amount,
                                            )}
                                        </td>
                                    </>
                                ) : null}
                                <td className="lrf-hire-charges__transporter">
                                    <select
                                        id={`rate_type_${index}`}
                                        aria-label={`Transporter rate type for ${row.label}`}
                                        className={SELECT_CLASS}
                                        value={draft.rate_type}
                                        onChange={(event) =>
                                            onChange(index, {
                                                rate_type: event.target.value,
                                            })
                                        }
                                        required
                                    >
                                        {rateTypeOptions.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError
                                        message={lineError(index, 'rate_type')}
                                    />
                                </td>
                                <td className="lrf-hire-charges__transporter">
                                    <Input
                                        id={`rate_${index}`}
                                        aria-label={`Transporter rate for ${row.label}`}
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        className={cn(
                                            'h-9 min-w-[7.5rem]',
                                            isRateWarning &&
                                                'border-amber-500 bg-amber-50/60 focus-visible:border-amber-600 focus-visible:ring-amber-500/30',
                                        )}
                                        value={draft.rate}
                                        onChange={(event) =>
                                            onChange(index, {
                                                rate: event.target.value,
                                            })
                                        }
                                        required
                                    />
                                    <span className="lrf-pf__hint block">
                                        {hint}
                                    </span>
                                    {isRateWarning ? (
                                        <span
                                            role="alert"
                                            data-testid={`rate-loss-warning-${index}`}
                                            className="mt-1 block text-xs font-medium text-amber-700"
                                        >
                                            Bilty freight (
                                            {formatAmount(customerAmount)}) is
                                            less than hire amount
                                        </span>
                                    ) : null}
                                    <InputError
                                        message={lineError(index, 'rate')}
                                    />
                                </td>
                                <td
                                    className="lrf-hire-charges__transporter text-right font-semibold tabular-nums"
                                    data-testid={`line_freight_${index}`}
                                >
                                    {formatAmount(lineFreights[index])}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
                {goodsRows.length > 1 ? (
                    <tfoot>
                        <tr className="lrf-hire-charges__total">
                            <td colSpan={2}>Total</td>
                            {showCustomer ? (
                                <>
                                    <td className="lrf-hire-charges__customer" />
                                    <td
                                        className="lrf-hire-charges__customer text-right tabular-nums"
                                        data-testid="customer_freight_total"
                                    >
                                        {formatAmount(customerFreight.total)}
                                    </td>
                                </>
                            ) : null}
                            <td
                                colSpan={2}
                                className="lrf-hire-charges__transporter"
                            />
                            <td
                                className="lrf-hire-charges__transporter text-right tabular-nums"
                                data-testid="transporter_freight_total"
                            >
                                {formatAmount(transporterFreightTotal)}
                            </td>
                        </tr>
                    </tfoot>
                ) : null}
            </table>
        </div>
    );
}
