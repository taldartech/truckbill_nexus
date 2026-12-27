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
    broker: { entitled: boolean } | null;
    ownFleet: { entitled: boolean } | null;
    partload: { entitled: boolean } | null;
};

type BranchDashboardProps = {
    branch: { id: string; name: string; status: string };
    insights: Insights;
    dashboardDescription?: string;
    links: {
        settings: string;
        create_bilty?: string | null;
    };
};

export default function BranchDashboard({
    branch,
    insights,
    dashboardDescription,
    links,
}: BranchDashboardProps) {
    const products = [
        insights.broker?.entitled ? 'broker' : null,
        insights.ownFleet?.entitled ? 'ownfleet' : null,
        insights.partload?.entitled ? 'partload' : null,
    ].filter((product): product is string => product !== null);

    return (
        <>
            <Head title="Dashboard" />
            {branch.status === 'Deactivated' ? (
                <p
                    role="status"
                    className="rounded-xl border border-border bg-muted/40 px-4 py-3 text-sm"
                >
                    This branch is deactivated. Existing work can be completed,
                    cancelled, or deleted. New bilties cannot be created until
                    the branch is reactivated.
                </p>
            ) : null}
            <PageShell
                title="Dashboard"
                description={
                    dashboardDescription ??
                    `${branch.name} business performance`
                }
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
