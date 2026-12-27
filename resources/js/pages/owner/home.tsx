import { Head, Link } from '@inertiajs/react';
import {
    DashboardFilterBar,
    type DashboardFilters,
} from '@/components/dashboard/dashboard-filter-bar';
import {
    DashboardInsightsPanel,
    type DashboardInsightsView,
} from '@/components/dashboard/dashboard-insights-panel';
import {
    OwnerQuickBranchAccess,
    type OwnerBranchAccessGroup,
} from '@/components/dashboard/owner-quick-branch-access';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';

type Insights = DashboardInsightsView & {
    filters: DashboardFilters;
    products: string[];
    branch_access: OwnerBranchAccessGroup[];
};

type Props = {
    owner_name: string;
    insights: Insights;
    filterOptions: {
        companies: Array<{ id: string; name: string }>;
        branches: Array<{ id: string; company_id: string; name: string }>;
    };
    links: {
        companies: string;
        create_company: string;
    };
};

export default function OwnerHome({
    owner_name: _ownerName,
    insights,
    filterOptions,
    links,
}: Props) {
    return (
        <>
            <Head title="Owner · Dashboard" />
            <PageShell
                title="Dashboard"
                chrome="compact"
                compact
                actions={
                    <>
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.companies}>Companies</Link>
                        </Button>
                        <Button asChild size="sm">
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
                <OwnerQuickBranchAccess groups={insights.branch_access ?? []} />

                <DashboardFilterBar
                    filters={insights.filters}
                    products={insights.products ?? []}
                    companies={filterOptions.companies}
                    branches={filterOptions.branches}
                    owner
                />

                <DashboardInsightsPanel insights={insights} showMoney />
            </PageShell>
        </>
    );
}
