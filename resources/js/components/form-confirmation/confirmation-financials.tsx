import {
    formatAmount,
    formatPercent,
    formatQuantity,
    formatRate,
    formatSignedAmount,
    formatWeightKg,
    formatWeightMt,
} from '@/lib/display-format';
import { financialToneClass, type FinancialTone } from '@/lib/financial-tone';
import { cn } from '@/lib/utils';
import { financialRoleStyle, type FinancialRole } from './financial-role';

/** Display format for a confirmation figure (Rules §45). */
export type FigureFormat =
    | 'amount'
    | 'signedAmount'
    | 'rate'
    | 'percent'
    | 'weightMt'
    | 'weightKg'
    | 'quantity';

type FigureValue = string | number | null | undefined;

const FORMATTERS: Record<FigureFormat, (value: FigureValue) => string> = {
    amount: formatAmount,
    signedAmount: formatSignedAmount,
    rate: formatRate,
    percent: formatPercent,
    weightMt: formatWeightMt,
    weightKg: formatWeightKg,
    quantity: formatQuantity,
};

/** A formatted figure emphasised by its financial role. */
export function FinancialValue({
    value,
    role = 'neutral',
    format = 'amount',
}: {
    value: FigureValue;
    role?: FinancialRole;
    format?: FigureFormat;
}) {
    const style = financialRoleStyle(role, value);

    return (
        <span
            className={cn(
                'tabular-nums',
                style.bold && 'font-bold',
                style.tone && financialToneClass[style.tone],
            )}
            data-financial-role={role}
        >
            {FORMATTERS[format](value)}
        </span>
    );
}

export type ConfirmationSummaryItem = {
    label: string;
    value: FigureValue;
    role?: FinancialRole;
    format?: FigureFormat;
    /** Short qualifier under the value, e.g. "Planned — not posted". */
    hint?: string;
};

const CARD_TONE_CLASS: Record<FinancialTone | 'none', string> = {
    info: 'border-sky-200 bg-sky-50 dark:border-sky-900 dark:bg-sky-950/40',
    warning:
        'border-amber-200 bg-amber-50 dark:border-amber-900 dark:bg-amber-950/40',
    positive:
        'border-emerald-200 bg-emerald-50 dark:border-emerald-900 dark:bg-emerald-950/40',
    negative: 'border-red-200 bg-red-50 dark:border-red-900 dark:bg-red-950/40',
    emphasis:
        'border-2 border-slate-400 bg-slate-50 dark:border-slate-500 dark:bg-muted/40',
    none: 'border-border bg-card',
};

const CARD_COLUMNS: Record<number, string> = {
    1: 'sm:grid-cols-1',
    2: 'sm:grid-cols-2',
    3: 'sm:grid-cols-3',
    4: 'sm:grid-cols-4',
    5: 'sm:grid-cols-3 lg:grid-cols-5',
    6: 'sm:grid-cols-3 lg:grid-cols-6',
};

/** Summary cards for totals; the role decides the tint, the text always carries the meaning. */
export function ConfirmationSummaryCards({
    items,
    testId = 'confirmation-summary-cards',
}: {
    items: ConfirmationSummaryItem[];
    testId?: string;
}) {
    if (items.length === 0) {
        return null;
    }

    return (
        <dl
            className={cn(
                'grid grid-cols-1 gap-2 min-[420px]:grid-cols-2',
                CARD_COLUMNS[Math.min(items.length, 6)],
            )}
            data-testid={testId}
        >
            {items.map((item) => {
                const role = item.role ?? 'neutral';
                const style = financialRoleStyle(role, item.value);

                return (
                    <div
                        key={item.label}
                        className={cn(
                            'min-w-0 rounded-lg border px-3 py-2',
                            CARD_TONE_CLASS[style.tone ?? 'none'],
                        )}
                        data-summary-role={role}
                    >
                        <dt className="text-xs font-medium text-muted-foreground">
                            {item.label}
                        </dt>
                        <dd className="text-base leading-snug font-semibold break-words">
                            <FinancialValue
                                value={item.value}
                                role={role}
                                format={item.format}
                            />
                        </dd>
                        {item.hint ? (
                            <p className="text-xs text-muted-foreground">
                                {item.hint}
                            </p>
                        ) : null}
                    </div>
                );
            })}
        </dl>
    );
}
