import { Head } from '@inertiajs/react';
import { Settings, Truck } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    DashboardFilterBar,
    type DashboardFilters,
} from '@/components/dashboard/dashboard-filter-bar';
import {
    DashboardInsightsPanel,
    type DashboardInsightsView,
} from '@/components/dashboard/dashboard-insights-panel';
import { PageShell } from '@/components/page-shell';

type Insights = DashboardInsightsView & {
    filters: DashboardFilters;
    can_view_freight: boolean;
    products?: string[];
};

type BranchDashboardProps = {
    branch: { id: string; name: string; status: string };
    insights: Insights;
    links: {
        settings: string;
        create_bilty?: string | null;
    };
};

export default function BranchDashboard({
    branch,
    insights,
    links,
}: BranchDashboardProps) {
    const products = insights.products ?? [];

    return (
        <>
            <Head title="Dashboard" />
            {branch.status === 'Deactivated' ? (
                <p
                    role="status"
                    className="rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                >
                    This branch is deactivated. Existing work can be completed,
                    cancelled, or deleted. New bilties cannot be created until
                    the branch is reactivated.
                </p>
            ) : null}
            <PageShell
                title="Dashboard"
                chrome="compact"
                compact
                actions={
                    <>
                        {links.create_bilty ? (
                            <AppIconAction
                                icon={Truck}
                                label="Create Bilty"
                                href={links.create_bilty}
                                variant="default"
                                size="default"
                                className="gap-2 px-3"
                            >
                                <span className="text-sm font-medium">
                                    Create Bilty
                                </span>
                            </AppIconAction>
                        ) : null}
                        <AppIconAction
                            icon={Settings}
                            label="Branch settings"
                            href={links.settings}
                            variant="outline"
                            size="default"
                            className="gap-2 px-3"
                        >
                            <span className="text-sm font-medium">
                                Settings
                            </span>
                        </AppIconAction>
                    </>
                }
            >
                <DashboardFilterBar
                    filters={insights.filters}
                    products={products}
                />

                <DashboardInsightsPanel
                    insights={insights}
                    showMoney={insights.can_view_freight}
                />
            </PageShell>
        </>
    );
}
