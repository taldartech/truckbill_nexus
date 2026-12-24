import { Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { SubscriptionCancellationDialog } from '@/components/owner/subscription-cancellation-dialog';
import type { SubscriptionCancellationTarget } from '@/components/owner/subscription-cancellation-dialog';
import ShellEmptyState from '@/components/shell-empty-state';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import {
    formatAmount,
    formatPercent,
    formatQuantity,
} from '@/lib/display-format';
import { formatDisplayDateSmart } from '@/lib/dates';

type Props = {
    company: { id: string; name: string; status: string };
    ownerPanelScope: string;
    canManage: boolean;
    catalogue: {
        id: string;
        code: string;
        name: string;
        effective_from?: string | null;
    } | null;
    subscription: null | {
        id: string;
        status: string;
        tenure: string;
        activated_at: string | null;
        common_renewal_date: string | null;
        list_annual_total: string;
        discounted_annual_total: string;
        items: {
            module: string | null;
            name: string;
            capacity_units_snapshot: number | null;
        }[];
        pricing_breakdown: Record<string, unknown> | null;
    };
    available_modules: {
        module: string;
        name: string;
        annual_price: string;
        capacity_units: number | null;
    }[];
    lifecycle: {
        status: string;
        company_admin_active: boolean;
        branch_mutations_allowed: boolean;
        owner_billing_allowed: boolean;
        restriction_reason: string | null;
        matrix_authority: string;
        notes: string[];
        trial_ends_at: string | null;
        paid_through_date: string | null;
        grace_ends_on: string | null;
        cancellation_effective_on: string | null;
        common_renewal_date: string | null;
        display_date_label: string | null;
        display_date: string | null;
        remaining_period_days: number | null;
    };
    trial_entitlements?: {
        active: boolean;
        products: string[];
        product_labels: string[];
        features: string[];
        starts_at: string | null;
        ends_at: string | null;
        remaining_days: number | null;
    } | null;
    capacity: {
        included_branches: number;
        included_seats: number;
        purchased_branches: number;
        purchased_seats: number;
        branch_limit: number;
        seat_limit: number;
        used_branches: number;
        used_billable_seats: number;
        available_branch_slots: number;
        available_seat_slots: number;
        available_user_capacity: number;
        owner_is_billable_seat: boolean;
        used_vehicles: number;
        vehicle_capacity: number | null;
        utilized_vehicle_capacity: number;
    };
    recent_payments: {
        id: string;
        purpose: string;
        amount: string;
        currency: string;
        status: string;
        paid_at: string | null;
    }[];
    recent_invoices: {
        id: string;
        invoice_number: string | null;
        status: string;
        amount: string;
        currency: string;
        invoice_date: string | null;
    }[];
    storage: {
        allocated_bytes: number | null;
        used_bytes: number;
        remaining_bytes: number | null;
        counted_bytes: number;
        alert: boolean;
        block: boolean;
        percent_of_allocation: number | null;
        threshold_warning: boolean;
    };
    quotas: {
        id: string;
        quota_type: string;
        included_units: string;
        used_units: string;
        available_units: string;
        period_start: string | null;
        period_end: string | null;
        percent_used: number;
        alert: boolean;
        block: boolean;
    }[];
    scheduled_changes: {
        id: string;
        change_type: string;
        status: string;
        effective_on: string | null;
        remark: string | null;
    }[];
    cancellation: null | {
        subscription_id: string;
        pending: boolean;
        effective_on: string | null;
        remark: string | null;
    };
    credit_summary: {
        ledger_type: string;
        service_key?: string | null;
        balance: string;
        unit: string;
    }[];
    feature_entitlements: {
        code: string;
        name: string;
        status:
            | 'included'
            | 'purchased'
            | 'available'
            | 'suspended'
            | 'expired';
        parent_modules: string[];
    }[];
    usage_cards: {
        key: string;
        label: string;
        used: number | null;
        limit: number | null;
        remaining: number | null;
        unlimited: boolean;
        percent_used: number | null;
        alert: boolean;
        block: boolean;
        upgrade_hint: string;
    }[];
    entitlement_note: string;
    payment_gate_note: string;
    links: {
        dashboard: string;
        purchase: string;
        renew_page: string;
        credits: string;
        payments: string;
        invoices: string;
        cancel: string;
        withdraw_cancel: string;
        checkout: string | null;
        renew: string;
    };
    payment_gateway?: string;
};

export default function SubscriptionOverview({
    company,
    ownerPanelScope: _ownerPanelScope,
    canManage,
    subscription,
    available_modules,
    lifecycle,
    trial_entitlements = null,
    capacity,
    storage,
    quotas,
    scheduled_changes,
    cancellation,
    credit_summary,
    feature_entitlements,
    usage_cards,
    entitlement_note,
    payment_gate_note,
    links,
    catalogue,
    recent_payments,
    recent_invoices,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: { remark?: string; checkout?: string };
    }>().props;

    const modules = (subscription?.items ?? [])
        .map((item) => item.module)
        .filter((module): module is string => Boolean(module));
    const uniqueModules = [...new Set(modules)];
    const [cancellationTarget, setCancellationTarget] =
        useState<SubscriptionCancellationTarget | null>(null);
    const openCancellation = (
        mode: SubscriptionCancellationTarget['mode'],
        url: string,
        pending: NonNullable<Props['cancellation']>,
    ) =>
        setCancellationTarget({
            mode,
            url,
            subscriptionId: pending.subscription_id,
            companyName: company.name,
            tenure: subscription?.tenure ?? null,
            modules: uniqueModules,
            discountedAnnualTotal:
                subscription?.discounted_annual_total ?? null,
            effectiveOn:
                pending.effective_on ??
                subscription?.common_renewal_date ??
                null,
        });

    return (
        <>
            <Head title={`Subscription — ${company.name}`} />
            <OwnerPageHeader
                title={`Subscription — ${company.name}`}
                breadcrumbs={[
                    { label: 'Owner Panel', href: links.dashboard },
                    {
                        label: 'Subscriptions',
                        href: '/management/subscriptions',
                    },
                    { label: company.name },
                ]}
                badges={<WorkspaceStatusBadge status={company.status} />}
                actions={
                    <>
                        <span className="rounded-md border border-border px-2 py-0.5 text-xs">
                            {lifecycle.status.replaceAll('_', ' ')}
                        </span>
                        <Button asChild variant="outline" size="sm">
                            <Link href="/management/subscriptions">
                                Back to Subscriptions
                            </Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link
                                href={`/management/companies/${company.id}/settings`}
                            >
                                View Company
                            </Link>
                        </Button>
                    </>
                }
            >
                {uniqueModules.length > 0 ? (
                    <p className="text-xs text-muted-foreground">
                        Modules:{' '}
                        {uniqueModules
                            .map((module) => module.replaceAll('_', ' '))
                            .join(', ')}
                    </p>
                ) : null}
                {flash?.success ? (
                    <p
                        role="status"
                        className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}
                {errors?.checkout ? (
                    <p className="text-sm text-destructive" role="alert">
                        {errors.checkout}
                    </p>
                ) : null}
                <section className="space-y-2 rounded-xl border border-border bg-card p-3 shadow-xs">
                    <h2 className="text-sm font-semibold">Main actions</h2>
                    <div className="flex flex-wrap gap-2">
                        {canManage ? (
                            <Button asChild size="sm">
                                <Link href={links.purchase}>
                                    {subscription?.status === 'active'
                                        ? 'Add Module / Upgrade'
                                        : 'Subscribe'}
                                </Link>
                            </Button>
                        ) : null}
                        {canManage && links.checkout ? (
                            <Button asChild size="sm" variant="secondary">
                                <Link href={links.checkout}>
                                    Complete Pending Payment
                                </Link>
                            </Button>
                        ) : null}
                        {canManage &&
                        subscription?.status === 'active' &&
                        links.renew_page ? (
                            <Button asChild size="sm" variant="outline">
                                <Link href={links.renew_page}>Renew</Link>
                            </Button>
                        ) : null}
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.invoices}>View Invoices</Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.payments}>Payment History</Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.credits}>Credits & quotas</Link>
                        </Button>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {entitlement_note}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {payment_gate_note}
                    </p>
                    {catalogue ? (
                        <p className="text-xs text-muted-foreground">
                            Active catalogue: {catalogue.name} ({catalogue.code}
                            )
                        </p>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No active catalogue configured.
                        </p>
                    )}
                </section>
                {lifecycle.restriction_reason ? (
                    <p
                        role="status"
                        className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm"
                    >
                        {lifecycle.restriction_reason}
                    </p>
                ) : null}
                <section className="grid gap-3 rounded-xl border border-border bg-card p-3 shadow-xs md:grid-cols-3">
                    <div>
                        <h2 className="text-sm font-semibold">
                            Current subscription
                        </h2>
                        <dl className="mt-2 space-y-1.5 text-sm">
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Status
                                </dt>
                                <dd>{lifecycle.status}</dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Common renewal
                                </dt>
                                <dd>{lifecycle.common_renewal_date || '—'}</dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Remaining period
                                </dt>
                                <dd>
                                    {lifecycle.remaining_period_days == null
                                        ? '—'
                                        : `${lifecycle.remaining_period_days} day(s)`}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    {lifecycle.display_date_label ||
                                        'Lifecycle date'}
                                </dt>
                                <dd>
                                    {lifecycle.display_date
                                        ? formatDisplayDateSmart(
                                              lifecycle.display_date,
                                          )
                                        : '—'}
                                </dd>
                            </div>
                            {trial_entitlements ? (
                                <>
                                    <div className="flex justify-between gap-4">
                                        <dt className="text-muted-foreground">
                                            Trial products
                                        </dt>
                                        <dd>
                                            {trial_entitlements.product_labels
                                                .length > 0
                                                ? trial_entitlements.product_labels.join(
                                                      ', ',
                                                  )
                                                : 'None'}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-4">
                                        <dt className="text-muted-foreground">
                                            Remaining trial days
                                        </dt>
                                        <dd>
                                            {trial_entitlements.remaining_days ==
                                            null
                                                ? '—'
                                                : `${trial_entitlements.remaining_days} day(s)`}
                                        </dd>
                                    </div>
                                </>
                            ) : null}
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Paid through
                                </dt>
                                <dd>{lifecycle.paid_through_date || '—'}</dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Grace ends
                                </dt>
                                <dd>{lifecycle.grace_ends_on || '—'}</dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Cancellation effective
                                </dt>
                                <dd>
                                    {lifecycle.cancellation_effective_on || '—'}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Branch mutations
                                </dt>
                                <dd>
                                    {lifecycle.branch_mutations_allowed
                                        ? 'Allowed'
                                        : 'Blocked'}
                                </dd>
                            </div>
                        </dl>
                    </div>
                    <div>
                        <h2 className="text-sm font-semibold">Capacity</h2>
                        <dl className="mt-2 space-y-1.5 text-sm">
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Branches used / limit
                                </dt>
                                <dd>
                                    {capacity.used_branches} /{' '}
                                    {capacity.branch_limit} (incl{' '}
                                    {capacity.included_branches}+purch{' '}
                                    {capacity.purchased_branches};{' '}
                                    {capacity.available_branch_slots} free)
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Seats used / limit
                                </dt>
                                <dd>
                                    {capacity.used_billable_seats} /{' '}
                                    {capacity.seat_limit} (incl{' '}
                                    {capacity.included_seats}+purch{' '}
                                    {capacity.purchased_seats};{' '}
                                    {capacity.available_seat_slots} free)
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Vehicles
                                </dt>
                                <dd>
                                    {capacity.utilized_vehicle_capacity}
                                    {capacity.vehicle_capacity != null
                                        ? ` / ${capacity.vehicle_capacity}`
                                        : ' used'}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Owner billable
                                </dt>
                                <dd>
                                    {capacity.owner_is_billable_seat
                                        ? 'Yes'
                                        : 'No'}
                                </dd>
                            </div>
                        </dl>
                    </div>
                    <div>
                        <h2 className="text-sm font-semibold">Storage</h2>
                        <dl className="mt-2 space-y-1.5 text-sm">
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Used / allocated
                                </dt>
                                <dd>
                                    {storage.used_bytes}
                                    {storage.allocated_bytes != null
                                        ? ` / ${storage.allocated_bytes}`
                                        : ''}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Remaining
                                </dt>
                                <dd>
                                    {storage.remaining_bytes != null
                                        ? storage.remaining_bytes
                                        : '—'}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    Utilization
                                </dt>
                                <dd>
                                    {storage.percent_of_allocation != null
                                        ? formatPercent(
                                              storage.percent_of_allocation,
                                          )
                                        : '—'}
                                    {storage.threshold_warning
                                        ? ' · warning'
                                        : ''}
                                </dd>
                            </div>
                        </dl>
                    </div>
                </section>
                <section className="space-y-3 rounded-xl border border-border bg-card p-3 shadow-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold">
                            Subscription Usage
                        </h2>
                        {canManage ? (
                            <Button asChild size="sm" variant="outline">
                                <Link href={links.purchase}>
                                    Purchase capacity / credits
                                </Link>
                            </Button>
                        ) : null}
                    </div>
                    {usage_cards.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No metered usage is allocated for this company yet.
                        </p>
                    ) : (
                        <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            {usage_cards.map((card) => {
                                const barWidth = card.unlimited
                                    ? 0
                                    : Math.min(
                                          100,
                                          Math.max(0, card.percent_used ?? 0),
                                      );
                                const tone = card.block
                                    ? 'bg-destructive'
                                    : card.alert
                                      ? 'bg-amber-500'
                                      : 'bg-emerald-600';
                                return (
                                    <li
                                        key={card.key}
                                        className="rounded-lg border border-border/70 p-3 text-sm"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <p className="font-medium">
                                                {card.label}
                                            </p>
                                            {card.block ? (
                                                <span className="text-xs text-destructive">
                                                    Exhausted
                                                </span>
                                            ) : card.alert ? (
                                                <span className="text-xs text-amber-700">
                                                    Approaching limit
                                                </span>
                                            ) : card.unlimited ? (
                                                <span className="text-xs text-muted-foreground">
                                                    Unlimited
                                                </span>
                                            ) : null}
                                        </div>
                                        <p className="mt-1 text-muted-foreground">
                                            {card.used != null
                                                ? `${formatQuantity(card.used)}${
                                                      card.unlimited
                                                          ? ' used'
                                                          : ` / ${formatQuantity(card.limit ?? 0)} used`
                                                  }`
                                                : card.remaining != null
                                                  ? `${formatQuantity(card.remaining)} available`
                                                  : '—'}
                                        </p>
                                        {!card.unlimited &&
                                        card.limit != null ? (
                                            <>
                                                <div className="mt-2 h-2 overflow-hidden rounded-full bg-muted">
                                                    <div
                                                        className={`h-full ${tone}`}
                                                        style={{
                                                            width: `${barWidth}%`,
                                                        }}
                                                    />
                                                </div>
                                                <p className="mt-1 text-xs text-muted-foreground">
                                                    Remaining{' '}
                                                    {formatQuantity(
                                                        card.remaining ?? 0,
                                                    )}
                                                    {card.percent_used != null
                                                        ? ` · Utilization ${formatPercent(card.percent_used)}`
                                                        : ''}
                                                </p>
                                            </>
                                        ) : null}
                                        {canManage &&
                                        (card.block || card.alert) ? (
                                            <Button
                                                asChild
                                                size="sm"
                                                variant="outline"
                                                className="mt-2"
                                            >
                                                <Link href={links.purchase}>
                                                    {card.upgrade_hint}
                                                </Link>
                                            </Button>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {quotas.length > 0 ? (
                        <p className="text-xs text-muted-foreground">
                            Quota periods:{' '}
                            {quotas
                                .map(
                                    (q) =>
                                        `${q.quota_type} ${q.period_start || '—'}→${q.period_end || '—'}`,
                                )
                                .join(' · ')}
                        </p>
                    ) : null}
                </section>
                {feature_entitlements.length > 0 ? (
                    <section className="space-y-3 rounded-xl border border-border bg-card p-3 shadow-xs">
                        <h2 className="text-sm font-semibold">
                            Features &amp; Add-ons
                        </h2>
                        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                            {(
                                [
                                    ['purchased', 'Purchased Add-ons'],
                                    ['available', 'Available Add-ons'],
                                    ['suspended', 'Suspended Add-ons'],
                                    ['expired', 'Expired Add-ons'],
                                ] as const
                            ).map(([status, title]) => {
                                const items = feature_entitlements.filter(
                                    (f) => f.status === status,
                                );
                                return (
                                    <div
                                        key={status}
                                        className="rounded-lg border border-border/70 p-3"
                                    >
                                        <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                            {title}
                                        </h3>
                                        {items.length === 0 ? (
                                            <p className="mt-2 text-sm text-muted-foreground">
                                                None
                                            </p>
                                        ) : (
                                            <ul className="mt-2 space-y-2 text-sm">
                                                {items.map((item) => (
                                                    <li
                                                        key={item.code}
                                                        className="flex items-start justify-between gap-2"
                                                    >
                                                        <span>{item.name}</span>
                                                        {canManage &&
                                                        status ===
                                                            'available' ? (
                                                            <Link
                                                                href={
                                                                    links.purchase
                                                                }
                                                                className="text-xs underline-offset-2 hover:underline"
                                                            >
                                                                Purchase
                                                            </Link>
                                                        ) : null}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                ) : null}
                {scheduled_changes.length > 0 ? (
                    <section className="space-y-3 rounded-xl border border-border p-4">
                        <h2 className="font-semibold">Scheduled changes</h2>
                        <ul className="space-y-2 text-sm">
                            {scheduled_changes.map((change) => (
                                <li
                                    key={change.id}
                                    className="flex flex-wrap justify-between gap-2 border-b border-border/60 py-2"
                                >
                                    <span>
                                        {change.change_type} ({change.status})
                                    </span>
                                    <span className="text-muted-foreground">
                                        Effective {change.effective_on || '—'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}
                {subscription ? (
                    <section className="grid gap-4 rounded-xl border border-border p-4 lg:grid-cols-2">
                        <div>
                            <h2 className="font-semibold">
                                Current contract snapshot
                            </h2>
                            <dl className="mt-3 space-y-2 text-sm">
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        Status
                                    </dt>
                                    <dd>{subscription.status}</dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        Tenure
                                    </dt>
                                    <dd>{subscription.tenure}</dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        Activated
                                    </dt>
                                    <dd>{subscription.activated_at || '—'}</dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        Common renewal
                                    </dt>
                                    <dd>
                                        {subscription.common_renewal_date ||
                                            '—'}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        Renewal reference
                                    </dt>
                                    <dd>
                                        {formatAmount(
                                            subscription.discounted_annual_total,
                                        )}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        List annual
                                    </dt>
                                    <dd>
                                        {formatAmount(
                                            subscription.list_annual_total,
                                        )}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        Discounted annual
                                    </dt>
                                    <dd>
                                        {formatAmount(
                                            subscription.discounted_annual_total,
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                        <div>
                            <h2 className="font-semibold">Modules / items</h2>
                            <ul className="mt-3 space-y-2 text-sm">
                                {subscription.items.map((item, index) => (
                                    <li
                                        key={`${item.name}-${index}`}
                                        className="flex justify-between gap-3 border-b border-border/60 py-2"
                                    >
                                        <span>
                                            {item.name}
                                            {item.module
                                                ? ` (${item.module})`
                                                : ''}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {item.capacity_units_snapshot ??
                                                '—'}{' '}
                                            capacity
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </section>
                ) : (
                    <ShellEmptyState
                        title="No active paid subscription yet"
                        description="Select modules, optional add-ons, and a billing period on the simplified Purchase screen."
                        action={
                            <Button asChild>
                                <Link href={links.purchase}>Subscribe Now</Link>
                            </Button>
                        }
                    />
                )}
                {canManage && cancellation ? (
                    <section className="space-y-3 rounded-xl border border-border p-4">
                        <h2 className="font-semibold">Cancellation</h2>
                        {cancellation.pending ? (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    Pending cancellation effective{' '}
                                    {cancellation.effective_on || '—'}.
                                    {cancellation.remark
                                        ? ` Remark: ${cancellation.remark}`
                                        : ''}
                                </p>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() =>
                                        openCancellation(
                                            'withdraw',
                                            links.withdraw_cancel,
                                            cancellation,
                                        )
                                    }
                                >
                                    Withdraw cancellation
                                </Button>
                            </>
                        ) : subscription?.status === 'active' ? (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    openCancellation(
                                        'schedule',
                                        links.cancel,
                                        cancellation,
                                    )
                                }
                            >
                                Schedule cancellation
                            </Button>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                Cancellation is available for active
                                subscriptions only.
                            </p>
                        )}
                        {errors?.remark ? (
                            <p
                                className="text-sm text-destructive"
                                role="alert"
                            >
                                {errors.remark}
                            </p>
                        ) : null}
                    </section>
                ) : null}
                <section className="space-y-2 rounded-xl border border-border bg-card p-3 shadow-xs">
                    <h2 className="text-sm font-semibold">
                        Available additional modules
                    </h2>
                    {available_modules.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No additional catalogue modules available to add.
                        </p>
                    ) : (
                        <ul className="grid gap-2 sm:grid-cols-2">
                            {available_modules.map((module) => (
                                <li
                                    key={module.module}
                                    className="flex justify-between gap-3 rounded-lg border border-border/70 p-3 text-sm"
                                >
                                    <span>
                                        {module.name}{' '}
                                        <span className="text-muted-foreground">
                                            ({module.module})
                                        </span>
                                    </span>
                                    <span className="text-muted-foreground">
                                        {formatAmount(module.annual_price)}
                                        /yr
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                    {canManage ? (
                        <Button asChild size="sm" variant="outline">
                            <Link href={links.purchase}>
                                Purchase additional module
                            </Link>
                        </Button>
                    ) : null}
                </section>
                <section className="grid gap-3 rounded-xl border border-border bg-card p-3 shadow-xs lg:grid-cols-2">
                    <div>
                        <h2 className="text-sm font-semibold">
                            Recent payments
                        </h2>
                        {recent_payments.length === 0 ? (
                            <p className="mt-2 text-sm text-muted-foreground">
                                No verified payments yet.
                            </p>
                        ) : (
                            <ul className="mt-2 space-y-2 text-sm">
                                {recent_payments.map((payment) => (
                                    <li
                                        key={payment.id}
                                        className="flex justify-between gap-3 border-b border-border/60 py-2"
                                    >
                                        <span>
                                            {payment.purpose.replaceAll(
                                                '_',
                                                ' ',
                                            )}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {formatAmount(payment.amount)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Button
                            asChild
                            size="sm"
                            variant="outline"
                            className="mt-2"
                        >
                            <Link href={links.payments}>
                                Full payment history
                            </Link>
                        </Button>
                    </div>
                    <div>
                        <h2 className="text-sm font-semibold">
                            Recent subscription invoices
                        </h2>
                        {recent_invoices.length === 0 ? (
                            <p className="mt-2 text-sm text-muted-foreground">
                                No subscription invoices yet.
                            </p>
                        ) : (
                            <ul className="mt-2 space-y-2 text-sm">
                                {recent_invoices.map((invoice) => (
                                    <li
                                        key={invoice.id}
                                        className="flex justify-between gap-3 border-b border-border/60 py-2"
                                    >
                                        <span>
                                            {invoice.invoice_number ||
                                                invoice.id.slice(0, 8)}{' '}
                                            · {invoice.status}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {formatAmount(invoice.amount)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Button
                            asChild
                            size="sm"
                            variant="outline"
                            className="mt-2"
                        >
                            <Link href={links.invoices}>All invoices</Link>
                        </Button>
                    </div>
                </section>
                <section className="space-y-3">
                    <h2 className="font-semibold">
                        Credit balances (non-cash)
                    </h2>
                    {credit_summary.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No credit ledgers yet.
                        </p>
                    ) : (
                        <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            {credit_summary.map((ledger) => (
                                <li
                                    key={`${ledger.ledger_type}-${ledger.unit}`}
                                    className="rounded-lg border border-border bg-card p-2.5 shadow-xs"
                                >
                                    <p className="text-sm text-muted-foreground">
                                        {ledger.unit}
                                    </p>
                                    <p className="text-xl font-semibold">
                                        {formatQuantity(ledger.balance)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </OwnerPageHeader>

            <SubscriptionCancellationDialog
                target={cancellationTarget}
                onClose={() => setCancellationTarget(null)}
            />
        </>
    );
}
