import { Head, Link, router } from '@inertiajs/react';
import {
    Building2,
    CreditCard,
    GitBranch,
    Plus,
    Settings,
    TriangleAlert,
    Users,
} from 'lucide-react';
import { formatInrCompact } from '@/components/charts/dashboard-charts';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { WorkspaceContextAction } from '@/components/workspace-context-action';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { MetricCard } from '@/components/ui/metric-card';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type CompanyCard = {
    id: string;
    name: string;
    status: string;
    subscription_status: string;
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

type PortfolioBranch = {
    id: string;
    name: string;
    is_active: boolean;
    lrs_in_period: number;
    customer_outstanding: string;
    enter_url: string | null;
};

type PortfolioCompany = {
    id: string;
    name: string;
    status: string;
    subscription_status: string;
    modules: string[];
    capacity: {
        branches_used: number;
        branches_limit: number | null;
        seats_used: number;
        seats_limit: number | null;
    } | null;
    metrics: {
        lrs_in_period: number;
        ownfleet_trips: number | null;
        broker_hires: number | null;
        partload_challans: number | null;
        customer_outstanding: string;
    };
    branches: PortfolioBranch[];
};

type Props = {
    owner_name: string;
    period_label?: string;
    totals: {
        companies: number;
        active_companies: number;
        branches: number;
        active_subscriptions: number;
        trial_or_attention: number;
    };
    companies: CompanyCard[];
    portfolio?: PortfolioCompany[];
    attention: AttentionItem[];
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
    period_label = 'This Month',
    totals,
    companies,
    portfolio = [],
    attention,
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

                {portfolio.length > 0 && (totals.companies > 1 || totals.branches > 1) ? (
                    <section
                        aria-label="Company & branch overview"
                        className="space-y-3"
                    >
                        <h2 className="text-[15px] font-semibold text-foreground">
                            Business &amp; Branch Comparison ({period_label})
                        </h2>
                        <div className="overflow-x-auto rounded-lg border border-border bg-card">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border bg-muted/40 text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">Company</th>
                                        <th className="px-3 py-2 font-medium">Modules</th>
                                        <th className="px-3 py-2 font-medium">Capacity</th>
                                        <th className="px-3 py-2 text-right font-medium">Bilties</th>
                                        <th className="px-3 py-2 text-right font-medium">Outstanding</th>
                                        <th className="px-3 py-2 font-medium">Branches</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border tabular-nums">
                                    {portfolio.map((item) => (
                                        <tr key={item.id} className="hover:bg-muted/20">
                                            <td className="px-3 py-2.5 font-medium text-foreground">
                                                {item.name}
                                            </td>
                                            <td className="px-3 py-2.5">
                                                <div className="flex flex-wrap gap-1">
                                                    {item.modules.map((mod) => (
                                                        <Badge key={mod} variant="secondary" className="capitalize">
                                                            {mod}
                                                        </Badge>
                                                    ))}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2.5 text-muted-foreground">
                                                {item.capacity ? (
                                                    <span>
                                                        {item.capacity.branches_used}
                                                        {item.capacity.branches_limit !== null ? `/${item.capacity.branches_limit}` : ''} br ·{' '}
                                                        {item.capacity.seats_used}
                                                        {item.capacity.seats_limit !== null ? `/${item.capacity.seats_limit}` : ''} seats
                                                    </span>
                                                ) : (
                                                    '—'
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-medium text-foreground">
                                                {item.metrics.lrs_in_period}
                                            </td>
                                            <td className="px-3 py-2.5 text-right font-medium text-foreground">
                                                {formatInrCompact(item.metrics.customer_outstanding)}
                                            </td>
                                            <td className="px-3 py-2.5">
                                                <div className="flex flex-wrap gap-1.5">
                                                    {item.branches.map((br) =>
                                                        br.enter_url ? (
                                                            <Button
                                                                key={br.id}
                                                                type="button"
                                                                size="sm"
                                                                variant="outline"
                                                                className="h-6 px-2 text-[11px]"
                                                                onClick={() => {
                                                                    router.post(br.enter_url!);
                                                                }}
                                                            >
                                                                {br.name} ({br.lrs_in_period})
                                                            </Button>
                                                        ) : null,
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                ) : null}
            </OwnerPageHeader>
        </>
    );
}
