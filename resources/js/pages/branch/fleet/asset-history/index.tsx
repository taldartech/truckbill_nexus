import { Head, Link, router } from '@inertiajs/react';
import { ExternalLink, History } from 'lucide-react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type TimelineRow = {
    id: string;
    category: string;
    title: string;
    description: string;
    event_date: string;
    odometer_km: string | null;
    amount: string | null;
    url: string | null;
};

type Props = {
    vehicles: Array<{
        id: string;
        label: string;
        registration_number: string;
    }>;
    selected_vehicle: {
        id: string;
        registration_number: string;
        make: string | null;
        model: string | null;
        is_active: boolean;
        show_url: string;
    } | null;
    workspace: {
        overview: {
            operational_status_label: string;
            current_odometer_km: string | null;
            tyre_summary: {
                total_slots: number;
                installed_count: number;
                vacant_count: number;
            };
            battery_summary?: {
                configured_slots: number;
                installed_count: number;
            };
            upcoming_document: {
                type_name: string;
                expiry_date: string | null;
                status_label: string;
            } | null;
            tyre_lifecycle_total: string | null;
        };
        timeline: TimelineRow[];
        may_see_amounts: boolean;
    } | null;
    index_url: string;
};

export default function FleetAssetHistoryIndex({
    vehicles,
    selected_vehicle,
    workspace,
    index_url,
}: Props) {
    return (
        <>
            <Head title="Vehicle Asset History" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Vehicle Asset Lifecycle History"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                aria-label="Select vehicle"
                                className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                value={selected_vehicle?.id ?? ''}
                                onChange={(e) =>
                                    router.get(
                                        index_url,
                                        { vehicle_id: e.target.value },
                                        { preserveState: false },
                                    )
                                }
                            >
                                {vehicles.length === 0 ? (
                                    <option value="">No Own Vehicles</option>
                                ) : null}
                                {vehicles.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.registration_number}
                                    </option>
                                ))}
                            </select>
                            {selected_vehicle ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={selected_vehicle.show_url}>
                                        <ExternalLink className="mr-1.5 size-3.5" />
                                        Open Vehicle Workspace
                                    </Link>
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    {selected_vehicle && workspace ? (
                        <div className="space-y-4">
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Operational Status
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {
                                            workspace.overview
                                                .operational_status_label
                                        }
                                    </p>
                                </div>
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Current Odometer
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {workspace.overview.current_odometer_km
                                            ? `${workspace.overview.current_odometer_km} km`
                                            : 'Not recorded'}
                                    </p>
                                </div>
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Installed Tyres
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {
                                            workspace.overview.tyre_summary
                                                .installed_count
                                        }{' '}
                                        /{' '}
                                        {
                                            workspace.overview.tyre_summary
                                                .total_slots
                                        }{' '}
                                        positions
                                    </p>
                                    {workspace.overview.battery_summary ? (
                                        <p className="text-xs text-muted-foreground">
                                            Batteries:{' '}
                                            {
                                                workspace.overview
                                                    .battery_summary
                                                    .installed_count
                                            }
                                            /
                                            {
                                                workspace.overview
                                                    .battery_summary
                                                    .configured_slots
                                            }
                                        </p>
                                    ) : null}
                                </div>
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Next Document Expiry
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {workspace.overview.upcoming_document
                                            ? `${workspace.overview.upcoming_document.type_name} (${workspace.overview.upcoming_document.expiry_date ?? 'N/A'})`
                                            : 'No expiry alerts'}
                                    </p>
                                </div>
                            </div>

                            <div className="overflow-x-auto rounded-lg border border-border">
                                <table className="w-full border-collapse text-left text-sm">
                                    <thead className="bg-muted/40 text-xs text-muted-foreground uppercase">
                                        <tr>
                                            <th className="px-3 py-2">Date</th>
                                            <th className="px-3 py-2">
                                                Category
                                            </th>
                                            <th className="px-3 py-2">Event</th>
                                            <th className="px-3 py-2">
                                                Details
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Odometer
                                            </th>
                                            {workspace.may_see_amounts ? (
                                                <th className="px-3 py-2 text-right">
                                                    Amount
                                                </th>
                                            ) : null}
                                            <th className="px-3 py-2 text-right">
                                                Source
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {workspace.timeline.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={
                                                        workspace.may_see_amounts
                                                            ? 7
                                                            : 6
                                                    }
                                                    className="px-3 py-8 text-center text-muted-foreground"
                                                >
                                                    <History className="mx-auto mb-1 size-5 opacity-60" />
                                                    No asset history recorded
                                                    for{' '}
                                                    {
                                                        selected_vehicle.registration_number
                                                    }{' '}
                                                    yet.
                                                </td>
                                            </tr>
                                        ) : null}
                                        {workspace.timeline.map((row) => (
                                            <tr
                                                key={row.id}
                                                className="border-t border-border/60"
                                            >
                                                <td className="px-3 py-2 whitespace-nowrap">
                                                    {row.event_date
                                                        ? formatDisplayDate(
                                                              row.event_date,
                                                          )
                                                        : '—'}
                                                </td>
                                                <td className="px-3 py-2">
                                                    <Badge variant="outline">
                                                        {row.category}
                                                    </Badge>
                                                </td>
                                                <td className="px-3 py-2 font-medium">
                                                    {row.title}
                                                </td>
                                                <td className="px-3 py-2 text-muted-foreground">
                                                    {row.description}
                                                </td>
                                                <td className="px-3 py-2 text-right whitespace-nowrap">
                                                    {row.odometer_km
                                                        ? `${row.odometer_km} km`
                                                        : '—'}
                                                </td>
                                                {workspace.may_see_amounts ? (
                                                    <td className="px-3 py-2 text-right whitespace-nowrap">
                                                        {row.amount
                                                            ? formatAmount(
                                                                  row.amount,
                                                              )
                                                            : '—'}
                                                    </td>
                                                ) : null}
                                                <td className="px-3 py-2 text-right">
                                                    {row.url ? (
                                                        <Link
                                                            href={row.url}
                                                            className="text-xs font-medium text-primary hover:underline"
                                                        >
                                                            View
                                                        </Link>
                                                    ) : (
                                                        '—'
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    ) : (
                        <p className="py-8 text-center text-sm text-muted-foreground">
                            Select an owned vehicle to view its complete asset
                            lifecycle history.
                        </p>
                    )}
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
