import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CalendarClock,
    CheckCircle2,
    Plus,
    RotateCcw,
    Settings2,
    XCircle,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { TablePagination } from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type MaintenanceRow = {
    id: string;
    record_number: string;
    workflow_mode: string;
    workflow_mode_label: string;
    status: string;
    status_label: string;
    priority: string;
    vehicle_id: string;
    vehicle_number: string;
    category_name: string | null;
    task_name: string | null;
    reported_date: string;
    maintenance_date: string | null;
    completed_date: string | null;
    odometer_km: string;
    closing_odometer_km: string | null;
    work_description: string;
    fault_description: string | null;
    breakdown_location: string | null;
    trip_number: string | null;
    driver_name: string | null;
    vendor_name: string | null;
    vendor_invoice_number: string | null;
    expense_attribution: string;
    payment_status: string;
    parts_cost_total: string | null;
    labour_charges: string | null;
    external_service_charges: string | null;
    other_charges: string | null;
    total_cost: string | null;
    next_service: {
        schedule_title: string;
        next_due_date: string | null;
        next_due_odometer_km: string | null;
    } | null;
    parts: Array<{
        part_name: string;
        part_code: string;
        store_name: string;
        quantity: string;
        total_cost: string;
    }>;
};

type PartRowInput = {
    store_id: string;
    spare_part_id: string;
    quantity: string;
};

type Props = {
    today: string;
    may_see_amounts: boolean;
    can_schedule: boolean;
    can_complete: boolean;
    can_issue_parts: boolean;
    filters: {
        search: string | null;
        workflow_mode: string | null;
        status: string | null;
        vehicle_id: string | null;
    };
    records: {
        data: MaintenanceRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    options: {
        workflow_modes: Array<{ value: string; label: string }>;
        statuses: Array<{ value: string; label: string }>;
        vehicles: Array<{ id: string; registration_number: string }>;
        vehicle_odo_map: Record<
            string,
            { current_odometer_km: string; operational_status: string }
        >;
        categories: Array<{
            id: string;
            code: string;
            name: string;
            is_active: boolean;
        }>;
        tasks: Array<{
            id: string;
            code: string;
            name: string;
            category_id: string | null;
            category_name: string | null;
            expected_labour_amount: string;
            recommended_interval_days: number | null;
            recommended_interval_km: string | null;
            standard_instructions: string | null;
            is_active: boolean;
        }>;
        pending_schedules: Array<{
            id: string;
            vehicle_id: string;
            schedule_title: string;
            maintenance_category_id: string | null;
            maintenance_task_id: string | null;
            interval_days: number | null;
            interval_km: string | null;
            next_due_date: string | null;
            next_due_odometer_km: string | null;
        }>;
        active_trips: Array<{
            id: string;
            trip_number: string;
            vehicle_id: string;
            vehicle_number: string | null;
            driver_party_id: string | null;
        }>;
        stores: Array<{ id: string; store_code: string; name: string }>;
        parts: Array<{
            id: string;
            part_code: string;
            name: string;
            uom: string;
        }>;
        stock_balances: Array<{
            store_id: string;
            spare_part_id: string;
            available_qty: string;
            average_cost: string;
        }>;
        vendors: Array<{ id: string; name: string }>;
        drivers: Array<{ id: string; name: string }>;
        accounts: Array<{ id: string; name: string; account_type: string }>;
        payment_modes: Array<{ id: string; name: string }>;
    };
    links: {
        index: string;
        store: string;
        schedules: string;
        category_store: string;
        task_store: string;
    };
};

export default function MaintenanceIndex({
    today,
    may_see_amounts,
    can_schedule,
    can_complete,
    can_issue_parts,
    filters,
    records,
    options,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [search, setSearch] = useState(filters.search ?? '');
    const [modeFilter, setModeFilter] = useState(filters.workflow_mode ?? '');
    const [statusFilter, setStatusFilter] = useState(filters.status ?? '');
    const [vehicleFilter, setVehicleFilter] = useState(
        filters.vehicle_id ?? '',
    );

    const [entryOpen, setEntryOpen] = useState(false);
    const [confirmSaveOpen, setConfirmSaveOpen] = useState(false);
    const [completeTarget, setCompleteTarget] = useState<MaintenanceRow | null>(
        null,
    );
    const [cancelTarget, setCancelTarget] = useState<MaintenanceRow | null>(
        null,
    );
    const [mastersOpen, setMastersOpen] = useState(false);

    const firstVeh = options.vehicles[0]?.id ?? '';
    const firstVehOdo =
        options.vehicle_odo_map[firstVeh]?.current_odometer_km ?? '0';

    const entryForm = useForm<{
        vehicle_id: string;
        workflow_mode: string;
        priority: string;
        complete_immediately: boolean;
        maintenance_category_id: string;
        maintenance_task_id: string;
        service_schedule_id: string;
        maintenance_date: string;
        odometer_km: string;
        work_description: string;
        fault_description: string;
        breakdown_location: string;
        trip_id: string;
        driver_party_id: string;
        assistance_required: string;
        vendor_party_id: string;
        vendor_invoice_number: string;
        labour_charges: string;
        external_service_charges: string;
        other_charges: string;
        expense_attribution: string;
        payment_status: string;
        paid_amount: string;
        bank_cash_account_id: string;
        parts: PartRowInput[];
        schedule_next_service: boolean;
        next_service: {
            schedule_title: string;
            schedule_basis: string;
            interval_days: string;
            interval_km: string;
            next_due_date: string;
            next_due_odometer_km: string;
            service_instructions: string;
        };
        remarks: string;
        supporting_files: File[];
    }>({
        vehicle_id: firstVeh,
        workflow_mode: 'quick',
        priority: 'normal',
        complete_immediately: true,
        maintenance_category_id: options.categories[0]?.id ?? '',
        maintenance_task_id: '',
        service_schedule_id: '',
        maintenance_date: today,
        odometer_km: firstVehOdo,
        work_description: '',
        fault_description: '',
        breakdown_location: '',
        trip_id: '',
        driver_party_id: '',
        assistance_required: '',
        vendor_party_id: '',
        vendor_invoice_number: '',
        labour_charges: '0',
        external_service_charges: '0',
        other_charges: '0',
        expense_attribution: 'company_direct',
        payment_status: 'paid',
        paid_amount: '0',
        bank_cash_account_id: options.accounts[0]?.id ?? '',
        parts: [],
        schedule_next_service: true,
        next_service: {
            schedule_title: 'Periodic Service',
            schedule_basis: 'first_of',
            interval_days: '90',
            interval_km: '10000',
            next_due_date: '',
            next_due_odometer_km: '',
            service_instructions: '',
        },
        remarks: '',
        supporting_files: [],
    });

    const completeForm = useForm({
        completed_date: today,
        closing_odometer_km: '0',
        downtime_hours: '',
        resolution_notes: '',
        vendor_party_id: '',
        vendor_invoice_number: '',
        labour_charges: '',
        external_service_charges: '',
        other_charges: '',
        payment_status: 'paid',
        paid_amount: '0',
        bank_cash_account_id: options.accounts[0]?.id ?? '',
        schedule_next_service: true,
        next_service: {
            schedule_title: 'Periodic Service',
            schedule_basis: 'first_of',
            interval_days: '90',
            interval_km: '10000',
            next_due_date: '',
            next_due_odometer_km: '',
            service_instructions: '',
        },
    });

    const cancelForm = useForm({
        cancelled_reason: '',
    });

    const catForm = useForm({ name: '', code: '', description: '' });
    const taskForm = useForm({
        name: '',
        maintenance_category_id: options.categories[0]?.id ?? '',
        expected_labour_amount: '0',
        recommended_interval_days: '90',
        recommended_interval_km: '10000',
        standard_instructions: '',
    });

    function applyFilter(e: FormEvent) {
        e.preventDefault();
        router.get(
            links.index,
            {
                search: search || undefined,
                workflow_mode: modeFilter || undefined,
                status: statusFilter || undefined,
                vehicle_id: vehicleFilter || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    }

    function openNewMaintenance(
        mode: 'quick' | 'preventive' | 'corrective' | 'breakdown',
    ) {
        const vid = options.vehicles[0]?.id ?? '';
        const odo = options.vehicle_odo_map[vid]?.current_odometer_km ?? '0';
        entryForm.setData({
            ...entryForm.data,
            vehicle_id: vid,
            workflow_mode: mode,
            priority: mode === 'breakdown' ? 'critical' : 'normal',
            complete_immediately: mode === 'quick',
            odometer_km: odo,
            maintenance_date: today,
            work_description: '',
            fault_description: '',
            breakdown_location: '',
            trip_id: '',
            driver_party_id: '',
            parts: [],
            schedule_next_service: mode === 'quick' || mode === 'preventive',
        });
        setEntryOpen(true);
    }

    function addPartRow() {
        const defaultStore = options.stores[0]?.id ?? '';
        const defaultPart = options.parts[0]?.id ?? '';
        if (!defaultStore || !defaultPart) {
            return;
        }
        entryForm.setData('parts', [
            ...entryForm.data.parts,
            {
                store_id: defaultStore,
                spare_part_id: defaultPart,
                quantity: '1',
            },
        ]);
    }

    function submitConfirmedEntry() {
        entryForm.post(links.store, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setConfirmSaveOpen(false);
                setEntryOpen(false);
            },
        });
    }

    const vehicleSchedules = options.pending_schedules.filter(
        (s) => s.vehicle_id === entryForm.data.vehicle_id,
    );
    const vehicleActiveTrips = options.active_trips.filter(
        (t) => t.vehicle_id === entryForm.data.vehicle_id,
    );

    return (
        <AppIndexPage>
            <Head title="Maintenance & Breakdown Register" />
            {flash?.success ? (
                <p
                    role="status"
                    className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                >
                    {flash.success}
                </p>
            ) : null}

            <AppIndexListCard
                title={`Maintenance Register (${records.meta.total})`}
                titleAs="h1"
                toolbar={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild size="sm" variant="outline">
                            <Link href={links.schedules}>
                                <CalendarClock className="mr-1.5 size-3.5" />
                                Service Schedules
                            </Link>
                        </Button>
                        {can_schedule ? (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => setMastersOpen(true)}
                            >
                                <Settings2 className="mr-1.5 size-3.5" />
                                Categories &amp; Tasks
                            </Button>
                        ) : null}
                        {can_schedule ? (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => openNewMaintenance('breakdown')}
                            >
                                <AlertTriangle className="mr-1.5 size-3.5 text-amber-600" />
                                Report Breakdown
                            </Button>
                        ) : null}
                        {can_complete || can_schedule ? (
                            <Button
                                type="button"
                                size="sm"
                                variant="primary"
                                onClick={() => openNewMaintenance('quick')}
                            >
                                <Plus className="mr-1.5 size-3.5" />
                                Quick Maintenance
                            </Button>
                        ) : null}
                    </div>
                }
            >
                <AppIndexFilters onSubmit={applyFilter}>
                    <div className="min-w-[200px] flex-1 space-y-1">
                        <Label className="text-xs">
                            Search Record / Vehicle / Work
                        </Label>
                        <Input
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="MNT-00001, vehicle, invoice..."
                        />
                    </div>
                    <div className="w-40 space-y-1">
                        <Label className="text-xs">Workflow</Label>
                        <select
                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                            value={modeFilter}
                            onChange={(e) => setModeFilter(e.target.value)}
                        >
                            <option value="">All Workflows</option>
                            {options.workflow_modes.map((m) => (
                                <option key={m.value} value={m.value}>
                                    {m.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="w-40 space-y-1">
                        <Label className="text-xs">Status</Label>
                        <select
                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                            value={statusFilter}
                            onChange={(e) => setStatusFilter(e.target.value)}
                        >
                            <option value="">All Statuses</option>
                            {options.statuses.map((s) => (
                                <option key={s.value} value={s.value}>
                                    {s.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="w-44 space-y-1">
                        <Label className="text-xs">Vehicle</Label>
                        <select
                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                            value={vehicleFilter}
                            onChange={(e) => setVehicleFilter(e.target.value)}
                        >
                            <option value="">All vehicles</option>
                            {options.vehicles.map((v) => (
                                <option key={v.id} value={v.id}>
                                    {v.registration_number}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="flex shrink-0 items-center gap-2">
                        <Button
                            type="submit"
                            size="sm"
                            variant="primary"
                            className="h-9"
                        >
                            Apply
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="h-9"
                            onClick={() =>
                                router.get(links.index, {}, { replace: true })
                            }
                        >
                            <RotateCcw className="size-3.5" />
                            Reset
                        </Button>
                    </div>
                </AppIndexFilters>

                <div className="overflow-x-auto">
                    <table className="w-full border-collapse text-left text-xs">
                        <thead className="bg-muted/40 text-muted-foreground uppercase">
                            <tr>
                                <th className="px-3 py-2">Record &amp; Mode</th>
                                <th className="px-3 py-2">Vehicle &amp; Odo</th>
                                <th className="px-3 py-2">
                                    Work / Fault Summary
                                </th>
                                <th className="px-3 py-2">
                                    Parts &amp; Vendor
                                </th>
                                {may_see_amounts ? (
                                    <th className="px-3 py-2 text-right">
                                        Total Cost
                                    </th>
                                ) : null}
                                <th className="px-3 py-2">Next Service</th>
                                <th className="px-3 py-2">Status</th>
                                <th className="px-3 py-2 text-right">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {records.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={may_see_amounts ? 8 : 7}
                                        className="px-3 py-8 text-center text-muted-foreground"
                                    >
                                        No maintenance records recorded yet.
                                    </td>
                                </tr>
                            ) : null}
                            {records.data.map((row) => (
                                <tr
                                    key={row.id}
                                    className="border-t border-border/60 align-top"
                                >
                                    <td className="px-3 py-2">
                                        <p className="font-semibold">
                                            {row.record_number}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {row.workflow_mode_label}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {formatDisplayDate(
                                                row.maintenance_date ??
                                                    row.reported_date,
                                            )}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2">
                                        <p className="font-semibold">
                                            {row.vehicle_number}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {row.closing_odometer_km ??
                                                row.odometer_km}{' '}
                                            km
                                        </p>
                                        {row.trip_number ? (
                                            <Badge variant="outline">
                                                Trip {row.trip_number}
                                            </Badge>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2">
                                        <p className="font-medium">
                                            {row.category_name ?? 'Maintenance'}
                                        </p>
                                        <p>{row.work_description}</p>
                                        {row.breakdown_location ? (
                                            <p className="text-amber-700">
                                                Loc: {row.breakdown_location}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2">
                                        {row.vendor_name ? (
                                            <p>{row.vendor_name}</p>
                                        ) : (
                                            <p className="text-muted-foreground">
                                                Internal
                                            </p>
                                        )}
                                        {row.parts.length > 0 ? (
                                            <p className="text-muted-foreground">
                                                {row.parts.length} part line(s)
                                                issued
                                            </p>
                                        ) : null}
                                    </td>
                                    {may_see_amounts ? (
                                        <td className="px-3 py-2 text-right font-semibold">
                                            {row.total_cost
                                                ? formatAmount(row.total_cost)
                                                : '—'}
                                        </td>
                                    ) : null}
                                    <td className="px-3 py-2">
                                        {row.next_service ? (
                                            <div>
                                                <p className="font-medium">
                                                    {
                                                        row.next_service
                                                            .schedule_title
                                                    }
                                                </p>
                                                <p className="text-muted-foreground">
                                                    {row.next_service
                                                        .next_due_date
                                                        ? formatDisplayDate(
                                                              row.next_service
                                                                  .next_due_date,
                                                          )
                                                        : ''}
                                                    {row.next_service
                                                        .next_due_odometer_km
                                                        ? ` · ${row.next_service.next_due_odometer_km} km`
                                                        : ''}
                                                </p>
                                            </div>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                —
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                row.status === 'completed'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                        >
                                            {row.status_label}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2">
                                        <div className="flex flex-wrap justify-end gap-1">
                                            {can_complete &&
                                            row.status !== 'completed' &&
                                            row.status !== 'cancelled' ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    className="h-7 px-2 text-xs"
                                                    variant="primary"
                                                    onClick={() => {
                                                        completeForm.setData({
                                                            completed_date:
                                                                today,
                                                            closing_odometer_km:
                                                                row.odometer_km,
                                                            downtime_hours: '',
                                                            resolution_notes:
                                                                '',
                                                            vendor_party_id: '',
                                                            vendor_invoice_number:
                                                                '',
                                                            labour_charges: '',
                                                            external_service_charges:
                                                                '',
                                                            other_charges: '',
                                                            payment_status:
                                                                'paid',
                                                            paid_amount: '0',
                                                            bank_cash_account_id:
                                                                options
                                                                    .accounts[0]
                                                                    ?.id ?? '',
                                                            schedule_next_service: true,
                                                            next_service: {
                                                                schedule_title:
                                                                    row.category_name ??
                                                                    'Periodic Service',
                                                                schedule_basis:
                                                                    'first_of',
                                                                interval_days:
                                                                    '90',
                                                                interval_km:
                                                                    '10000',
                                                                next_due_date:
                                                                    '',
                                                                next_due_odometer_km:
                                                                    '',
                                                                service_instructions:
                                                                    '',
                                                            },
                                                        });
                                                        setCompleteTarget(row);
                                                    }}
                                                >
                                                    <CheckCircle2 className="mr-1 size-3" />
                                                    Complete
                                                </Button>
                                            ) : null}
                                            {can_schedule &&
                                            row.status !== 'cancelled' ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    className="h-7 px-2 text-xs text-destructive hover:text-destructive"
                                                    variant="outline"
                                                    onClick={() => {
                                                        cancelForm.setData(
                                                            'cancelled_reason',
                                                            '',
                                                        );
                                                        setCancelTarget(row);
                                                    }}
                                                >
                                                    <XCircle className="mr-1 size-3" />
                                                    Cancel
                                                </Button>
                                            ) : null}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <TablePagination
                    baseUrl={links.index}
                    meta={records.meta}
                    query={filters}
                />
            </AppIndexListCard>

            {/* Quick / Preventive / Corrective / Breakdown Entry Modal */}
            <Dialog open={entryOpen} onOpenChange={setEntryOpen}>
                <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            Record Vehicle Maintenance / Breakdown
                        </DialogTitle>
                        <DialogDescription>
                            One-screen workflow: enter vehicle details, spare
                            parts, vendor/driver charges, and schedule next
                            service.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            setConfirmSaveOpen(true);
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label required>Workflow Type</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={entryForm.data.workflow_mode}
                                    onChange={(e) => {
                                        const mode = e.target.value;
                                        entryForm.setData({
                                            ...entryForm.data,
                                            workflow_mode: mode,
                                            complete_immediately:
                                                mode === 'quick',
                                            priority:
                                                mode === 'breakdown'
                                                    ? 'critical'
                                                    : 'normal',
                                        });
                                    }}
                                >
                                    <option value="quick">
                                        Quick Maintenance
                                    </option>
                                    <option value="preventive">
                                        Preventive Service
                                    </option>
                                    <option value="corrective">
                                        Corrective Fault
                                    </option>
                                    <option value="breakdown">
                                        Breakdown Repair
                                    </option>
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Vehicle</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={entryForm.data.vehicle_id}
                                    onChange={(e) => {
                                        const vid = e.target.value;
                                        entryForm.setData({
                                            ...entryForm.data,
                                            vehicle_id: vid,
                                            odometer_km:
                                                options.vehicle_odo_map[vid]
                                                    ?.current_odometer_km ??
                                                '0',
                                            service_schedule_id: '',
                                            trip_id: '',
                                        });
                                    }}
                                    required
                                >
                                    {options.vehicles.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.registration_number}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={entryForm.errors.vehicle_id}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label required>Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={entryForm.data.odometer_km}
                                    onChange={(value) =>
                                        entryForm.setData('odometer_km', value)
                                    }
                                    required
                                />
                                <InputError
                                    message={entryForm.errors.odometer_km}
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label required>Date</Label>
                                <Input
                                    type="date"
                                    value={entryForm.data.maintenance_date}
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'maintenance_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Category</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={
                                        entryForm.data.maintenance_category_id
                                    }
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'maintenance_category_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {options.categories
                                        .filter((c) => c.is_active)
                                        .map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.name}
                                            </option>
                                        ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Reusable Package</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={entryForm.data.maintenance_task_id}
                                    onChange={(e) => {
                                        const tid = e.target.value;
                                        const task = options.tasks.find(
                                            (t) => t.id === tid,
                                        );
                                        entryForm.setData({
                                            ...entryForm.data,
                                            maintenance_task_id: tid,
                                            maintenance_category_id:
                                                task?.category_id ??
                                                entryForm.data
                                                    .maintenance_category_id,
                                            labour_charges:
                                                task?.expected_labour_amount ??
                                                entryForm.data.labour_charges,
                                            work_description:
                                                entryForm.data
                                                    .work_description ||
                                                task?.name ||
                                                '',
                                            next_service: {
                                                ...entryForm.data.next_service,
                                                schedule_title:
                                                    task?.name ??
                                                    entryForm.data.next_service
                                                        .schedule_title,
                                                interval_days:
                                                    task?.recommended_interval_days
                                                        ? String(
                                                              task.recommended_interval_days,
                                                          )
                                                        : entryForm.data
                                                              .next_service
                                                              .interval_days,
                                                interval_km:
                                                    task?.recommended_interval_km ??
                                                    entryForm.data.next_service
                                                        .interval_km,
                                            },
                                        });
                                    }}
                                >
                                    <option value="">Custom / Manual</option>
                                    {options.tasks
                                        .filter((t) => t.is_active)
                                        .map((t) => (
                                            <option key={t.id} value={t.id}>
                                                {t.name}
                                            </option>
                                        ))}
                                </select>
                            </div>
                        </div>

                        {vehicleSchedules.length > 0 ? (
                            <div className="space-y-1">
                                <Label>
                                    Linked Service Schedule (Optional)
                                </Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={entryForm.data.service_schedule_id}
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'service_schedule_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        Not linked to an existing schedule
                                    </option>
                                    {vehicleSchedules.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.schedule_title} (Due:{' '}
                                            {s.next_due_date ?? 'N/A'} /{' '}
                                            {s.next_due_odometer_km ?? 'N/A'}{' '}
                                            km)
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}

                        <div className="space-y-1">
                            <Label required>Work / Service Description</Label>
                            <Input
                                value={entryForm.data.work_description}
                                onChange={(e) =>
                                    entryForm.setData(
                                        'work_description',
                                        e.target.value,
                                    )
                                }
                                placeholder="e.g. Engine oil & oil filter service, brake pad check"
                                required
                            />
                            <InputError
                                message={entryForm.errors.work_description}
                            />
                        </div>

                        {entryForm.data.workflow_mode === 'breakdown' ||
                        entryForm.data.workflow_mode === 'corrective' ? (
                            <div className="grid grid-cols-2 gap-3 rounded-md border border-amber-200 bg-amber-50/50 p-2.5">
                                <div className="space-y-1">
                                    <Label className="text-xs">
                                        Breakdown Location
                                    </Label>
                                    <Input
                                        value={
                                            entryForm.data.breakdown_location
                                        }
                                        onChange={(e) =>
                                            entryForm.setData(
                                                'breakdown_location',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Highway / KM marker..."
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label className="text-xs">
                                        Active Trip (Non-Cancelling)
                                    </Label>
                                    <select
                                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                        value={entryForm.data.trip_id}
                                        onChange={(e) => {
                                            const tid = e.target.value;
                                            const tr = vehicleActiveTrips.find(
                                                (t) => t.id === tid,
                                            );
                                            entryForm.setData({
                                                ...entryForm.data,
                                                trip_id: tid,
                                                driver_party_id:
                                                    tr?.driver_party_id ??
                                                    entryForm.data
                                                        .driver_party_id,
                                                expense_attribution: tid
                                                    ? 'trip_attributed'
                                                    : entryForm.data
                                                          .expense_attribution,
                                            });
                                        }}
                                    >
                                        <option value="">No Active Trip</option>
                                        {vehicleActiveTrips.map((t) => (
                                            <option key={t.id} value={t.id}>
                                                {t.trip_number}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        ) : null}

                        {/* Spare Parts Used */}
                        {can_issue_parts ? (
                            <div className="space-y-2 rounded-md border border-border p-2.5">
                                <div className="flex items-center justify-between">
                                    <span className="text-xs font-semibold">
                                        Direct Spare Parts Used (Weighted-Avg
                                        Store Issue)
                                    </span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="h-7 px-2 text-xs"
                                        onClick={addPartRow}
                                    >
                                        <Plus className="mr-1 size-3" /> Add
                                        Part
                                    </Button>
                                </div>
                                {entryForm.data.parts.length > 0 ? (
                                    <div className="grid grid-cols-12 gap-2">
                                        <Label
                                            required
                                            className="col-span-4 text-xs"
                                        >
                                            Store
                                        </Label>
                                        <Label
                                            required
                                            className="col-span-5 text-xs"
                                        >
                                            Spare Part
                                        </Label>
                                        <Label
                                            required
                                            className="col-span-2 text-xs"
                                        >
                                            Qty
                                        </Label>
                                    </div>
                                ) : null}
                                {entryForm.data.parts.map((row, idx) => (
                                    <div
                                        key={idx}
                                        className="grid grid-cols-12 gap-2"
                                    >
                                        <select
                                            aria-label="Part store"
                                            required
                                            className="col-span-4 h-8 rounded border border-input bg-background px-1.5 text-xs"
                                            value={row.store_id}
                                            onChange={(e) => {
                                                const next = [
                                                    ...entryForm.data.parts,
                                                ];
                                                next[idx] = {
                                                    ...row,
                                                    store_id: e.target.value,
                                                };
                                                entryForm.setData(
                                                    'parts',
                                                    next,
                                                );
                                            }}
                                        >
                                            {options.stores.map((s) => (
                                                <option key={s.id} value={s.id}>
                                                    {s.name}
                                                </option>
                                            ))}
                                        </select>
                                        <select
                                            aria-label="Spare part"
                                            required
                                            className="col-span-5 h-8 rounded border border-input bg-background px-1.5 text-xs"
                                            value={row.spare_part_id}
                                            onChange={(e) => {
                                                const next = [
                                                    ...entryForm.data.parts,
                                                ];
                                                next[idx] = {
                                                    ...row,
                                                    spare_part_id:
                                                        e.target.value,
                                                };
                                                entryForm.setData(
                                                    'parts',
                                                    next,
                                                );
                                            }}
                                        >
                                            {options.parts.map((p) => (
                                                <option key={p.id} value={p.id}>
                                                    {p.part_code} · {p.name}
                                                </option>
                                            ))}
                                        </select>
                                        <NumericInput
                                            decimals={3}
                                            min={0.001}
                                            className="col-span-2 h-8 text-xs"
                                            aria-label="Part quantity"
                                            required
                                            value={row.quantity}
                                            onChange={(value) => {
                                                const next = [
                                                    ...entryForm.data.parts,
                                                ];
                                                next[idx] = {
                                                    ...row,
                                                    quantity: value,
                                                };
                                                entryForm.setData(
                                                    'parts',
                                                    next,
                                                );
                                            }}
                                        />
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="col-span-1 h-8 px-1 text-destructive"
                                            onClick={() =>
                                                entryForm.setData(
                                                    'parts',
                                                    entryForm.data.parts.filter(
                                                        (_, i) => i !== idx,
                                                    ),
                                                )
                                            }
                                        >
                                            ×
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        ) : null}

                        {/* Vendor & Charges */}
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    External Vendor
                                </Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-xs"
                                    value={entryForm.data.vendor_party_id}
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'vendor_party_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">Internal Workshop</option>
                                    {options.vendors.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    Labour Charges
                                </Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={entryForm.data.labour_charges}
                                    onChange={(value) =>
                                        entryForm.setData(
                                            'labour_charges',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    External Service
                                </Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={
                                        entryForm.data.external_service_charges
                                    }
                                    onChange={(value) =>
                                        entryForm.setData(
                                            'external_service_charges',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">Other Charges</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={entryForm.data.other_charges}
                                    onChange={(value) =>
                                        entryForm.setData(
                                            'other_charges',
                                            value,
                                        )
                                    }
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    Expense Attribution
                                </Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-xs"
                                    value={entryForm.data.expense_attribution}
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'expense_attribution',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="company_direct">
                                        Company Direct
                                    </option>
                                    <option value="vendor_credit">
                                        Vendor Payable / Credit
                                    </option>
                                    <option value="driver_paid">
                                        Paid by Driver (Advance Settlement)
                                    </option>
                                    <option value="trip_attributed">
                                        Trip Attributed
                                    </option>
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    Vendor Invoice No.
                                </Label>
                                <Input
                                    value={entryForm.data.vendor_invoice_number}
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'vendor_invoice_number',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    Invoice / Photo Upload
                                </Label>
                                <Input
                                    type="file"
                                    multiple
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'supporting_files',
                                            Array.from(e.target.files ?? []),
                                        )
                                    }
                                />
                            </div>
                        </div>

                        {entryForm.data.expense_attribution ===
                        'driver_paid' ? (
                            <div className="space-y-1">
                                <Label required className="text-xs">
                                    Driver
                                </Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={entryForm.data.driver_party_id}
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'driver_party_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    <option value="">Select driver...</option>
                                    {options.drivers.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}

                        {/* Complete & Mandatory Next Service Prompt */}
                        <div className="space-y-2 rounded-md border border-border bg-muted/20 p-3">
                            <label className="flex items-center gap-2 text-xs font-medium">
                                <input
                                    type="checkbox"
                                    checked={
                                        entryForm.data.complete_immediately
                                    }
                                    onChange={(e) =>
                                        entryForm.setData(
                                            'complete_immediately',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Mark Maintenance Completed Immediately
                                (otherwise keeps vehicle Under Maintenance /
                                Breakdown)
                            </label>

                            {entryForm.data.complete_immediately ? (
                                <div className="space-y-2 border-t border-border/60 pt-2">
                                    <label className="flex items-center gap-2 text-xs font-semibold text-primary">
                                        <input
                                            type="checkbox"
                                            checked={
                                                entryForm.data
                                                    .schedule_next_service
                                            }
                                            onChange={(e) =>
                                                entryForm.setData(
                                                    'schedule_next_service',
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Schedule Next Service? (Yes / No)
                                    </label>
                                    {entryForm.data.schedule_next_service ? (
                                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                            <div className="space-y-1">
                                                <Label className="text-xs">
                                                    Next Service Title
                                                </Label>
                                                <Input
                                                    value={
                                                        entryForm.data
                                                            .next_service
                                                            .schedule_title
                                                    }
                                                    onChange={(e) =>
                                                        entryForm.setData(
                                                            'next_service',
                                                            {
                                                                ...entryForm
                                                                    .data
                                                                    .next_service,
                                                                schedule_title:
                                                                    e.target
                                                                        .value,
                                                            },
                                                        )
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label className="text-xs">
                                                    Interval Days
                                                </Label>
                                                <NumericInput
                                                    integer
                                                    min={1}
                                                    value={
                                                        entryForm.data
                                                            .next_service
                                                            .interval_days
                                                    }
                                                    onChange={(value) =>
                                                        entryForm.setData(
                                                            'next_service',
                                                            {
                                                                ...entryForm
                                                                    .data
                                                                    .next_service,
                                                                interval_days:
                                                                    value,
                                                            },
                                                        )
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label className="text-xs">
                                                    Interval KM
                                                </Label>
                                                <NumericInput
                                                    decimals={2}
                                                    min={1}
                                                    value={
                                                        entryForm.data
                                                            .next_service
                                                            .interval_km
                                                    }
                                                    onChange={(value) =>
                                                        entryForm.setData(
                                                            'next_service',
                                                            {
                                                                ...entryForm
                                                                    .data
                                                                    .next_service,
                                                                interval_km:
                                                                    value,
                                                            },
                                                        )
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label className="text-xs">
                                                    Or Exact Due Date
                                                </Label>
                                                <Input
                                                    type="date"
                                                    value={
                                                        entryForm.data
                                                            .next_service
                                                            .next_due_date
                                                    }
                                                    onChange={(e) =>
                                                        entryForm.setData(
                                                            'next_service',
                                                            {
                                                                ...entryForm
                                                                    .data
                                                                    .next_service,
                                                                next_due_date:
                                                                    e.target
                                                                        .value,
                                                            },
                                                        )
                                                    }
                                                />
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEntryOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={entryForm.processing}
                            >
                                Review &amp; Save
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* One-Confirmation Save Modal (§47) */}
            <Dialog open={confirmSaveOpen} onOpenChange={setConfirmSaveOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Confirm Maintenance Record</DialogTitle>
                        <DialogDescription>
                            Verify parts issue, charges, vehicle availability
                            update, and next-service schedule before saving.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5 text-xs">
                        <p>
                            <strong>Workflow:</strong>{' '}
                            {entryForm.data.workflow_mode.toUpperCase()}
                        </p>
                        <p>
                            <strong>Odometer:</strong>{' '}
                            {entryForm.data.odometer_km} km
                        </p>
                        <p>
                            <strong>Spare Part Lines:</strong>{' '}
                            {entryForm.data.parts.length}
                        </p>
                        <p>
                            <strong>Completion:</strong>{' '}
                            {entryForm.data.complete_immediately
                                ? 'Complete immediately'
                                : 'Keep Open (Vehicle marked Under Maintenance/Breakdown)'}
                        </p>
                        {entryForm.data.complete_immediately &&
                        entryForm.data.schedule_next_service ? (
                            <p>
                                <strong>Next Service:</strong> Scheduled (+
                                {entryForm.data.next_service.interval_days ||
                                    '—'}
                                d / +
                                {entryForm.data.next_service.interval_km || '—'}{' '}
                                km)
                            </p>
                        ) : null}
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setConfirmSaveOpen(false)}
                        >
                            Back
                        </Button>
                        <Button
                            type="button"
                            variant="primary"
                            disabled={entryForm.processing}
                            onClick={submitConfirmedEntry}
                        >
                            Confirm &amp; Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Complete Open Maintenance Modal + Next Service Prompt (§52) */}
            <Dialog
                open={completeTarget !== null}
                onOpenChange={(o) => !o && setCompleteTarget(null)}
            >
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Complete Maintenance —{' '}
                            {completeTarget?.record_number}
                        </DialogTitle>
                        <DialogDescription>
                            Finalize completion odometer, closing costs, restore
                            vehicle availability, and schedule next service.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!completeTarget) {
                                return;
                            }
                            completeForm.post(
                                `/fleet/maintenance/${completeTarget.id}/complete`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setCompleteTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Completion Date</Label>
                                <Input
                                    type="date"
                                    value={completeForm.data.completed_date}
                                    onChange={(e) =>
                                        completeForm.setData(
                                            'completed_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label required>Closing Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={
                                        completeForm.data.closing_odometer_km
                                    }
                                    onChange={(value) =>
                                        completeForm.setData(
                                            'closing_odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label>Resolution Notes</Label>
                            <Input
                                value={completeForm.data.resolution_notes}
                                onChange={(e) =>
                                    completeForm.setData(
                                        'resolution_notes',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="space-y-2 rounded-md border border-border bg-muted/20 p-3">
                            <label className="flex items-center gap-2 text-xs font-semibold text-primary">
                                <input
                                    type="checkbox"
                                    checked={
                                        completeForm.data.schedule_next_service
                                    }
                                    onChange={(e) =>
                                        completeForm.setData(
                                            'schedule_next_service',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Schedule Next Service? (Yes / No)
                            </label>
                            {completeForm.data.schedule_next_service ? (
                                <div className="grid grid-cols-3 gap-2">
                                    <div className="space-y-1">
                                        <Label className="text-xs">Title</Label>
                                        <Input
                                            value={
                                                completeForm.data.next_service
                                                    .schedule_title
                                            }
                                            onChange={(e) =>
                                                completeForm.setData(
                                                    'next_service',
                                                    {
                                                        ...completeForm.data
                                                            .next_service,
                                                        schedule_title:
                                                            e.target.value,
                                                    },
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-xs">
                                            Interval Days
                                        </Label>
                                        <NumericInput
                                            integer
                                            min={1}
                                            value={
                                                completeForm.data.next_service
                                                    .interval_days
                                            }
                                            onChange={(value) =>
                                                completeForm.setData(
                                                    'next_service',
                                                    {
                                                        ...completeForm.data
                                                            .next_service,
                                                        interval_days: value,
                                                    },
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-xs">
                                            Interval KM
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={1}
                                            value={
                                                completeForm.data.next_service
                                                    .interval_km
                                            }
                                            onChange={(value) =>
                                                completeForm.setData(
                                                    'next_service',
                                                    {
                                                        ...completeForm.data
                                                            .next_service,
                                                        interval_km: value,
                                                    },
                                                )
                                            }
                                        />
                                    </div>
                                </div>
                            ) : null}
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCompleteTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={completeForm.processing}
                            >
                                Complete &amp; Release Vehicle
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Cancel Maintenance Dialog */}
            <Dialog
                open={cancelTarget !== null}
                onOpenChange={(o) => !o && setCancelTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Cancel Maintenance — {cancelTarget?.record_number}
                        </DialogTitle>
                        <DialogDescription>
                            Reverses any direct spare parts issued back into
                            store inventory at original issue valuation.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!cancelTarget) {
                                return;
                            }
                            cancelForm.post(
                                `/fleet/maintenance/${cancelTarget.id}/cancel`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setCancelTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>
                                Mandatory Cancellation Remark
                            </Label>
                            <Input
                                value={cancelForm.data.cancelled_reason}
                                onChange={(e) =>
                                    cancelForm.setData(
                                        'cancelled_reason',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCancelTarget(null)}
                            >
                                Back
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={cancelForm.processing}
                            >
                                Confirm Cancellation
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Categories & Reusable  Masters Dialog */}
            <Dialog open={mastersOpen} onOpenChange={setMastersOpen}>
                <DialogContent className="max-w-xl">
                    <DialogHeader>
                        <DialogTitle>
                            Maintenance Categories &amp; Reusable Service Tasks
                        </DialogTitle>
                        <DialogDescription>
                            Configure categories and reusable service packages
                            (with optional suggested intervals).
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                catForm.post(links.category_store, {
                                    preserveScroll: true,
                                    onSuccess: () =>
                                        catForm.reset(
                                            'name',
                                            'code',
                                            'description',
                                        ),
                                });
                            }}
                            className="flex flex-wrap items-end gap-2"
                        >
                            <div className="flex-1 space-y-1">
                                <Label required className="text-xs">
                                    New Category Name
                                </Label>
                                <Input
                                    value={catForm.data.name}
                                    onChange={(e) =>
                                        catForm.setData('name', e.target.value)
                                    }
                                    required
                                />
                            </div>
                            <Button
                                type="submit"
                                size="sm"
                                variant="secondary"
                                disabled={catForm.processing}
                            >
                                Add Category
                            </Button>
                        </form>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                taskForm.post(links.task_store, {
                                    preserveScroll: true,
                                    onSuccess: () =>
                                        taskForm.reset(
                                            'name',
                                            'standard_instructions',
                                        ),
                                });
                            }}
                            className="grid grid-cols-2 gap-2 rounded-md border border-border p-3"
                        >
                            <div className="space-y-1">
                                <Label required className="text-xs">
                                    Task Package Name
                                </Label>
                                <Input
                                    value={taskForm.data.name}
                                    onChange={(e) =>
                                        taskForm.setData('name', e.target.value)
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">Category</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-xs"
                                    value={
                                        taskForm.data.maintenance_category_id
                                    }
                                    onChange={(e) =>
                                        taskForm.setData(
                                            'maintenance_category_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {options.categories.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">
                                    Suggested Days
                                </Label>
                                <NumericInput
                                    integer
                                    min={1}
                                    value={
                                        taskForm.data.recommended_interval_days
                                    }
                                    onChange={(value) =>
                                        taskForm.setData(
                                            'recommended_interval_days',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label className="text-xs">Suggested KM</Label>
                                <NumericInput
                                    decimals={2}
                                    min={1}
                                    value={
                                        taskForm.data.recommended_interval_km
                                    }
                                    onChange={(value) =>
                                        taskForm.setData(
                                            'recommended_interval_km',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div className="col-span-2 flex justify-end">
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="primary"
                                    disabled={taskForm.processing}
                                >
                                    Add Task Package
                                </Button>
                            </div>
                        </form>
                    </div>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
