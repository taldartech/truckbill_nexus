import { ChevronDown, ChevronRight } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { DisplayDate } from '@/components/display-date';
import { formatAmount, formatKgAsMt, formatRate } from '@/lib/display-format';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';
import { cn } from '@/lib/utils';
import type { FtlBilty, FtlBiltyGroup } from './types';

type SelectionState = 'none' | 'some' | 'all';

export function selectionState(
    ids: string[],
    selected: ReadonlySet<string>,
): SelectionState {
    const count = ids.filter((id) => selected.has(id)).length;
    if (count === 0) {
        return 'none';
    }

    return count === ids.length ? 'all' : 'some';
}

/** Native checkbox with the indeterminate ("mixed") state for group / all selection. */
export function TriStateCheckbox({
    state,
    onChange,
    label,
    disabled = false,
}: {
    state: SelectionState;
    onChange: (checked: boolean) => void;
    label: string;
    disabled?: boolean;
}) {
    const ref = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (ref.current) {
            ref.current.indeterminate = state === 'some';
        }
    }, [state]);

    return (
        <input
            ref={ref}
            type="checkbox"
            className="size-4 cursor-pointer accent-[#2D8CFF] disabled:cursor-not-allowed"
            checked={state === 'all'}
            aria-checked={state === 'some' ? 'mixed' : state === 'all'}
            aria-label={label}
            disabled={disabled}
            onChange={(event) => onChange(event.target.checked)}
        />
    );
}

function rateLabel(bilty: FtlBilty): string {
    if (bilty.has_multiple_rates) {
        return 'Multiple';
    }
    if (bilty.rate === null) {
        return '—';
    }

    return formatRate(bilty.rate);
}

function GoodsBreakdown({
    bilty,
    canViewFreight,
}: {
    bilty: FtlBilty;
    canViewFreight: boolean;
}) {
    return (
        <div className="overflow-x-auto">
            <table
                className="w-full max-w-3xl min-w-[28rem] text-xs"
                aria-label={`Goods of Bilty ${bilty.lr_number}`}
            >
                <thead className="text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            className="px-2 py-1 text-left font-medium"
                        >
                            Goods
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-right font-medium"
                        >
                            Charged Weight
                        </th>
                        <th
                            scope="col"
                            className="px-2 py-1 text-left font-medium"
                        >
                            Rate Type
                        </th>
                        {canViewFreight ? (
                            <>
                                <th
                                    scope="col"
                                    className="px-2 py-1 text-right font-medium"
                                >
                                    Freight Rate
                                </th>
                                <th
                                    scope="col"
                                    className="px-2 py-1 text-right font-medium"
                                >
                                    Amount
                                </th>
                            </>
                        ) : null}
                    </tr>
                </thead>
                <tbody>
                    {bilty.goods.map((row, index) => (
                        <tr key={`${row.name}-${index}`}>
                            <td className="px-2 py-1">{row.name}</td>
                            <td className="px-2 py-1 text-right tabular-nums">
                                {formatKgAsMt(row.charged_weight_kg)}
                            </td>
                            <td className="px-2 py-1">
                                {row.rate_type
                                    ? freightRateTypeLabel(row.rate_type)
                                    : '—'}
                            </td>
                            {canViewFreight ? (
                                <>
                                    <td className="px-2 py-1 text-right tabular-nums">
                                        {formatRate(row.rate)}
                                    </td>
                                    <td className="px-2 py-1 text-right tabular-nums">
                                        {formatAmount(row.amount)}
                                    </td>
                                </>
                            ) : null}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function BiltyRow({
    bilty,
    checked,
    onToggle,
    canViewFreight,
    columnCount,
}: {
    bilty: FtlBilty;
    checked: boolean;
    onToggle: (id: string) => void;
    canViewFreight: boolean;
    columnCount: number;
}) {
    const [expanded, setExpanded] = useState(false);
    const hasBreakdown = bilty.goods.length > 1 || bilty.has_multiple_rates;
    const breakdownId = `ftl-goods-${bilty.id}`;

    return (
        <Fragment>
            <tr
                className={cn(
                    'border-t border-border/60',
                    checked && 'bg-[#2D8CFF]/5',
                )}
                data-testid="ftl-bilty-row"
                data-bilty-number={bilty.lr_number}
            >
                <td className="px-1.5 py-1.5">
                    <input
                        type="checkbox"
                        className="size-4 cursor-pointer accent-[#2D8CFF]"
                        checked={checked}
                        aria-label={`Select Bilty ${bilty.lr_number}`}
                        onChange={() => onToggle(bilty.id)}
                    />
                </td>
                <td className="px-1.5 py-1.5 whitespace-nowrap">
                    <span className="font-medium">{bilty.lr_number}</span>
                </td>
                <td className="px-1.5 py-1.5 whitespace-nowrap">
                    <DisplayDate value={bilty.lr_date} />
                </td>
                <td className="px-1.5 py-1.5 whitespace-nowrap">
                    {bilty.vehicle_number ?? '—'}
                </td>
                <td
                    className="max-w-[6.5rem] truncate px-1.5 py-1.5"
                    title={bilty.from ?? undefined}
                >
                    {bilty.from ?? '—'}
                </td>
                <td
                    className="max-w-[6.5rem] truncate px-1.5 py-1.5"
                    title={bilty.to ?? undefined}
                >
                    {bilty.to ?? '—'}
                </td>
                <td className="max-w-[5.5rem] truncate px-1.5 py-1.5">
                    {hasBreakdown ? (
                        <button
                            type="button"
                            className="inline-flex items-center gap-0.5 font-medium text-[#2D8CFF] hover:underline"
                            aria-expanded={expanded}
                            aria-controls={breakdownId}
                            onClick={() => setExpanded((open) => !open)}
                        >
                            {expanded ? (
                                <ChevronDown className="size-3.5" aria-hidden />
                            ) : (
                                <ChevronRight
                                    className="size-3.5"
                                    aria-hidden
                                />
                            )}
                            {bilty.goods.length > 1
                                ? `Multiple (${bilty.goods.length})`
                                : (bilty.goods[0]?.name ?? 'Goods')}
                        </button>
                    ) : (
                        (bilty.goods[0]?.name ?? '—')
                    )}
                </td>
                <td className="px-1.5 py-1.5 text-right whitespace-nowrap tabular-nums">
                    {formatKgAsMt(bilty.charged_weight_kg)}
                </td>
                {canViewFreight ? (
                    <>
                        <td className="px-1.5 py-1.5 text-right whitespace-nowrap tabular-nums">
                            {rateLabel(bilty)}
                            {!bilty.has_multiple_rates && bilty.rate_type ? (
                                <span className="block text-[10px] leading-tight text-muted-foreground">
                                    {freightRateTypeLabel(bilty.rate_type)}
                                </span>
                            ) : null}
                        </td>
                        <td className="px-1.5 py-1.5 text-right whitespace-nowrap tabular-nums">
                            {formatAmount(bilty.bilty_amount)}
                        </td>
                        <td className="px-1.5 py-1.5 text-right whitespace-nowrap tabular-nums">
                            {formatAmount(bilty.additional_charges)}
                        </td>
                        <td className="px-1.5 py-1.5 text-right whitespace-nowrap text-red-700 tabular-nums">
                            {formatAmount(bilty.deductions)}
                        </td>
                        <td className="px-1.5 py-1.5 text-right font-semibold whitespace-nowrap tabular-nums">
                            {formatAmount(bilty.net_amount)}
                        </td>
                    </>
                ) : null}
            </tr>
            {hasBreakdown && expanded ? (
                <tr id={breakdownId} className="bg-muted/30">
                    <td />
                    <td colSpan={columnCount - 1} className="px-2 py-1.5">
                        <GoodsBreakdown
                            bilty={bilty}
                            canViewFreight={canViewFreight}
                        />
                    </td>
                </tr>
            ) : null}
        </Fragment>
    );
}

const BASE_HEADERS = [
    'Bilty No',
    'Date',
    'Truck No',
    'From',
    'To',
    'Goods',
    'Weight',
];
const FREIGHT_HEADERS = [
    'Rate',
    'Bilty Amt',
    'Addl. Chg',
    'Deductions',
    'Net Billable',
];
const RIGHT_ALIGNED = new Set(['Weight', ...FREIGHT_HEADERS]);
const HEADER_TITLES: Record<string, string> = {
    Date: 'Bilty Date',
    Weight: 'Charged Weight',
    Rate: 'Freight Rate',
    'Bilty Amt': 'Bilty Amount',
    'Addl. Chg': 'Additional Charges',
};

function BiltyGroupTable({
    group,
    selected,
    onToggle,
    onToggleMany,
    canViewFreight,
}: {
    group: FtlBiltyGroup;
    selected: ReadonlySet<string>;
    onToggle: (id: string) => void;
    onToggleMany: (ids: string[], checked: boolean) => void;
    canViewFreight: boolean;
}) {
    const ids = group.bilties.map((bilty) => bilty.id);
    const state = selectionState(ids, selected);
    const selectedCount = ids.filter((id) => selected.has(id)).length;
    const headers = canViewFreight
        ? [...BASE_HEADERS, ...FREIGHT_HEADERS]
        : BASE_HEADERS;
    const isNoPod = group.memo_number === null;

    return (
        <section
            className="overflow-hidden rounded-lg border border-border"
            aria-label={isNoPod ? 'NO POD' : `Memo ${group.label}`}
            data-testid="ftl-bilty-group"
            data-group-label={group.label}
        >
            <header
                className={cn(
                    'flex flex-wrap items-center gap-x-5 gap-y-1 border-b border-border px-3 py-2 text-sm',
                    isNoPod
                        ? 'bg-amber-50 dark:bg-amber-950/30'
                        : 'bg-muted/40',
                )}
            >
                <label className="flex items-center gap-2 font-semibold">
                    <TriStateCheckbox
                        state={state}
                        label={`Select all Bilties in ${isNoPod ? 'NO POD' : `Memo ${group.label}`}`}
                        onChange={(checked) => onToggleMany(ids, checked)}
                    />
                    {isNoPod ? 'NO POD' : `Memo No. ${group.label}`}
                </label>
                {!isNoPod ? (
                    <span className="text-muted-foreground">
                        Memo Date:{' '}
                        <span className="font-medium text-foreground">
                            <DisplayDate value={group.memo_date} />
                        </span>
                    </span>
                ) : null}
                <span className="text-muted-foreground">
                    Bilties:{' '}
                    <span className="font-medium text-foreground tabular-nums">
                        {group.bilty_count}
                    </span>
                    {selectedCount > 0 ? (
                        <span className="tabular-nums">
                            {' '}
                            ({selectedCount} selected)
                        </span>
                    ) : null}
                </span>
                {canViewFreight ? (
                    <span className="text-muted-foreground">
                        Freight:{' '}
                        <span className="font-semibold text-[#1F6FD1] tabular-nums">
                            {formatAmount(group.freight_total)}
                        </span>
                    </span>
                ) : null}
            </header>
            <div className="overflow-x-auto">
                <table className="w-full border-collapse text-left text-xs">
                    <caption className="sr-only">
                        {isNoPod
                            ? 'Delivered Bilties without Memo / POD'
                            : `Delivered Bilties on Memo ${group.label}`}
                    </caption>
                    <thead className="bg-muted/30 text-[11px] text-muted-foreground">
                        <tr>
                            <th scope="col" className="w-7 px-1.5 py-1.5">
                                <span className="sr-only">Select</span>
                            </th>
                            {headers.map((header) => (
                                <th
                                    key={header}
                                    scope="col"
                                    title={HEADER_TITLES[header]}
                                    className={cn(
                                        'px-1.5 py-1.5 leading-tight font-medium whitespace-nowrap',
                                        RIGHT_ALIGNED.has(header) &&
                                            'text-right',
                                    )}
                                >
                                    {header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {group.bilties.map((bilty) => (
                            <BiltyRow
                                key={bilty.id}
                                bilty={bilty}
                                checked={selected.has(bilty.id)}
                                onToggle={onToggle}
                                canViewFreight={canViewFreight}
                                columnCount={headers.length + 1}
                            />
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

/** Delivered Bilties grouped by Memo / POD (NO POD last) with Bilty, group and all selection. */
export function FtlBiltyGroups({
    groups,
    selected,
    onToggle,
    onToggleMany,
    canViewFreight,
}: {
    groups: FtlBiltyGroup[];
    selected: ReadonlySet<string>;
    onToggle: (id: string) => void;
    onToggleMany: (ids: string[], checked: boolean) => void;
    canViewFreight: boolean;
}) {
    const allIds = groups.flatMap((group) =>
        group.bilties.map((bilty) => bilty.id),
    );

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <label className="flex items-center gap-2 font-medium">
                    <TriStateCheckbox
                        state={selectionState(allIds, selected)}
                        label="Select all Delivered Bilties"
                        onChange={(checked) => onToggleMany(allIds, checked)}
                    />
                    Select all Bilties
                </label>
                <span
                    className="text-muted-foreground tabular-nums"
                    aria-live="polite"
                    data-testid="ftl-selected-count"
                >
                    {allIds.filter((id) => selected.has(id)).length} of{' '}
                    {allIds.length} Bilties selected
                </span>
            </div>
            {groups.map((group) => (
                <BiltyGroupTable
                    key={group.key}
                    group={group}
                    selected={selected}
                    onToggle={onToggle}
                    onToggleMany={onToggleMany}
                    canViewFreight={canViewFreight}
                />
            ))}
        </div>
    );
}
