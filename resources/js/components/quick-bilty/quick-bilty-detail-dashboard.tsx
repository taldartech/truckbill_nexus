import { Link } from '@inertiajs/react';
import { Eye, Printer } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { displayMoney } from '@/components/quick-bilty/display-money';
import { QuickBiltyLifecycleTimeline } from '@/components/quick-bilty/quick-bilty-lifecycle-timeline';
import {
    printActionClass,
    viewActionClass,
} from '@/components/quick-bilty/view-action-tone';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import type {
    DashboardField,
    DashboardSection,
    LifecycleStage,
    LinkedBiltyPanel,
    QuickBiltyDashboard,
    StopCard,
    SummaryStripItem,
} from '@/components/quick-bilty/types';

/** Brand logo green → blue gradient for all section headers. */
const sectionHeaderClass =
    'bg-brand-gradient px-3 py-2 text-base font-semibold text-white';

const stripTone: Record<string, string> = {
    success: 'text-emerald-700',
    danger: 'text-destructive',
    warning: 'text-amber-700',
    primary: 'text-brand-blue',
    info: 'text-foreground',
};

function ExpandableDescription({ text }: { text: string }) {
    const [expanded, setExpanded] = useState(false);
    const [needsToggle, setNeedsToggle] = useState(false);
    const textRef = useRef<HTMLSpanElement>(null);

    useEffect(() => {
        const node = textRef.current;
        if (!node) {
            return;
        }

        const measure = () => {
            const wasClamped = node.classList.contains('line-clamp-2');
            if (!wasClamped) {
                node.classList.add('line-clamp-2');
            }
            const overflowing = node.scrollHeight > node.clientHeight + 1;
            if (!wasClamped) {
                node.classList.remove('line-clamp-2');
            }
            setNeedsToggle(overflowing);
            if (!overflowing) {
                setExpanded(false);
            }
        };

        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => observer.disconnect();
    }, [text]);

    return (
        <div className="max-w-[22rem] min-w-[12rem] sm:max-w-[28rem] sm:min-w-[16rem]">
            <span
                ref={textRef}
                className={cn(
                    'block text-sm leading-snug break-words',
                    !expanded && needsToggle && 'line-clamp-2',
                )}
            >
                {text}
            </span>
            {needsToggle ? (
                <button
                    type="button"
                    className="mt-0.5 text-sm font-medium text-brand-blue hover:underline"
                    onClick={() => setExpanded((value) => !value)}
                >
                    {expanded ? '...less' : '...more'}
                </button>
            ) : null}
        </div>
    );
}

function ClampedAddress({ text }: { text: string }) {
    const normalized = text.replace(/\s+/g, ' ').trim();

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <span
                    tabIndex={0}
                    title={normalized}
                    className="block max-w-full cursor-default truncate text-sm leading-snug text-foreground"
                >
                    {normalized}
                </span>
            </TooltipTrigger>
            <TooltipContent
                side="top"
                className="z-[80] max-w-sm text-left break-words whitespace-normal"
            >
                {normalized}
            </TooltipContent>
        </Tooltip>
    );
}

function LinkedCountBadge({
    label,
    count,
    href,
    testId,
}: {
    label: string;
    count: number;
    href?: string | null;
    testId: string;
}) {
    const badge = (
        <span className="inline-flex overflow-hidden rounded-full border border-sky-300 bg-sky-100 text-xs font-semibold text-sky-900">
            <span className="px-2 py-0.5">{label}</span>
            <span className="border-l border-sky-300 bg-sky-200/80 px-2 py-0.5 tabular-nums">
                {count}
            </span>
        </span>
    );

    if (!href) {
        return badge;
    }

    return (
        <Link href={href} className="hover:opacity-90" data-testid={testId}>
            {badge}
        </Link>
    );
}

function FieldValue({ field }: { field: DashboardField }) {
    const value =
        field.format === 'status' && field.value ? (
            <WorkspaceStatusBadge status={field.value} />
        ) : field.format === 'badge' && field.value ? (
            <span className="inline-flex items-center rounded-md border border-sky-300 bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-900">
                {field.value}
            </span>
        ) : (
            <div
                className={cn(
                    'text-sm font-semibold text-foreground',
                    field.tone === 'emphasis' && 'text-foreground',
                    field.tone === 'warning' && 'text-amber-700',
                    field.format === 'money' && 'tabular-nums',
                    field.href && 'text-brand-blue',
                )}
            >
                {field.format === 'money'
                    ? displayMoney(field.value)
                    : (field.value ?? '—')}
            </div>
        );

    if (!field.href || field.value === '—' || !field.value) {
        return value;
    }

    return (
        <Link
            href={field.href}
            className="inline-flex max-w-full no-underline hover:no-underline"
            data-testid={`quick-bilty-field-link-${field.label}`}
        >
            {value}
        </Link>
    );
}

function FieldGrid({ fields }: { fields: DashboardField[] }) {
    return (
        <div className="grid grid-cols-2 gap-x-4 gap-y-3 p-3 sm:grid-cols-3 lg:grid-cols-4">
            {fields.map((field) => (
                <div key={`${field.label}-${field.value}`} className="min-w-0">
                    <div className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                        {field.label}
                    </div>
                    <FieldValue field={field} />
                    {(field.lines ?? []).length > 0 ? (
                        <div className="truncate text-sm text-foreground">
                            {(field.lines ?? []).join(' · ')}
                        </div>
                    ) : null}
                    {field.address ? (
                        <ClampedAddress text={field.address} />
                    ) : null}
                    {field.city || field.state ? (
                        <div className="truncate text-sm text-foreground">
                            {[field.city, field.state]
                                .filter(Boolean)
                                .join(', ')}
                        </div>
                    ) : null}
                    {field.sub && (field.lines ?? []).length === 0 ? (
                        <div className="text-sm break-words text-muted-foreground">
                            {field.sub}
                        </div>
                    ) : null}
                </div>
            ))}
        </div>
    );
}

function LinkedBiltiesPanel({ panel }: { panel: LinkedBiltyPanel }) {
    return (
        <div
            className="border-t border-border"
            data-testid="quick-bilty-linked-panel"
        >
            <div className="flex flex-wrap items-center gap-2 bg-muted/40 px-3 py-2.5">
                <span className="text-sm font-semibold text-foreground">
                    {panel.title}
                </span>
                <span className="text-sm text-muted-foreground">
                    {panel.group_number}
                </span>
                <WorkspaceStatusBadge status={panel.status} />
            </div>

            {panel.members.length === 0 ? (
                <p className="px-3 py-3 text-sm text-muted-foreground">
                    No other linked bilties in this group.
                </p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-base">
                        <thead className="bg-muted/20 text-left text-sm text-muted-foreground">
                            <tr>
                                <th className="px-3 py-2 font-medium">Bilty</th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Customer
                                </th>
                                <th className="px-3 py-2 font-medium">Route</th>
                                <th className="px-3 py-2 font-medium">
                                    Lorry hire
                                </th>
                                <th className="px-3 py-2 font-medium" />
                            </tr>
                        </thead>
                        <tbody>
                            {panel.members.map((member) => (
                                <tr
                                    key={member.id}
                                    className="border-t border-border"
                                    data-testid="quick-bilty-linked-member"
                                >
                                    <td className="px-3 py-2 font-semibold text-foreground">
                                        {member.lr_number}
                                    </td>
                                    <td className="px-3 py-2">
                                        {member.status ? (
                                            <WorkspaceStatusBadge
                                                status={member.status}
                                            />
                                        ) : (
                                            '—'
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-foreground">
                                        {member.customer ?? '—'}
                                    </td>
                                    <td className="px-3 py-2 text-foreground">
                                        {member.route ?? '—'}
                                    </td>
                                    <td className="px-3 py-2 text-foreground">
                                        {member.hire_number &&
                                        member.hire_url ? (
                                            <Link
                                                href={member.hire_url}
                                                className="font-semibold text-brand-blue no-underline hover:no-underline"
                                            >
                                                {member.hire_number}
                                            </Link>
                                        ) : (
                                            (member.hire_number ?? '—')
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {member.show_url ? (
                                            <AppIconAction
                                                icon={Eye}
                                                label={`View ${member.lr_number}`}
                                                href={member.show_url}
                                                variant="outline"
                                                size="sm"
                                                className={viewActionClass}
                                            >
                                                <span className="text-sm font-medium">
                                                    View
                                                </span>
                                            </AppIconAction>
                                        ) : null}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

function SummaryStrip({ items }: { items: SummaryStripItem[] }) {
    if (items.length === 0) {
        return null;
    }

    return (
        <section
            className="overflow-hidden rounded-xl border border-border bg-card shadow-sm"
            data-testid="quick-bilty-summary-strip"
        >
            <div className={sectionHeaderClass}>Summary</div>
            <div className="flex flex-nowrap gap-2 overflow-x-auto p-2">
                {items.map((item) => (
                    <div
                        key={item.key}
                        className="min-w-0 flex-1 rounded-md border border-border bg-muted/40 px-2 py-1.5"
                    >
                        <div className="truncate text-xs font-medium tracking-wide text-muted-foreground uppercase">
                            {item.label}
                        </div>
                        {item.pending ? (
                            <div className="mt-0.5 text-sm font-medium text-amber-700">
                                {item.pending}
                            </div>
                        ) : item.subs && item.subs.length > 0 ? (
                            <div className="mt-0.5 space-y-0.5">
                                {item.subs.map((sub) => (
                                    <div
                                        key={`${item.key}-${sub.label}`}
                                        className="flex items-baseline justify-between gap-2 text-xs"
                                    >
                                        <span className="truncate text-muted-foreground">
                                            {sub.label}
                                        </span>
                                        <span
                                            className={cn(
                                                'shrink-0 font-semibold tabular-nums',
                                                stripTone[sub.tone] ??
                                                    'text-foreground',
                                            )}
                                        >
                                            {displayMoney(sub.amount)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <div
                                className={cn(
                                    'truncate text-base font-semibold text-foreground tabular-nums',
                                    stripTone[item.tone],
                                )}
                            >
                                {displayMoney(item.amount)}
                            </div>
                        )}
                        {!item.pending && item.hint ? (
                            <div className="truncate text-xs text-muted-foreground">
                                {item.hint}
                            </div>
                        ) : null}
                    </div>
                ))}
            </div>
        </section>
    );
}

const loadToneClass: Record<string, string> = {
    success: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    info: 'border-sky-200 bg-sky-50 text-sky-800',
    danger: 'border-red-200 bg-red-50 text-red-800',
    muted: 'border-border bg-muted/50 text-muted-foreground',
};

function StopCardView({
    stop,
    nested = false,
}: {
    stop: StopCard;
    nested?: boolean;
}) {
    return (
        <article
            className={cn(
                'overflow-hidden rounded-lg border bg-card',
                nested
                    ? 'border-border/80 shadow-none'
                    : 'border-border shadow-sm',
                stop.highlighted && 'ring-2 ring-primary/30',
            )}
            data-testid={`quick-bilty-stop-${stop.key}`}
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-muted/30 px-3 py-2.5">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    <span
                        className={cn(
                            'rounded-md px-2 py-0.5 text-xs font-semibold',
                            nested
                                ? 'border border-emerald-200 bg-emerald-50 text-emerald-800'
                                : 'bg-primary text-primary-foreground',
                        )}
                    >
                        {stop.code}
                    </span>
                    <span className="text-sm font-semibold text-foreground">
                        {stop.route}
                    </span>
                    {stop.load_label ? (
                        <span
                            className={cn(
                                'rounded-md border px-2 py-0.5 text-xs font-medium',
                                loadToneClass[stop.load_tone ?? 'muted'] ??
                                    loadToneClass.muted,
                            )}
                        >
                            {stop.load_label}
                        </span>
                    ) : null}
                    {(stop.flags ?? []).map((flag) => (
                        <span
                            key={flag}
                            className="rounded-md border border-border bg-background px-2 py-0.5 text-xs text-muted-foreground"
                        >
                            {flag}
                        </span>
                    ))}
                </div>
                <div
                    className={cn(
                        'text-sm font-semibold tabular-nums',
                        stop.freight
                            ? 'text-foreground'
                            : 'text-muted-foreground',
                    )}
                >
                    {stop.freight ? displayMoney(stop.freight) : 'No freight'}
                </div>
            </div>

            {stop.fields.length > 0 ? <FieldGrid fields={stop.fields} /> : null}

            {stop.meta && stop.meta.length > 0 ? (
                <div className="flex flex-wrap gap-x-4 gap-y-1 border-t border-border bg-muted/20 px-3 py-2 text-sm text-muted-foreground">
                    {stop.meta.map((item) => (
                        <span key={`${stop.key}-${item.label}`}>
                            {item.label}:{' '}
                            <strong className="font-semibold text-foreground">
                                {item.value ?? '—'}
                            </strong>
                        </span>
                    ))}
                </div>
            ) : null}

            {stop.children && stop.children.length > 0 ? (
                <div className="space-y-2 border-t border-border bg-muted/10 p-3">
                    <div className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Associated drops ({stop.children.length})
                    </div>
                    {stop.children.map((child) => (
                        <StopCardView key={child.key} stop={child} nested />
                    ))}
                </div>
            ) : null}
        </article>
    );
}

function StopCardsBody({ section }: { section: DashboardSection }) {
    const stops = section.stops ?? [];

    if (stops.length === 0) {
        return (
            <p className="px-3 py-4 text-base text-muted-foreground">
                {section.empty_text ?? 'No stops recorded.'}
            </p>
        );
    }

    return (
        <div className="space-y-3 p-3">
            {section.route_preview ? (
                <div className="rounded-md border border-border bg-muted/30 px-3 py-2 text-sm">
                    <span className="font-medium text-muted-foreground">
                        Route:{' '}
                    </span>
                    <span className="font-semibold text-foreground">
                        {section.route_preview}
                    </span>
                </div>
            ) : null}
            {stops.map((stop) => (
                <StopCardView key={stop.key} stop={stop} />
            ))}
        </div>
    );
}

function SectionCard({ section }: { section: DashboardSection }) {
    return (
        <section
            className="overflow-hidden rounded-xl border border-border bg-card shadow-sm"
            data-testid={`quick-bilty-section-${section.key}`}
        >
            <div
                className={cn(
                    'flex items-center justify-between gap-2',
                    sectionHeaderClass,
                )}
            >
                <span className="flex flex-wrap items-center gap-2">
                    {section.title}
                    {section.badge ? (
                        <span
                            className={cn(
                                'rounded-md px-2 py-0.5 text-xs font-semibold',
                                section.badge_tone === 'amber'
                                    ? 'border border-amber-300 bg-amber-100 text-amber-900'
                                    : 'bg-white/20 font-medium text-white',
                            )}
                        >
                            {section.badge}
                        </span>
                    ) : null}
                    {section.link_badge ? (
                        <LinkedCountBadge
                            label={section.link_badge.label}
                            count={section.link_badge.count}
                            href={section.link_href}
                            testId={`quick-bilty-section-${section.key}-link-badge`}
                        />
                    ) : null}
                </span>
                {section.action?.href || section.action?.print_href ? (
                    <div className="flex shrink-0 items-center gap-1.5">
                        {section.action.href ? (
                            <AppIconAction
                                icon={Eye}
                                label={`View ${section.title}`}
                                href={section.action.href}
                                variant="outline"
                                size="sm"
                                className={viewActionClass}
                                data-testid={`quick-bilty-section-${section.key}-action`}
                            >
                                <span className="text-sm font-medium">
                                    View
                                </span>
                            </AppIconAction>
                        ) : null}
                        {section.action.print_href ? (
                            <AppIconAction
                                icon={Printer}
                                label={`Print ${section.title}`}
                                href={section.action.print_href}
                                external
                                variant="outline"
                                size="sm"
                                className={printActionClass}
                                data-testid={`quick-bilty-section-${section.key}-print`}
                            >
                                <span className="text-sm font-medium">
                                    Print
                                </span>
                            </AppIconAction>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {section.type === 'info_grid' && section.fields ? (
                <>
                    <FieldGrid fields={section.fields} />
                    {section.linked_panel ? (
                        <LinkedBiltiesPanel panel={section.linked_panel} />
                    ) : null}
                </>
            ) : null}

            {section.type === 'stop_cards' ? (
                <StopCardsBody section={section} />
            ) : null}

            {section.type === 'table' ? (
                section.rows && section.rows.length > 0 ? (
                    <div className="overflow-x-auto">
                        <table className="w-full text-base">
                            <thead className="bg-muted/40 text-left text-sm text-muted-foreground">
                                <tr>
                                    {(section.columns ?? []).map((col) => (
                                        <th
                                            key={col.key}
                                            className={cn(
                                                'px-3 py-2 font-medium',
                                                col.align === 'right' &&
                                                    'text-right',
                                                col.nowrap &&
                                                    'whitespace-nowrap',
                                                col.key === 'description' &&
                                                    'w-[28%] max-w-[28rem] min-w-[12rem]',
                                            )}
                                        >
                                            {col.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {section.rows.map((row, index) => (
                                    <tr
                                        key={`${section.key}-${index}`}
                                        className="border-t border-border"
                                    >
                                        {(section.columns ?? []).map((col) => {
                                            const raw = row[col.key] ?? '—';
                                            const isMoney =
                                                col.format === 'money' ||
                                                col.key === 'amount' ||
                                                col.key === 'freight' ||
                                                col.key === 'total' ||
                                                col.key === 'paid' ||
                                                col.key === 'balance';

                                            return (
                                                <td
                                                    key={col.key}
                                                    className={cn(
                                                        'px-3 py-2 text-foreground',
                                                        col.align === 'right' &&
                                                            'text-right tabular-nums',
                                                        col.nowrap &&
                                                            'whitespace-nowrap',
                                                        col.key ===
                                                            'description' &&
                                                            'align-top',
                                                    )}
                                                >
                                                    {col.format === 'status' ? (
                                                        raw && raw !== '—' ? (
                                                            <WorkspaceStatusBadge
                                                                status={raw}
                                                            />
                                                        ) : (
                                                            '—'
                                                        )
                                                    ) : col.format ===
                                                      'action' ? (
                                                        row.show_url ||
                                                        row.print_url ? (
                                                            <div className="flex items-center justify-end gap-1.5">
                                                                {row.show_url ? (
                                                                    <AppIconAction
                                                                        icon={
                                                                            Eye
                                                                        }
                                                                        label={`View ${row.number ?? 'record'}`}
                                                                        href={
                                                                            row.show_url
                                                                        }
                                                                        variant="outline"
                                                                        size="sm"
                                                                        className={
                                                                            viewActionClass
                                                                        }
                                                                    >
                                                                        <span className="text-sm font-medium">
                                                                            View
                                                                        </span>
                                                                    </AppIconAction>
                                                                ) : null}
                                                                {row.print_url ? (
                                                                    <AppIconAction
                                                                        icon={
                                                                            Printer
                                                                        }
                                                                        label={`Print ${row.number ?? 'record'}`}
                                                                        href={
                                                                            row.print_url
                                                                        }
                                                                        external
                                                                        variant="outline"
                                                                        size="sm"
                                                                        className={
                                                                            printActionClass
                                                                        }
                                                                    >
                                                                        <span className="text-sm font-medium">
                                                                            Print
                                                                        </span>
                                                                    </AppIconAction>
                                                                ) : null}
                                                            </div>
                                                        ) : null
                                                    ) : col.key ===
                                                      'description' ? (
                                                        <ExpandableDescription
                                                            text={raw}
                                                        />
                                                    ) : isMoney ? (
                                                        displayMoney(raw)
                                                    ) : (
                                                        raw
                                                    )}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {section.footer ? (
                            <div className="flex items-center justify-between border-t border-border bg-muted/40 px-3 py-2 text-base">
                                <span className="font-medium text-muted-foreground">
                                    {section.footer.label}
                                </span>
                                <span className="font-semibold text-destructive tabular-nums">
                                    {displayMoney(section.footer.value)}
                                </span>
                            </div>
                        ) : null}
                    </div>
                ) : (
                    <p className="px-3 py-4 text-base text-muted-foreground">
                        {section.empty_text ?? 'No rows.'}
                    </p>
                )
            ) : null}
        </section>
    );
}

export function QuickBiltyDetailDashboard({
    dashboard,
    lifecycleStages = [],
}: {
    dashboard: QuickBiltyDashboard;
    lifecycleStages?: LifecycleStage[];
}) {
    return (
        <div className="space-y-3" data-testid="quick-bilty-detail-dashboard">
            <SummaryStrip items={dashboard.summary_strip.items} />
            {lifecycleStages.length > 0 ? (
                <QuickBiltyLifecycleTimeline stages={lifecycleStages} />
            ) : null}
            <div className="grid gap-3">
                {dashboard.sections.map((section) => (
                    <SectionCard key={section.key} section={section} />
                ))}
            </div>
        </div>
    );
}
