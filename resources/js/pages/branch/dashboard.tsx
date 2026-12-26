import { Head, Link } from '@inertiajs/react';
import {
    ArrowRightLeft,
    Fuel,
    LayoutGrid,
    Settings,
    Truck,
    Wallet,
} from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import { PageShell } from '@/components/page-shell';
import ShellEmptyState from '@/components/shell-empty-state';
import { Button } from '@/components/ui/button';
import { MetricCard } from '@/components/ui/metric-card';
import type { WorkspaceBranch } from '@/types/workspace';

type ModuleShortcut = {
    key: string;
    label: string;
    href: string;
    description?: string;
};

type OwnFleetOverview = {
    entitled: boolean;
    can_view_trips: boolean;
    metrics: {
        own_vehicles: number;
        available_vehicles: number;
        vehicles_on_trip: number;
        trips_pending: number;
        trips_in_progress: number;
        trips_completed: number;
        expenses_recorded: number;
    };
    links: {
        bilty_register: string | null;
        create_bilty: string | null;
        own_vehicles?: string | null;
        pending_bilties?: string | null;
        in_progress_bilties?: string | null;
        expenses?: string | null;
    };
};

type BrokerOverview = {
    entitled: boolean;
    can_view_hires: boolean;
    can_view_vouchers?: boolean;
    metrics: {
        bilty_awaiting_hire: number | null;
        open_hires: number | null;
    };
    links: {
        bilty_register: string | null;
        awaiting_hire?: string | null;
        open_hires?: string | null;
        lorry_hires: string | null;
        vouchers: string | null;
    };
};

type BranchDashboardProps = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    isOwner: boolean;
    modules: ModuleShortcut[];
    ownFleet?: OwnFleetOverview | null;
    broker?: BrokerOverview | null;
    siblingBranches: WorkspaceBranch[];
    dashboardDescription?: string;
    links: {
        dashboard: string;
        settings: string;
        owner_panel: string | null;
        select_branch: string | null;
        bilty_register?: string;
        create_bilty?: string;
    };
};

export default function BranchDashboard({
    branch,
    modules,
    ownFleet = null,
    broker = null,
    dashboardDescription,
    links,
}: BranchDashboardProps) {
    const hasOperationalSections =
        Boolean(ownFleet?.entitled) ||
        Boolean(
            broker?.entitled &&
            (broker.can_view_hires ||
                broker.can_view_vouchers ||
                broker.links.lorry_hires ||
                broker.links.vouchers),
        );

    return (
        <>
            <Head title="Operations" />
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
                    `${branch.name} — what needs attention in this branch.`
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
                        {links.select_branch ? (
                            <Button asChild size="sm" variant="secondary">
                                <Link href={links.select_branch}>
                                    <ArrowRightLeft className="size-4" />
                                    Switch branch
                                </Link>
                            </Button>
                        ) : null}
                    </>
                }
            >
                {ownFleet?.entitled ? (
                    <section className="mb-4 space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-sm font-semibold text-foreground">
                                OwnFleet — attention
                            </h2>
                            {ownFleet.links.bilty_register ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={ownFleet.links.bilty_register}>
                                        Own Bilty Register
                                    </Link>
                                </Button>
                            ) : null}
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <MetricCard
                                label="Own vehicles"
                                value={ownFleet.metrics.own_vehicles}
                                hint={`${ownFleet.metrics.available_vehicles} available · ${ownFleet.metrics.vehicles_on_trip} on trip`}
                                icon={Truck}
                                tone="green"
                                href={
                                    ownFleet.links.own_vehicles ??
                                    ownFleet.links.bilty_register ??
                                    undefined
                                }
                            />
                            <MetricCard
                                label="Pending Own Bilties"
                                value={ownFleet.metrics.trips_pending}
                                hint="Awaiting dispatch"
                                icon={LayoutGrid}
                                tone="blue"
                                href={
                                    ownFleet.links.pending_bilties ?? undefined
                                }
                            />
                            <MetricCard
                                label="In Progress"
                                value={ownFleet.metrics.trips_in_progress}
                                hint={`${ownFleet.metrics.trips_completed} completed`}
                                icon={Truck}
                                tone="amber"
                                href={
                                    ownFleet.links.in_progress_bilties ??
                                    undefined
                                }
                            />
                            <MetricCard
                                label="Trip expenses"
                                value={ownFleet.metrics.expenses_recorded}
                                hint="Open in-progress Own Bilties to manage expenses"
                                icon={Fuel}
                                tone="amber"
                                href={ownFleet.links.expenses ?? undefined}
                            />
                        </div>
                    </section>
                ) : null}

                {broker?.entitled &&
                (broker.can_view_hires ||
                    broker.can_view_vouchers ||
                    broker.links.lorry_hires ||
                    broker.links.vouchers) ? (
                    <section className="mb-4 space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-sm font-semibold text-foreground">
                                Broker — attention
                            </h2>
                            <div className="flex flex-wrap gap-2">
                                {broker.links.bilty_register ? (
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={broker.links.bilty_register}
                                        >
                                            Market Bilty Register
                                        </Link>
                                    </Button>
                                ) : null}
                                {broker.links.vouchers ? (
                                    <Button asChild size="sm" variant="outline">
                                        <Link href={broker.links.vouchers}>
                                            Voucher Payments
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>
                        </div>
                        {broker.can_view_hires ? (
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <MetricCard
                                    label="Bilty awaiting Hire"
                                    value={
                                        broker.metrics.bilty_awaiting_hire ?? 0
                                    }
                                    hint="Market Bilties without Lorry Hire"
                                    icon={Truck}
                                    tone="blue"
                                    href={
                                        broker.links.awaiting_hire ??
                                        broker.links.bilty_register ??
                                        undefined
                                    }
                                />
                                <MetricCard
                                    label="Open Lorry Hires"
                                    value={broker.metrics.open_hires ?? 0}
                                    hint="Pending or active transporter obligations"
                                    icon={Wallet}
                                    tone="green"
                                    href={
                                        broker.links.open_hires ??
                                        broker.links.lorry_hires ??
                                        undefined
                                    }
                                />
                            </div>
                        ) : null}
                    </section>
                ) : null}

                {!hasOperationalSections ? (
                    <ShellEmptyState
                        title="Ready for operations"
                        description="Use Create Bilty or open modules from the sidebar. Select an Own Vehicle for OwnFleet or a Market Vehicle for Broker."
                    />
                ) : modules.length === 0 ? null : (
                    <p className="text-sm text-muted-foreground">
                        Tip: press{' '}
                        <kbd className="rounded border border-border bg-muted px-1.5 py-0.5 text-xs">
                            Ctrl
                        </kbd>
                        /
                        <kbd className="rounded border border-border bg-muted px-1.5 py-0.5 text-xs">
                            ⌘
                        </kbd>
                        +
                        <kbd className="rounded border border-border bg-muted px-1.5 py-0.5 text-xs">
                            K
                        </kbd>{' '}
                        to jump to any authorized workspace without hunting the
                        sidebar.
                    </p>
                )}
            </PageShell>
        </>
    );
}
