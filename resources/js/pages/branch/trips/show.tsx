import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, FileText, Route, Wallet } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ArchivedRecordBanner,
    type ArchivedRecordInfo,
} from '@/components/archived-record-banner';
import {
    DocumentDrawer,
    DocumentSectionList,
    type DocumentDrawerProps,
} from '@/components/masters/document-drawer';
import {
    OwnFleetTripCancelDialog,
    OwnFleetTripDeleteDialog,
    OwnFleetTripMovementDialog,
    OwnFleetTripPointEntryDialog,
    OwnFleetTripPointRemovalDialog,
    type OwnFleetTripMovementEndpoint,
    type OwnFleetTripMovementKind,
    type TripPointEntry,
    type TripPointRemoval,
} from '@/components/ownfleet/ownfleet-trip-action-dialogs';
import {
    confirmOnSubmit,
    tripStatusLabel,
    tripTypeLabel,
    type OwnFleetTripSubject,
} from '@/components/ownfleet/ownfleet-trip-confirmation-shared';
import {
    OwnFleetExpenseConfirmDialog,
    OwnFleetExpenseRemoveDialog,
} from '@/components/ownfleet/ownfleet-trip-finance-dialogs';
import {
    TripDetailCard,
    TripDetailLayout,
    TripDetailPage,
    TripDieselCard,
    TripExpensesTable,
    TripFinancialSummary,
    TripInfoGrid,
    TripInfoItem,
    TripKmBar,
} from '@/components/trip-detail';
import {
    WorkflowProgress,
    type WorkflowStep,
} from '@/components/workflow-progress';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatAmount, formatKgAsMt } from '@/lib/display-format';
import { formatDisplayDateTime } from '@/lib/dates';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';

type Trip = {
    id: string;
    status: string;
    trip_type?: string;
    lr_number: string | null;
    lr_freight_total: string | null;
    lr_additional_charges_total: string | null;
    bilties?: Array<{
        id: string;
        lr_number: string;
        status_label: string;
        trip_pickup_code: string | null;
        trip_drop_code: string | null;
        route: string;
        freight_total: string | null;
        show_url: string | null;
    }>;
    route_legs?: Array<{
        id: string;
        sequence_no: number;
        from_station_name: string | null;
        to_station_name: string | null;
        is_return_leg: boolean;
        is_empty_leg: boolean;
        charged_weight: string | null;
        freight_amount: string | null;
    }>;
    from_station_name: string | null;
    to_station_name: string | null;
    vehicle: { id: string; registration_number: string } | null;
    driver: { id: string; name: string } | null;
    primary_driver: { id: string; name: string } | null;
    substitute_driver: { id: string; name: string } | null;
    pickup_count: number;
    drop_count: number;
    allocation_count: number;
    starting_odometer: string | null;
    planned_starting_odometer?: string | null;
    ending_odometer: string | null;
    trip_distance: string | null;
    expected_distance?: string | null;
    start_at_input?: string | null;
    departure_at: string | null;
    departure_at_input?: string | null;
    actual_arrival_at: string | null;
    actual_arrival_at_input?: string | null;
    expected_end_at: string | null;
    expected_end_at_input?: string | null;
    timing_performance: string | null;
    cancelled_at: string | null;
    cancellation_remark: string | null;
    created_at: string | null;
    lr_status_label?: string | null;
    next_lr_status?: string | null;
};

type Movements = {
    pickups: Array<{
        id: string;
        position: number;
        station_name: string | null;
        consignor_name: string | null;
        goods_description: string | null;
        weight: string;
        pickup_date: string | null;
    }>;
    drops: Array<{
        id: string;
        position: number;
        station_name: string | null;
        consignee_name: string | null;
    }>;
    allocations: Array<{
        id: string;
        trip_pickup_id: string;
        trip_drop_id: string;
        allocation_weight: string;
        rate: string;
        freight: string;
    }>;
};

type ExpenseRow = {
    id: string;
    expense_date: string | null;
    category_name: string | null;
    amount: string;
    is_diesel: boolean;
    diesel_litres: string | null;
    diesel_rate_per_litre?: string | null;
    diesel_odometer?: string | null;
    remarks: string | null;
    payment_mode?: string | null;
};

type Props = {
    trip: Trip;
    movements: Movements;
    reconciliation: {
        pickups: Array<{
            id: string;
            weight: string;
            allocated: string;
            remaining: string;
            reconciled: boolean;
        }>;
        total_freight: string;
        all_reconciled: boolean;
        freight_positive: boolean;
        completion_ready: boolean;
    };
    formOptions: {
        stations: Array<{ id: string; name: string }>;
        consignors: Array<{ id: string; name: string }>;
        consignees: Array<{ id: string; name: string }>;
        expense_categories: Array<{ id: string; name: string }>;
        payment_modes: Array<{ id: string; name: string }>;
        bank_cash_accounts: Array<{ id: string; name: string }>;
    };
    permissions: {
        can_edit: boolean;
        can_dispatch: boolean;
        can_complete: boolean;
        can_cancel?: boolean;
        can_delete?: boolean;
        can_view_freight: boolean;
    };
    urls: {
        index: string;
        lr_show: string;
        expenses?: string | null;
        multi_point?: string | null;
        show?: string;
        add_pickup: string;
        remove_pickup?: string;
        add_drop: string;
        remove_drop?: string;
        upsert_allocation: string;
        remove_allocation: string;
        dispatch: string;
        complete: string;
        change_status?: string | null;
        add_expense: string;
        remove_expense: string;
        cancel?: string | null;
        destroy?: string | null;
        documents?: string;
        lr_documents?: string;
    };
    is_archived?: boolean;
    archived_info?: ArchivedRecordInfo | null;
    documentDrawer?: Omit<DocumentDrawerProps, 'open' | 'onOpenChange'> | null;
    expenses: ExpenseRow[];
    profit: {
        agreed_freight: string;
        additional_charges: string;
        diesel_cost: string;
        other_expenses: string;
        total_expenses: string;
        trip_profit: string;
        trip_mileage_label: string;
        trip_distance?: string | null;
        diesel_litres_total?: string | null;
        diesel_expected_vs_actual_available?: boolean;
        planned_diesel_litres?: string | null;
        planned_diesel_amount?: string | null;
        diesel_litres_variance?: string | null;
        diesel_amount_variance?: string | null;
    };
};

function expenseTableHeaders(mutable: boolean): string[] {
    const headers = [
        'Date',
        'Type',
        'Meter Reading(KM)',
        'Liters',
        'Rate',
        'Amount',
        'Notes',
    ];
    if (mutable) {
        headers.push('');
    }
    return headers;
}

function tripMovementEndpoint(
    urls: Props['urls'],
    kind: OwnFleetTripMovementKind,
    nextLrStatus: string | null | undefined,
): OwnFleetTripMovementEndpoint {
    const expectedLrStatus =
        kind === 'dispatch' ? 'in_progress' : 'delivered';
    if (urls.change_status && nextLrStatus === expectedLrStatus) {
        return {
            type: 'bilty',
            url: urls.change_status,
            returnTo: 'trip',
        };
    }

    return {
        type: 'trip',
        url: kind === 'dispatch' ? urls.dispatch : urls.complete,
    };
}

export default function TripShow({
    trip,
    movements,
    reconciliation,
    formOptions,
    permissions,
    urls,
    documentDrawer = null,
    expenses,
    profit,
    is_archived = false,
    archived_info = null,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null; info?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const mutable =
        permissions.can_edit &&
        (trip.status === 'pending' || trip.status === 'in_progress');
    const [docsOpen, setDocsOpen] = useState(false);
    const [pointEntry, setPointEntry] = useState<TripPointEntry | null>(null);
    const [pointRemoval, setPointRemoval] = useState<TripPointRemoval | null>(
        null,
    );
    const [expenseForm, setExpenseForm] = useState<HTMLFormElement | null>(
        null,
    );
    const [expenseToRemove, setExpenseToRemove] = useState<ExpenseRow | null>(
        null,
    );
    const [movementKind, setMovementKind] =
        useState<OwnFleetTripMovementKind | null>(null);
    const [tripAction, setTripAction] = useState<'cancel' | 'delete' | null>(
        null,
    );
    const expensesSectionRef = useRef<HTMLDivElement>(null);
    const canViewFreight = permissions.can_view_freight;
    const tripSubject: OwnFleetTripSubject = {
        biltyNumbers:
            trip.bilties && trip.bilties.length > 0
                ? trip.bilties.map((bilty) => bilty.lr_number)
                : [trip.lr_number ?? '—'],
        tripTypeLabel: tripTypeLabel(trip.trip_type),
        statusLabel: tripStatusLabel(trip.status),
        vehicle: trip.vehicle?.registration_number ?? null,
        driver: trip.driver?.name ?? null,
        from: trip.from_station_name,
        to: trip.to_station_name,
        departureAt: trip.departure_at,
        startingOdometer: trip.starting_odometer,
        freightTotal: canViewFreight ? trip.lr_freight_total : null,
    };
    const expenseTotals = {
        total_expenses: canViewFreight ? profit.total_expenses : null,
        trip_profit: canViewFreight ? profit.trip_profit : null,
        planned_diesel_amount: profit.planned_diesel_amount,
    };
    const confirmPointEntry = (kind: TripPointEntry['kind']) =>
        confirmOnSubmit((form) => setPointEntry({ kind, form }));
    const cancelUrl =
        permissions.can_cancel &&
        (trip.status === 'pending' || trip.status === 'in_progress')
            ? (urls.cancel ?? null)
            : null;
    const destroyUrl =
        permissions.can_delete && trip.status === 'pending'
            ? (urls.destroy ?? null)
            : null;

    const dieselLitresTotal = useMemo(() => {
        return expenses.reduce((sum, expense) => {
            if (!expense.is_diesel || !expense.diesel_litres) {
                return sum;
            }
            return sum + Number(expense.diesel_litres);
        }, 0);
    }, [expenses]);

    const workflowSteps = useMemo<WorkflowStep[]>(() => {
        const status = trip.status;
        const order = ['pending', 'in_progress', 'completed'] as const;
        const idx =
            status === 'cancelled'
                ? -1
                : Math.max(0, order.indexOf(status as (typeof order)[number]));

        const step = (
            id: string,
            label: string,
            position: number,
        ): WorkflowStep => {
            if (status === 'cancelled') {
                return {
                    id,
                    label,
                    status: position === 0 ? 'blocked' : 'upcoming',
                };
            }
            if (position < idx) {
                return { id, label, status: 'complete' };
            }
            if (position === idx) {
                return { id, label, status: 'current' };
            }
            return { id, label, status: 'upcoming' };
        };

        return [
            step('pending', 'Pending', 0),
            step('dispatch', 'Dispatched', 1),
            step('complete', 'Completed', 2),
            {
                id: 'settle',
                label: 'Settlement',
                status:
                    status === 'completed'
                        ? 'current'
                        : status === 'cancelled'
                          ? 'blocked'
                          : 'upcoming',
            },
        ];
    }, [trip.status]);

    const tripTitle = trip.lr_number ?? 'Bilty';

    return (
        <>
            <Head title={`Trip · ${trip.lr_number ?? trip.id}`} />
            <TripDetailPage>
                {is_archived ? (
                    <ArchivedRecordBanner
                        info={archived_info}
                        backHref={urls.index}
                        backLabel="Back to Archived Bilties"
                        recordLabel="trip"
                        className="mb-3"
                    />
                ) : null}

                {flash?.success ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                {mutable ? (
                    <div
                        role="region"
                        aria-label="Next Trip actions"
                        className="mb-3 rounded-lg border border-[#2D8CFF]/30 bg-[#2D8CFF]/5 px-4 py-3"
                    >
                        <p className="mb-2 text-sm font-semibold text-slate-800">
                            Next actions
                        </p>
                        <div className="flex flex-wrap gap-2">
                            {urls.multi_point ? (
                                <AppIconAction
                                    icon={Route}
                                    label="Multi-point route"
                                    href={urls.multi_point}
                                    variant="outline"
                                    size="sm"
                                />
                            ) : null}
                            <AppIconAction
                                icon={Wallet}
                                label="Manage expenses"
                                href={urls.expenses ?? '#manage-expenses'}
                                variant="outline"
                                size="sm"
                            />
                            {permissions.can_dispatch &&
                            trip.status === 'pending' ? (
                                <span className="self-center text-xs text-muted-foreground">
                                    Then dispatch with starting odometer below.
                                </span>
                            ) : null}
                            {permissions.can_complete &&
                            trip.status === 'in_progress' ? (
                                <span className="self-center text-xs text-muted-foreground">
                                    Complete trip when drops and expenses are
                                    done.
                                </span>
                            ) : null}
                        </div>
                    </div>
                ) : null}

                <TripDetailLayout
                    main={
                        <>
                            <TripDetailCard
                                title={`Trip Information (${tripTitle})`}
                                badges={
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {trip.trip_type ? (
                                            <WorkspaceStatusBadge
                                                status={
                                                    trip.trip_type ===
                                                    'round_trip'
                                                        ? 'Round Trip'
                                                        : trip.trip_type ===
                                                            'multi_point'
                                                          ? 'Multi-Point'
                                                          : 'One Way'
                                                }
                                            />
                                        ) : null}
                                        <WorkspaceStatusBadge
                                            status={tripStatusLabel(
                                                trip.status,
                                            )}
                                        />
                                    </div>
                                }
                                actions={
                                    <>
                                        <AppIconAction
                                            icon={ArrowLeft}
                                            label={
                                                is_archived
                                                    ? 'Back to Archived Bilties'
                                                    : 'Back to Bilty'
                                            }
                                            href={
                                                is_archived
                                                    ? urls.index
                                                    : urls.lr_show
                                            }
                                            variant="outline"
                                        />
                                        {urls.multi_point ? (
                                            <AppIconAction
                                                icon={Route}
                                                label="Multi-point route"
                                                href={urls.multi_point}
                                                variant="outline"
                                            />
                                        ) : null}
                                        {!is_archived ? (
                                            <AppIconAction
                                                icon={Wallet}
                                                label="Manage expenses"
                                                href={
                                                    urls.expenses ??
                                                    '#manage-expenses'
                                                }
                                                variant="outline"
                                            />
                                        ) : null}
                                        {documentDrawer ? (
                                            <AppIconAction
                                                icon={FileText}
                                                label="Trip documents"
                                                variant="outline"
                                                onClick={() =>
                                                    setDocsOpen(true)
                                                }
                                            />
                                        ) : null}
                                    </>
                                }
                            >
                                <TripInfoGrid>
                                    <TripInfoItem
                                        label="LR / Bilty"
                                        value={trip.lr_number}
                                    />
                                    <TripInfoItem
                                        label="Status"
                                        value={tripStatusLabel(trip.status)}
                                    />
                                    <TripInfoItem
                                        label="From"
                                        value={trip.from_station_name}
                                    />
                                    <TripInfoItem
                                        label="To"
                                        value={trip.to_station_name}
                                    />
                                    <TripInfoItem
                                        label="Vehicle"
                                        value={
                                            trip.vehicle?.registration_number
                                        }
                                    />
                                    <TripInfoItem
                                        label="Operating driver"
                                        value={trip.driver?.name}
                                    />
                                    <TripInfoItem
                                        label="Primary driver"
                                        value={trip.primary_driver?.name}
                                    />
                                    <TripInfoItem
                                        label="Substitute driver"
                                        value={trip.substitute_driver?.name}
                                    />
                                    <TripInfoItem
                                        label="LR freight"
                                        value={
                                            trip.lr_freight_total
                                                ? formatAmount(
                                                      trip.lr_freight_total,
                                                  )
                                                : null
                                        }
                                    />
                                    <TripInfoItem
                                        label="LR additional"
                                        value={
                                            trip.lr_additional_charges_total
                                                ? formatAmount(
                                                      trip.lr_additional_charges_total,
                                                  )
                                                : null
                                        }
                                    />
                                    <TripInfoItem
                                        label="Starting odometer"
                                        value={trip.starting_odometer}
                                    />
                                    <TripInfoItem
                                        label="Ending odometer"
                                        value={trip.ending_odometer}
                                    />
                                    <TripInfoItem
                                        label="Trip distance"
                                        value={
                                            trip.trip_distance
                                                ? `${trip.trip_distance} km`
                                                : null
                                        }
                                    />
                                    <TripInfoItem
                                        label="Departure"
                                        value={formatDisplayDateTime(
                                            trip.departure_at,
                                        )}
                                    />
                                    <TripInfoItem
                                        label="Expected end"
                                        value={formatDisplayDateTime(
                                            trip.expected_end_at,
                                        )}
                                    />
                                    <TripInfoItem
                                        label="Actual arrival"
                                        value={formatDisplayDateTime(
                                            trip.actual_arrival_at,
                                        )}
                                    />
                                    <TripInfoItem
                                        label="Timing"
                                        value={trip.timing_performance}
                                    />
                                    <TripInfoItem
                                        label="Pickups"
                                        value={String(trip.pickup_count)}
                                    />
                                    <TripInfoItem
                                        label="Drops"
                                        value={String(trip.drop_count)}
                                    />
                                    <TripInfoItem
                                        label="Allocations"
                                        value={String(trip.allocation_count)}
                                    />
                                    {trip.cancelled_at ? (
                                        <TripInfoItem
                                            label="Cancelled at"
                                            value={trip.cancelled_at}
                                            span2
                                        />
                                    ) : null}
                                    {trip.cancellation_remark ? (
                                        <TripInfoItem
                                            label="Cancellation reason"
                                            value={trip.cancellation_remark}
                                            span2
                                        />
                                    ) : null}
                                </TripInfoGrid>
                            </TripDetailCard>

                            {trip.route_legs && trip.route_legs.length > 0 ? (
                                <TripDetailCard
                                    title={`Round Trip Route Legs (${trip.route_legs.length})`}
                                >
                                    <div className="overflow-x-auto p-3">
                                        <table className="w-full text-left text-sm">
                                            <thead className="border-b border-border text-xs text-muted-foreground">
                                                <tr>
                                                    <th className="py-1.5 pr-3">
                                                        Leg
                                                    </th>
                                                    <th className="py-1.5 pr-3">
                                                        Route
                                                    </th>
                                                    <th className="py-1.5 pr-3">
                                                        Status
                                                    </th>
                                                    <th className="py-1.5 pr-3 text-right">
                                                        Charged Wt
                                                    </th>
                                                    <th className="py-1.5 text-right">
                                                        Freight
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {trip.route_legs.map((leg) => (
                                                    <tr
                                                        key={leg.id}
                                                        className="border-t border-border/60"
                                                    >
                                                        <td className="py-1.5 pr-3 font-medium">
                                                            #{leg.sequence_no}{' '}
                                                            {leg.is_empty_leg
                                                                ? 'Empty'
                                                                : leg.is_return_leg
                                                                  ? 'Return'
                                                                  : 'Outward'}
                                                        </td>
                                                        <td className="py-1.5 pr-3">
                                                            {leg.from_station_name ??
                                                                '—'}{' '}
                                                            →{' '}
                                                            {leg.to_station_name ??
                                                                '—'}
                                                        </td>
                                                        <td className="py-1.5 pr-3">
                                                            {leg.is_empty_leg
                                                                ? 'Empty deadhead'
                                                                : 'Loaded'}
                                                        </td>
                                                        <td className="py-1.5 pr-3 text-right tabular-nums">
                                                            {leg.is_empty_leg
                                                                ? '0.000 MT'
                                                                : formatKgAsMt(
                                                                      leg.charged_weight,
                                                                  )}
                                                        </td>
                                                        <td className="py-1.5 text-right tabular-nums">
                                                            {leg.freight_amount !==
                                                            null
                                                                ? formatAmount(
                                                                      leg.freight_amount,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </TripDetailCard>
                            ) : null}

                            {trip.bilties && trip.bilties.length > 1 ? (
                                <TripDetailCard
                                    title={`Connected Trip Bilties (${trip.bilties.length})`}
                                >
                                    <div className="overflow-x-auto p-3">
                                        <table className="w-full text-left text-sm">
                                            <thead className="border-b border-border text-xs text-muted-foreground">
                                                <tr>
                                                    <th className="py-1.5 pr-3">
                                                        Bilty No.
                                                    </th>
                                                    <th className="py-1.5 pr-3">
                                                        Allocation
                                                    </th>
                                                    <th className="py-1.5 pr-3">
                                                        Route
                                                    </th>
                                                    <th className="py-1.5 pr-3 text-right">
                                                        Freight
                                                    </th>
                                                    <th className="py-1.5">
                                                        Status
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {trip.bilties.map((b) => (
                                                    <tr
                                                        key={b.id}
                                                        className="border-t border-border/60"
                                                    >
                                                        <td className="py-1.5 pr-3 font-medium">
                                                            {b.show_url ? (
                                                                <Link
                                                                    href={
                                                                        b.show_url
                                                                    }
                                                                    className="text-[#2D8CFF] hover:underline"
                                                                >
                                                                    {
                                                                        b.lr_number
                                                                    }
                                                                </Link>
                                                            ) : (
                                                                b.lr_number
                                                            )}
                                                        </td>
                                                        <td className="py-1.5 pr-3">
                                                            {b.trip_pickup_code &&
                                                            b.trip_drop_code
                                                                ? `${b.trip_pickup_code} → ${b.trip_drop_code}`
                                                                : '—'}
                                                        </td>
                                                        <td className="py-1.5 pr-3">
                                                            {b.route}
                                                        </td>
                                                        <td className="py-1.5 pr-3 text-right tabular-nums">
                                                            {b.freight_total !==
                                                            null
                                                                ? formatAmount(
                                                                      b.freight_total,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        <td className="py-1.5">
                                                            {b.status_label}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </TripDetailCard>
                            ) : null}

                            <WorkflowProgress steps={workflowSteps} />

                            <TripKmBar
                                pickupCount={trip.pickup_count}
                                dropCount={trip.drop_count}
                                tripDistance={trip.trip_distance}
                                totalFreight={reconciliation.total_freight}
                                lrFreight={trip.lr_freight_total}
                                additionalCharges={
                                    trip.lr_additional_charges_total
                                }
                                totalExpenses={profit.total_expenses}
                                mileageLabel={profit.trip_mileage_label}
                                allocationReady={
                                    reconciliation.completion_ready
                                }
                            />

                            <TripDetailCard title="Multi-point route · Pickups & drops">
                                <div className="grid gap-6 p-4 lg:grid-cols-2">
                                    <div className="space-y-3">
                                        <h3 className="text-sm font-semibold text-slate-800">
                                            Pickups
                                        </h3>
                                        {movements.pickups.length === 0 ? (
                                            <p className="text-sm text-muted-foreground">
                                                No pickups yet.
                                            </p>
                                        ) : (
                                            <ul className="space-y-2 text-sm">
                                                {movements.pickups.map(
                                                    (pickup) => (
                                                        <li
                                                            key={pickup.id}
                                                            className="rounded-md border border-border px-3 py-2"
                                                        >
                                                            <div className="flex items-start justify-between gap-2">
                                                                <div>
                                                                    <p className="font-medium">
                                                                        #
                                                                        {
                                                                            pickup.position
                                                                        }{' '}
                                                                        {
                                                                            pickup.station_name
                                                                        }
                                                                    </p>
                                                                    <p className="text-muted-foreground">
                                                                        {formatKgAsMt(
                                                                            pickup.weight,
                                                                        )}{' '}
                                                                        ·{' '}
                                                                        {
                                                                            pickup.pickup_date
                                                                        }
                                                                        {pickup.consignor_name
                                                                            ? ` · ${pickup.consignor_name}`
                                                                            : ''}
                                                                    </p>
                                                                    {pickup.goods_description ? (
                                                                        <p className="text-muted-foreground">
                                                                            {
                                                                                pickup.goods_description
                                                                            }
                                                                        </p>
                                                                    ) : null}
                                                                </div>
                                                                {mutable &&
                                                                urls.remove_pickup ? (
                                                                    <Button
                                                                        type="button"
                                                                        size="sm"
                                                                        variant="destructive"
                                                                        onClick={() =>
                                                                            setPointRemoval(
                                                                                {
                                                                                    kind: 'pickup',
                                                                                    id: pickup.id,
                                                                                    url: (
                                                                                        urls.remove_pickup ??
                                                                                        ''
                                                                                    ).replace(
                                                                                        'PICKUP_ID',
                                                                                        pickup.id,
                                                                                    ),
                                                                                },
                                                                            )
                                                                        }
                                                                    >
                                                                        Remove
                                                                    </Button>
                                                                ) : null}
                                                            </div>
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        )}
                                        {mutable ? (
                                            <form
                                                action={urls.add_pickup}
                                                method="post"
                                                onSubmit={confirmPointEntry(
                                                    'pickup',
                                                )}
                                                className="grid gap-2 rounded-md border border-dashed border-border p-3"
                                            >
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor="pickup_station_id"
                                                        required
                                                    >
                                                        Pickup station
                                                    </Label>
                                                    <select
                                                        id="pickup_station_id"
                                                        name="station_id"
                                                        required
                                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                        defaultValue=""
                                                    >
                                                        <option
                                                            value=""
                                                            disabled
                                                        >
                                                            Station
                                                        </option>
                                                        {formOptions.stations.map(
                                                            (station) => (
                                                                <option
                                                                    key={
                                                                        station.id
                                                                    }
                                                                    value={
                                                                        station.id
                                                                    }
                                                                >
                                                                    {
                                                                        station.name
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>
                                                <select
                                                    name="consignor_party_id"
                                                    className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Consignor (optional)
                                                    </option>
                                                    {formOptions.consignors.map(
                                                        (party) => (
                                                            <option
                                                                key={party.id}
                                                                value={party.id}
                                                            >
                                                                {party.name}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <Input
                                                    name="goods_description"
                                                    placeholder="Goods"
                                                />
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor="show_pickup_weight"
                                                        required
                                                    >
                                                        Weight (MT)
                                                    </Label>
                                                    <NumericInput
                                                        decimals={3}
                                                        min={0.001}
                                                        id="show_pickup_weight"
                                                        name="weight"
                                                        required
                                                        placeholder="Weight (MT)"
                                                        aria-label="Pickup weight in MT"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor="show_pickup_date"
                                                        required
                                                    >
                                                        Pickup date
                                                    </Label>
                                                    <Input
                                                        id="show_pickup_date"
                                                        name="pickup_date"
                                                        type="date"
                                                        required
                                                    />
                                                </div>
                                                {errors?.weight ? (
                                                    <p className="text-sm text-destructive">
                                                        {errors.weight}
                                                    </p>
                                                ) : null}
                                                <Button
                                                    type="submit"
                                                    className="bg-[#2D8CFF] text-white hover:bg-[#2476db]"
                                                >
                                                    Add pickup
                                                </Button>
                                            </form>
                                        ) : null}
                                    </div>

                                    <div className="space-y-3">
                                        <h3 className="text-sm font-semibold text-slate-800">
                                            Drops
                                        </h3>
                                        {movements.drops.length === 0 ? (
                                            <p className="text-sm text-muted-foreground">
                                                No drops yet.
                                            </p>
                                        ) : (
                                            <ul className="space-y-2 text-sm">
                                                {movements.drops.map((drop) => (
                                                    <li
                                                        key={drop.id}
                                                        className="rounded-md border border-border px-3 py-2"
                                                    >
                                                        <div className="flex items-start justify-between gap-2">
                                                            <div>
                                                                <p className="font-medium">
                                                                    #
                                                                    {
                                                                        drop.position
                                                                    }{' '}
                                                                    {
                                                                        drop.station_name
                                                                    }
                                                                </p>
                                                                <p className="text-muted-foreground">
                                                                    {drop.consignee_name ??
                                                                        'Consignee optional'}
                                                                </p>
                                                            </div>
                                                            {mutable &&
                                                            urls.remove_drop ? (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="destructive"
                                                                    onClick={() =>
                                                                        setPointRemoval(
                                                                            {
                                                                                kind: 'drop',
                                                                                id: drop.id,
                                                                                url: (
                                                                                    urls.remove_drop ??
                                                                                    ''
                                                                                ).replace(
                                                                                    'DROP_ID',
                                                                                    drop.id,
                                                                                ),
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    Remove
                                                                </Button>
                                                            ) : null}
                                                        </div>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                        {mutable ? (
                                            <form
                                                action={urls.add_drop}
                                                method="post"
                                                onSubmit={confirmPointEntry(
                                                    'drop',
                                                )}
                                                className="grid gap-2 rounded-md border border-dashed border-border p-3"
                                            >
                                                <Label
                                                    htmlFor="drop_station_id"
                                                    required
                                                >
                                                    Drop station
                                                </Label>
                                                <select
                                                    id="drop_station_id"
                                                    name="station_id"
                                                    required
                                                    className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="" disabled>
                                                        Station
                                                    </option>
                                                    {formOptions.stations.map(
                                                        (station) => (
                                                            <option
                                                                key={station.id}
                                                                value={
                                                                    station.id
                                                                }
                                                            >
                                                                {station.name}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <select
                                                    name="consignee_party_id"
                                                    className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Consignee (optional)
                                                    </option>
                                                    {formOptions.consignees.map(
                                                        (party) => (
                                                            <option
                                                                key={party.id}
                                                                value={party.id}
                                                            >
                                                                {party.name}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <Button
                                                    type="submit"
                                                    className="bg-[#2D8CFF] text-white hover:bg-[#2476db]"
                                                >
                                                    Add drop
                                                </Button>
                                            </form>
                                        ) : null}
                                    </div>
                                </div>
                            </TripDetailCard>

                            <TripDetailCard title="Allocations">
                                <div className="space-y-3 p-4">
                                    <dl className="grid gap-2 text-sm md:grid-cols-2">
                                        <div className="flex justify-between gap-4">
                                            <dt className="text-muted-foreground">
                                                Total freight
                                            </dt>
                                            <dd>
                                                {formatAmount(
                                                    reconciliation.total_freight,
                                                )}
                                            </dd>
                                        </div>
                                        <div className="flex justify-between gap-4">
                                            <dt className="text-muted-foreground">
                                                Fully reconciled
                                            </dt>
                                            <dd>
                                                {reconciliation.all_reconciled
                                                    ? 'Yes'
                                                    : 'No'}
                                            </dd>
                                        </div>
                                    </dl>
                                    <ul className="space-y-1 text-xs text-muted-foreground">
                                        {reconciliation.pickups.map((row) => (
                                            <li key={row.id}>
                                                Pickup remaining{' '}
                                                {formatKgAsMt(row.remaining)} /{' '}
                                                {formatKgAsMt(row.weight)}
                                                {row.reconciled ? ' · OK' : ''}
                                            </li>
                                        ))}
                                    </ul>
                                    {movements.allocations.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            No allocations yet.
                                        </p>
                                    ) : (
                                        <div className="overflow-x-auto rounded-md border border-border">
                                            <table className="w-full min-w-[34rem] text-left text-sm">
                                                <thead className="bg-muted/40 text-muted-foreground">
                                                    <tr>
                                                        <th className="px-3 py-2">
                                                            Pickup
                                                        </th>
                                                        <th className="px-3 py-2">
                                                            Drop
                                                        </th>
                                                        <th className="px-3 py-2">
                                                            Weight (MT)
                                                        </th>
                                                        <th className="px-3 py-2">
                                                            Freight
                                                        </th>
                                                        {mutable ? (
                                                            <th className="px-3 py-2" />
                                                        ) : null}
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {movements.allocations.map(
                                                        (allocation) => {
                                                            const pickup =
                                                                movements.pickups.find(
                                                                    (row) =>
                                                                        row.id ===
                                                                        allocation.trip_pickup_id,
                                                                );
                                                            const drop =
                                                                movements.drops.find(
                                                                    (row) =>
                                                                        row.id ===
                                                                        allocation.trip_drop_id,
                                                                );
                                                            const removeUrl =
                                                                urls.remove_allocation.replace(
                                                                    'ALLOCATION_ID',
                                                                    allocation.id,
                                                                );
                                                            return (
                                                                <tr
                                                                    key={
                                                                        allocation.id
                                                                    }
                                                                    className="border-t border-border"
                                                                >
                                                                    <td className="px-3 py-2">
                                                                        {pickup?.station_name ??
                                                                            '—'}
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        {drop?.station_name ??
                                                                            '—'}
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        {formatKgAsMt(
                                                                            allocation.allocation_weight,
                                                                        )}
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        {formatAmount(
                                                                            allocation.freight,
                                                                        )}
                                                                    </td>
                                                                    {mutable ? (
                                                                        <td className="px-3 py-2 text-right">
                                                                            <Button
                                                                                type="button"
                                                                                variant="destructive"
                                                                                size="sm"
                                                                                onClick={() =>
                                                                                    setPointRemoval(
                                                                                        {
                                                                                            kind: 'allocation',
                                                                                            id: allocation.id,
                                                                                            url: removeUrl,
                                                                                        },
                                                                                    )
                                                                                }
                                                                            >
                                                                                Remove
                                                                            </Button>
                                                                        </td>
                                                                    ) : null}
                                                                </tr>
                                                            );
                                                        },
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}

                                    {mutable &&
                                    movements.pickups.length > 0 &&
                                    movements.drops.length > 0 ? (
                                        <form
                                            action={urls.upsert_allocation}
                                            method="post"
                                            onSubmit={confirmPointEntry(
                                                'allocation',
                                            )}
                                            className="grid gap-2 rounded-md border border-dashed border-border p-3 md:grid-cols-2"
                                        >
                                            <div className="grid gap-1 md:col-span-2">
                                                <Label>
                                                    Add / update allocation
                                                </Label>
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="show_trip_pickup_id"
                                                    required
                                                >
                                                    Pickup
                                                </Label>
                                                <select
                                                    id="show_trip_pickup_id"
                                                    name="trip_pickup_id"
                                                    required
                                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="" disabled>
                                                        Pickup
                                                    </option>
                                                    {movements.pickups.map(
                                                        (pickup) => (
                                                            <option
                                                                key={pickup.id}
                                                                value={
                                                                    pickup.id
                                                                }
                                                            >
                                                                #
                                                                {
                                                                    pickup.position
                                                                }{' '}
                                                                {
                                                                    pickup.station_name
                                                                }{' '}
                                                                (
                                                                {formatKgAsMt(
                                                                    pickup.weight,
                                                                )}
                                                                )
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="show_trip_drop_id"
                                                    required
                                                >
                                                    Drop
                                                </Label>
                                                <select
                                                    id="show_trip_drop_id"
                                                    name="trip_drop_id"
                                                    required
                                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="" disabled>
                                                        Drop
                                                    </option>
                                                    {movements.drops.map(
                                                        (drop) => (
                                                            <option
                                                                key={drop.id}
                                                                value={drop.id}
                                                            >
                                                                #{drop.position}{' '}
                                                                {
                                                                    drop.station_name
                                                                }
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="show_allocation_weight"
                                                    required
                                                >
                                                    Allocation weight (MT)
                                                </Label>
                                                <NumericInput
                                                    decimals={3}
                                                    min={0.001}
                                                    id="show_allocation_weight"
                                                    name="allocation_weight"
                                                    required
                                                    placeholder="Allocation weight (MT)"
                                                    aria-label="Allocation weight in MT"
                                                />
                                            </div>
                                            <NumericInput
                                                decimals={2}
                                                min={0}
                                                name="rate"
                                                placeholder="Rate (may be 0)"
                                            />
                                            <NumericInput
                                                decimals={2}
                                                min={0}
                                                name="freight"
                                                placeholder="Freight (may be 0)"
                                            />
                                            <NumericInput
                                                decimals={1}
                                                min={0}
                                                name="distance"
                                                placeholder="Distance (optional)"
                                            />
                                            {errors?.allocation_weight ? (
                                                <p className="text-sm text-destructive md:col-span-2">
                                                    {errors.allocation_weight}
                                                </p>
                                            ) : null}
                                            <Button
                                                type="submit"
                                                className="bg-[#2FB36F] text-white hover:bg-[#279960] md:col-span-2"
                                            >
                                                Save allocation
                                            </Button>
                                        </form>
                                    ) : null}
                                </div>
                            </TripDetailCard>

                            <div
                                ref={expensesSectionRef}
                                id="manage-expenses"
                                className="trip-workspace-section"
                            >
                                <TripDetailCard
                                    title="Manage Expenses"
                                    actions={
                                        urls.expenses ? (
                                            <AppIconAction
                                                icon={Wallet}
                                                label="Open expenses workspace"
                                                href={urls.expenses}
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null
                                    }
                                >
                                    <div className="space-y-4 p-4">
                                        {urls.expenses ? (
                                            <p className="rounded-md border border-[#bae6fd] bg-[#f0f9ff] px-3 py-2 text-sm text-slate-700">
                                                Use the dedicated{' '}
                                                <Link
                                                    href={urls.expenses}
                                                    className="font-semibold text-[#2D8CFF] underline-offset-2 hover:underline"
                                                >
                                                    Manage Expenses workspace
                                                </Link>{' '}
                                                for diesel expected-vs-actual,
                                                expense history and
                                                profitability.
                                            </p>
                                        ) : null}
                                        <TripExpensesTable
                                            headers={expenseTableHeaders(
                                                mutable,
                                            )}
                                            empty="No expenses yet."
                                        >
                                            {expenses.map((expense) => (
                                                <tr key={expense.id}>
                                                    <td>
                                                        {expense.expense_date ??
                                                            '—'}
                                                    </td>
                                                    <td>
                                                        {expense.category_name ??
                                                            '—'}
                                                        {expense.payment_mode
                                                            ? ` · ${expense.payment_mode}`
                                                            : ''}
                                                    </td>
                                                    <td>
                                                        {expense.diesel_odometer ??
                                                            '—'}
                                                    </td>
                                                    <td>
                                                        {expense.is_diesel &&
                                                        expense.diesel_litres
                                                            ? expense.diesel_litres
                                                            : '—'}
                                                    </td>
                                                    <td>
                                                        {expense.diesel_rate_per_litre ??
                                                            '—'}
                                                    </td>
                                                    <td>
                                                        {formatAmount(
                                                            expense.amount,
                                                        )}
                                                    </td>
                                                    <td className="text-muted-foreground">
                                                        {expense.remarks ?? '—'}
                                                    </td>
                                                    {mutable ? (
                                                        <td className="text-right">
                                                            <Button
                                                                type="button"
                                                                variant="destructive"
                                                                size="sm"
                                                                onClick={() =>
                                                                    setExpenseToRemove(
                                                                        expense,
                                                                    )
                                                                }
                                                            >
                                                                Remove
                                                            </Button>
                                                        </td>
                                                    ) : null}
                                                </tr>
                                            ))}
                                        </TripExpensesTable>

                                        {mutable ? (
                                            <form
                                                action={urls.add_expense}
                                                method="post"
                                                onSubmit={confirmOnSubmit(
                                                    setExpenseForm,
                                                )}
                                                className="grid gap-2 rounded-md border border-dashed border-border p-3 md:grid-cols-2"
                                            >
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor="show_expense_category_id"
                                                        required
                                                    >
                                                        Category
                                                    </Label>
                                                    <select
                                                        id="show_expense_category_id"
                                                        name="expense_category_id"
                                                        required
                                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                        defaultValue=""
                                                    >
                                                        <option
                                                            value=""
                                                            disabled
                                                        >
                                                            Category
                                                        </option>
                                                        {formOptions.expense_categories.map(
                                                            (category) => (
                                                                <option
                                                                    key={
                                                                        category.id
                                                                    }
                                                                    value={
                                                                        category.id
                                                                    }
                                                                >
                                                                    {
                                                                        category.name
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor="show_expense_date"
                                                        required
                                                    >
                                                        Expense date
                                                    </Label>
                                                    <Input
                                                        id="show_expense_date"
                                                        name="expense_date"
                                                        type="date"
                                                        required
                                                    />
                                                </div>
                                                <select
                                                    name="payment_mode_id"
                                                    className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Payment mode (optional)
                                                    </option>
                                                    {formOptions.payment_modes.map(
                                                        (mode) => (
                                                            <option
                                                                key={mode.id}
                                                                value={mode.id}
                                                            >
                                                                {mode.name}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <select
                                                    name="paid_from_bank_cash_account_id"
                                                    className="h-9 rounded-md border border-input bg-background px-3 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Bank / cash account
                                                        (optional)
                                                    </option>
                                                    {formOptions.bank_cash_accounts.map(
                                                        (account) => (
                                                            <option
                                                                key={account.id}
                                                                value={
                                                                    account.id
                                                                }
                                                            >
                                                                {account.name}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                <NumericInput
                                                    decimals={2}
                                                    min={0.01}
                                                    name="amount"
                                                    placeholder="Amount (non-diesel)"
                                                />
                                                <label className="flex items-center gap-2 text-sm md:col-span-2">
                                                    <input
                                                        type="checkbox"
                                                        name="is_diesel"
                                                        value="1"
                                                    />
                                                    Diesel expense (amount =
                                                    litres × rate)
                                                </label>
                                                <NumericInput
                                                    decimals={3}
                                                    min={0}
                                                    name="diesel_litres"
                                                    placeholder="Litres"
                                                />
                                                <NumericInput
                                                    decimals={2}
                                                    min={0}
                                                    name="diesel_rate_per_litre"
                                                    placeholder="Rate / litre"
                                                />
                                                <NumericInput
                                                    decimals={1}
                                                    min={0}
                                                    name="diesel_odometer"
                                                    placeholder="Meter reading (KM)"
                                                />
                                                <Input
                                                    name="remarks"
                                                    placeholder="Notes"
                                                    className="md:col-span-2"
                                                />
                                                <Button
                                                    type="submit"
                                                    className="bg-[#2FB36F] text-white hover:bg-[#279960] md:col-span-2"
                                                >
                                                    Add expense
                                                </Button>
                                            </form>
                                        ) : null}
                                    </div>
                                </TripDetailCard>
                            </div>

                            <TripDetailCard title="Dispatch & completion">
                                <div className="space-y-3 p-4">
                                    {permissions.can_dispatch &&
                                    trip.status === 'pending' ? (
                                        <div className="grid max-w-xl gap-2 rounded-md border border-dashed border-border p-3">
                                            <p className="text-sm text-muted-foreground">
                                                Record the starting odometer and
                                                departure time to put this trip
                                                on the road.
                                            </p>
                                            <Button
                                                type="button"
                                                onClick={() =>
                                                    setMovementKind('dispatch')
                                                }
                                                className="bg-[#2D8CFF] text-white hover:bg-[#2476db]"
                                            >
                                                Dispatch trip
                                            </Button>
                                        </div>
                                    ) : null}

                                    {permissions.can_complete &&
                                    trip.status === 'in_progress' ? (
                                        <div className="grid max-w-xl gap-2 rounded-md border border-dashed border-border p-3">
                                            <p className="text-sm text-muted-foreground">
                                                Record the ending odometer and
                                                arrival time to complete the
                                                delivery.
                                            </p>
                                            {!reconciliation.completion_ready ? (
                                                <p className="text-sm text-amber-700">
                                                    Complete allocations before
                                                    completion (full weight +
                                                    positive freight).
                                                </p>
                                            ) : null}
                                            <Button
                                                type="button"
                                                disabled={
                                                    !reconciliation.completion_ready
                                                }
                                                onClick={() =>
                                                    setMovementKind('complete')
                                                }
                                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                            >
                                                Complete trip
                                            </Button>
                                        </div>
                                    ) : null}

                                    {cancelUrl || destroyUrl ? (
                                        <div className="flex max-w-xl flex-wrap gap-2 rounded-md border border-destructive/30 bg-destructive/5 p-3">
                                            {cancelUrl ? (
                                                <Button
                                                    type="button"
                                                    variant="destructive"
                                                    onClick={() =>
                                                        setTripAction('cancel')
                                                    }
                                                >
                                                    Cancel trip
                                                </Button>
                                            ) : null}
                                            {destroyUrl ? (
                                                <Button
                                                    type="button"
                                                    variant="destructive"
                                                    onClick={() =>
                                                        setTripAction('delete')
                                                    }
                                                >
                                                    Delete pending trip
                                                </Button>
                                            ) : null}
                                        </div>
                                    ) : null}
                                </div>
                            </TripDetailCard>

                            <TripDetailCard
                                title={documentDrawer?.title ?? 'Documents'}
                            >
                                <div className="space-y-3 p-4">
                                    <p className="text-sm text-muted-foreground">
                                        Upload the POD separately from
                                        supporting trip files. POD is not
                                        required to complete the trip, and
                                        supporting files never count as POD.
                                    </p>
                                    <div className="flex flex-wrap gap-2">
                                        <Button asChild variant="secondary">
                                            <Link href={urls.lr_show}>
                                                Open LR
                                            </Link>
                                        </Button>
                                        {documentDrawer ? (
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                onClick={() =>
                                                    setDocsOpen(true)
                                                }
                                            >
                                                Manage trip documents
                                            </Button>
                                        ) : urls.documents ? (
                                            <Button asChild variant="secondary">
                                                <Link href={urls.documents}>
                                                    Trip documents
                                                </Link>
                                            </Button>
                                        ) : null}
                                        {urls.lr_documents ? (
                                            <Button asChild variant="secondary">
                                                <Link href={urls.lr_documents}>
                                                    LR / POD documents
                                                </Link>
                                            </Button>
                                        ) : null}
                                    </div>
                                    {documentDrawer ? (
                                        <DocumentSectionList
                                            sections={documentDrawer.sections}
                                            attachments={
                                                documentDrawer.attachments
                                            }
                                        />
                                    ) : null}
                                </div>
                            </TripDetailCard>
                        </>
                    }
                    side={
                        <>
                            <TripFinancialSummary
                                profit={profit}
                                distanceKm={trip.trip_distance}
                            />
                            <TripDieselCard
                                profit={profit}
                                dieselLitres={String(dieselLitresTotal)}
                                distanceKm={trip.trip_distance}
                            />
                            <TripDetailCard title="Record Info">
                                <TripInfoGrid>
                                    <TripInfoItem
                                        label="Created"
                                        value={trip.created_at}
                                    />
                                    <TripInfoItem
                                        label="Trip ID"
                                        value={trip.id}
                                        span2
                                    />
                                    <TripInfoItem
                                        label="Trips index"
                                        value={
                                            <Link
                                                href={urls.index}
                                                className="text-[#2A6FDB] underline"
                                            >
                                                Back to trips list
                                            </Link>
                                        }
                                        span2
                                    />
                                </TripInfoGrid>
                            </TripDetailCard>
                        </>
                    }
                />
            </TripDetailPage>
            {documentDrawer ? (
                <DocumentDrawer
                    open={docsOpen}
                    onOpenChange={setDocsOpen}
                    {...documentDrawer}
                />
            ) : null}

            {pointEntry ? (
                <OwnFleetTripPointEntryDialog
                    entry={pointEntry}
                    subject={tripSubject}
                    movements={movements}
                    reconciliation={reconciliation}
                    options={formOptions}
                    canViewFreight={canViewFreight}
                    onClose={() => setPointEntry(null)}
                />
            ) : null}

            {pointRemoval ? (
                <OwnFleetTripPointRemovalDialog
                    removal={pointRemoval}
                    subject={tripSubject}
                    movements={movements}
                    totalFreight={reconciliation.total_freight}
                    canViewFreight={canViewFreight}
                    onClose={() => setPointRemoval(null)}
                />
            ) : null}

            {expenseForm ? (
                <OwnFleetExpenseConfirmDialog
                    form={expenseForm}
                    subject={tripSubject}
                    options={formOptions}
                    totals={expenseTotals}
                    canViewFreight={canViewFreight}
                    onSuccess={() => expenseForm.reset()}
                    onClose={() => setExpenseForm(null)}
                />
            ) : null}

            {expenseToRemove ? (
                <OwnFleetExpenseRemoveDialog
                    expense={expenseToRemove}
                    subject={tripSubject}
                    url={urls.remove_expense.replace(
                        'EXPENSE_ID',
                        expenseToRemove.id,
                    )}
                    totals={expenseTotals}
                    canViewFreight={canViewFreight}
                    onClose={() => setExpenseToRemove(null)}
                />
            ) : null}

            {movementKind ? (
                <OwnFleetTripMovementDialog
                    kind={movementKind}
                    endpoint={tripMovementEndpoint(
                        urls,
                        movementKind,
                        trip.next_lr_status,
                    )}
                    subject={tripSubject}
                    currentStatusLabel={
                        trip.lr_status_label ?? tripStatusLabel(trip.status)
                    }
                    plan={{
                        plannedStartingOdometer: trip.planned_starting_odometer,
                        expectedDistance: trip.expected_distance,
                        startAtInput: trip.start_at_input,
                        expectedEndAt: trip.expected_end_at,
                        expectedEndAtInput: trip.expected_end_at_input,
                    }}
                    reconciliationReady={reconciliation.completion_ready}
                    onClose={() => setMovementKind(null)}
                />
            ) : null}

            {tripAction === 'cancel' && cancelUrl ? (
                <OwnFleetTripCancelDialog
                    subject={tripSubject}
                    url={cancelUrl}
                    totalExpenses={expenseTotals.total_expenses}
                    onClose={() => setTripAction(null)}
                />
            ) : null}

            {tripAction === 'delete' && destroyUrl ? (
                <OwnFleetTripDeleteDialog
                    subject={tripSubject}
                    url={destroyUrl}
                    totalExpenses={expenseTotals.total_expenses}
                    onClose={() => setTripAction(null)}
                />
            ) : null}
        </>
    );
}
