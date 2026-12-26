import { Head, Link } from '@inertiajs/react';
import {
    Building2,
    CreditCard,
    GitBranch,
    Plus,
    Settings,
    TriangleAlert,
    Users,
} from 'lucide-react';
import {
    DashboardPeriodFilter,
    type DashboardPeriod,
} from '@/components/dashboard/dashboard-period-filter';
import { DashboardTrendChart } from '@/components/dashboard/dashboard-trend-chart';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { WorkspaceContextAction } from '@/components/workspace-context-action';
import { Button } from '@/components/ui/button';
import { MetricCard } from '@/components/ui/metric-card';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatLifecycleDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type CompanyCard = {
    id: string;
    name: string;
    status: string;
    subscription_status: string;
    display_date_label: string | null;
    display_date: string | null;
    branch_count: number;
    can_manage: boolean;
    urls: {
        context: string;
        settings: string;
        branches: string;
        subscription: string;
        create_branch: string | null;
    };
};

type AttentionItem = {
    tone: string;
    title: string;
    detail: string;
    href: string | null;
};

type Insights = {
    period: DashboardPeriod;
    overview: { active_users: number; upcoming_renewals: number };
    performance: {
        bilties: number;
        booked_freight: string;
        invoiced_revenue: string;
        collected: string;
        freight_expenses: string;
        gross_profit: string;
        outstanding_receivables: string;
        outstanding_payables: string;
        pending_invoices: number;
        active_trips: number;
        pending_deliveries: number;
    };
    companies: Array<{
        id: string;
        name: string;
        bilties: number;
        booked_freight: string;
        invoiced_revenue: string;
        outstanding_receivables: string;
        pending_invoices: number;
        branches_href: string;
    }>;
    trend: Array<{ month: string; bilties: number; invoiced: string }>;
};

type Props = {
    owner_name: string;
    totals: {
        companies: number;
        active_companies: number;
        branches: number;
        active_subscriptions: number;
        trial_or_attention: number;
    };
    companies: CompanyCard[];
    attention: AttentionItem[];
    insights: Insights;
    links: {
        companies: string;
        branches: string;
        users: string;
        subscriptions: string;
        audit: string;
        create_company: string;
    };
};

export default function OwnerHome({
    owner_name,
    totals,
    companies,
    attention,
    insights,
    links,
}: Props) {
    const hour = new Date().getHours();
    const greeting =
        hour < 12
            ? 'Good morning'
            : hour < 18
              ? 'Good afternoon'
              : 'Good evening';

    return (
        <>
            <Head title="Owner · Dashboard" />
            <OwnerPageHeader
                title={`${greeting}, ${owner_name}`}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href={links.companies}>All companies</Link>
                        </Button>
                        <Button asChild>
                            <Link
                                href={links.create_company}
                                aria-label="Create a new company"
                            >
                                Create company
                            </Link>
                        </Button>
                    </>
                }
            >
                <section
                    aria-label="Summary"
                    className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"
                >
                    <MetricCard
                        label="Companies"
                        value={totals.companies}
                        hint={`${totals.active_companies} active`}
                        icon={Building2}
                        tone="blue"
                    />
                    <MetricCard
                        label="Branches"
                        value={totals.branches}
                        icon={GitBranch}
                        tone="green"
                    />
                    <MetricCard
                        label="Active subscriptions"
                        value={totals.active_subscriptions}
                        icon={CreditCard}
                        tone="green"
                    />
                    <MetricCard
                        label="Needs attention"
                        value={totals.trial_or_attention}
                        icon={TriangleAlert}
                        tone={
                            totals.trial_or_attention > 0 ? 'amber' : 'neutral'
                        }
                    />
                </section>

                <DashboardPeriodFilter period={insights.period} />

                <section
                    aria-label="Business overview"
                    className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"
                >
                    <MetricCard
                        label="Active users"
                        value={insights.overview.active_users}
                        icon={Users}
                        tone="blue"
                    />
                    <MetricCard
                        label="Upcoming renewals"
                        value={insights.overview.upcoming_renewals}
                        icon={CreditCard}
                        tone="amber"
                    />
                    <MetricCard
                        label="Bilties"
                        value={insights.performance.bilties}
                        tone="blue"
                    />
                    <MetricCard
                        label="Invoiced revenue"
                        value={formatAmount(
                            insights.performance.invoiced_revenue,
                        )}
                        tone="green"
                    />
                    <MetricCard
                        label="Freight expenses"
                        value={formatAmount(
                            insights.performance.freight_expenses,
                        )}
                        tone="amber"
                    />
                    <MetricCard
                        label="Gross profit"
                        value={formatAmount(insights.performance.gross_profit)}
                        tone="green"
                    />
                    <MetricCard
                        label="Receivables"
                        value={formatAmount(
                            insights.performance.outstanding_receivables,
                        )}
                        tone="amber"
                    />
                    <MetricCard
                        label="Payables"
                        value={formatAmount(
                            insights.performance.outstanding_payables,
                        )}
                        tone="amber"
                    />
                    <MetricCard
                        label="Pending invoices"
                        value={insights.performance.pending_invoices}
                        tone="amber"
                    />
                    <MetricCard
                        label="Active trips"
                        value={insights.performance.active_trips}
                        tone="blue"
                    />
                    <MetricCard
                        label="Pending deliveries"
                        value={insights.performance.pending_deliveries}
                        tone="amber"
                    />
                    <MetricCard
                        label="Collected"
                        value={formatAmount(insights.performance.collected)}
                        tone="blue"
                    />
                </section>

                <section aria-label="Company performance" className="space-y-2">
                    <h2 className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                        Company-wise performance
                    </h2>
                    <div className="overflow-x-auto rounded-xl border border-border">
                        <table className="min-w-full text-sm">
                            <thead className="bg-muted/40 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2">Company</th>
                                    <th className="px-3 py-2">Bilties</th>
                                    <th className="px-3 py-2">Invoiced</th>
                                    <th className="px-3 py-2">Receivables</th>
                                    <th className="px-3 py-2">
                                        Pending invoices
                                    </th>
                                    <th className="px-3 py-2">Branches</th>
                                </tr>
                            </thead>
                            <tbody>
                                {insights.companies.length === 0 ? (
                                    <tr>
                                        <td
                                            className="px-3 py-4 text-muted-foreground"
                                            colSpan={6}
                                        >
                                            No companies yet.
                                        </td>
                                    </tr>
                                ) : (
                                    insights.companies.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-t border-border"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {row.name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.bilties}
                                            </td>
                                            <td className="px-3 py-2">
                                                {formatAmount(
                                                    row.invoiced_revenue,
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {formatAmount(
                                                    row.outstanding_receivables,
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.pending_invoices}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Link
                                                    href={row.branches_href}
                                                    className="text-[#2D8CFF] hover:underline"
                                                >
                                                    Enter branch
                                                </Link>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </section>

                <section aria-label="Monthly trend" className="space-y-2">
                    <h2 className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                        Monthly trend
                    </h2>
                    <DashboardTrendChart points={insights.trend} />
                </section>

                <div className="grid gap-4 xl:grid-cols-5">
                    <section
                        aria-label="Company quick access"
                        className="space-y-4 xl:col-span-3"
                    >
                        <div className="flex items-center justify-between gap-3">
                            <h2 className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                Company register
                            </h2>
                            <Button asChild variant="link" size="sm">
                                <Link href={links.companies}>Manage all</Link>
                            </Button>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {companies.map((company) => (
                                <div
                                    key={company.id}
                                    className="rounded-xl border border-border bg-card p-4 shadow-xs"
                                >
                                    <div className="min-w-0 space-y-1">
                                        <p className="truncate font-semibold">
                                            {company.name}
                                        </p>
                                        <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                            <WorkspaceStatusBadge
                                                status={company.status}
                                            />
                                            <span className="capitalize">
                                                {company.subscription_status.replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            </span>
                                            <span>
                                                {formatLifecycleDisplayDate(
                                                    company.display_date_label,
                                                    company.display_date,
                                                )}
                                            </span>
                                            <span>
                                                {company.branch_count} branch
                                                {company.branch_count === 1
                                                    ? ''
                                                    : 'es'}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="mt-4 flex flex-wrap gap-2">
                                        <WorkspaceContextAction
                                            contextUrl={company.urls.context}
                                            redirect={company.urls.settings}
                                            icon={Settings}
                                            label="Manage company"
                                            variant="info"
                                            disabled={!company.can_manage}
                                        />
                                        {company.urls.create_branch ? (
                                            <Button
                                                asChild
                                                size="sm"
                                                className="gap-1.5 bg-[#2FB36F] text-white hover:bg-[#279960]"
                                            >
                                                <Link
                                                    href={
                                                        company.urls
                                                            .create_branch
                                                    }
                                                >
                                                    <Plus
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                    Create branch
                                                </Link>
                                            </Button>
                                        ) : null}
                                        <WorkspaceContextAction
                                            contextUrl={company.urls.context}
                                            redirect={company.urls.branches}
                                            icon={GitBranch}
                                            label="Branches"
                                            variant="outline"
                                        />
                                        <WorkspaceContextAction
                                            contextUrl={company.urls.context}
                                            redirect={company.urls.subscription}
                                            icon={CreditCard}
                                            label="Subscription"
                                            variant="outline"
                                        />
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>

                    <section
                        aria-label="Attention"
                        className="space-y-4 xl:col-span-2"
                    >
                        <div className="flex items-center justify-between gap-3">
                            <h2 className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                Subscription alerts
                            </h2>
                            <Button asChild variant="link" size="sm">
                                <Link href={links.subscriptions}>
                                    Subscriptions
                                </Link>
                            </Button>
                        </div>
                        <div className="rounded-xl border border-border bg-card shadow-xs">
                            {attention.length === 0 ? (
                                <p className="p-4 text-sm text-muted-foreground">
                                    No subscription or lifecycle items need
                                    attention right now.
                                </p>
                            ) : (
                                <ul className="divide-y divide-border">
                                    {attention.map((item, index) => (
                                        <li
                                            key={`${item.title}-${index}`}
                                            className="space-y-1 p-4"
                                        >
                                            <p className="text-sm font-medium">
                                                {item.title}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {item.detail}
                                            </p>
                                            {item.href ? (
                                                <Button
                                                    asChild
                                                    variant="link"
                                                    size="sm"
                                                    className="h-auto p-0 text-xs"
                                                >
                                                    <Link href={item.href}>
                                                        Review
                                                    </Link>
                                                </Button>
                                            ) : null}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.users}>
                                    <Users className="size-4" />
                                    Users
                                </Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.branches}>Branches</Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={links.audit}>Audit</Link>
                            </Button>
                        </div>
                    </section>
                </div>
            </OwnerPageHeader>
        </>
    );
}
