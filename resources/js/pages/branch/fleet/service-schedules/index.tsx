import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Plus, RotateCcw, Wrench, XCircle } from 'lucide-react';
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

type ScheduleRow = {
    id: string;
    vehicle_id: string;
    vehicle_number: string;
    current_odometer_km: string | null;
    schedule_title: string;
    category_name: string | null;
    task_name: string | null;
    schedule_basis: string;
    interval_days: number | null;
    interval_km: string | null;
    last_service_date: string | null;
    last_service_odometer_km: string | null;
    next_due_date: string | null;
    next_due_odometer_km: string | null;
    status: string;
    status_label: string;
    service_instructions: string | null;
};

type Props = {
    today: string;
    can_schedule: boolean;
    filters: {
        search: string | null;
        vehicle_id: string | null;
        status: string | null;
    };
    schedules: {
        data: ScheduleRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    options: {
        statuses: Array<{ value: string; label: string }>;
        vehicles: Array<{ id: string; registration_number: string }>;
        categories: Array<{ id: string; name: string }>;
        tasks: Array<{
            id: string;
            name: string;
            recommended_interval_days: number | null;
            recommended_interval_km: string | null;
            standard_instructions: string | null;
        }>;
    };
    links: {
        index: string;
        store: string;
        maintenance: string;
    };
};

export default function ServiceSchedulesIndex({
    today,
    can_schedule,
    filters,
    schedules,
    options,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [search, setSearch] = useState(filters.search ?? '');
    const [statusFilter, setStatusFilter] = useState(filters.status ?? '');
    const [vehicleFilter, setVehicleFilter] = useState(
        filters.vehicle_id ?? '',
    );
    const [createOpen, setCreateOpen] = useState(false);
    const [cancelTarget, setCancelTarget] = useState<ScheduleRow | null>(null);

    const form = useForm({
        vehicle_id: options.vehicles[0]?.id ?? '',
        maintenance_category_id: options.categories[0]?.id ?? '',
        maintenance_task_id: '',
        schedule_title: '',
        schedule_basis: 'first_of',
        interval_days: '90',
        interval_km: '10000',
        last_service_date: today,
        last_service_odometer_km: '',
        next_due_date: '',
        next_due_odometer_km: '',
        service_instructions: '',
    });

    const cancelForm = useForm({ cancelled_reason: '' });

    function applyFilter(e: FormEvent) {
        e.preventDefault();
        router.get(
            links.index,
            {
                search: search || undefined,
                status: statusFilter || undefined,
                vehicle_id: vehicleFilter || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    }

    return (
        <AppIndexPage>
            <Head title="Service schedules" />
            {flash?.success ? (
                <p
                    role="status"
                    className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                >
                    {flash.success}
                </p>
            ) : null}

            <AppIndexListCard
                title="Service schedules"
                toolbar={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild size="sm" variant="outline">
                            <Link href={links.maintenance}>
                                <Wrench className="mr-1.5 size-3.5" />
                                Maintenance
                            </Link>
                        </Button>
                        {can_schedule ? (
                            <Button
                                type="button"
                                size="sm"
                                variant="primary"
                                onClick={() => setCreateOpen(true)}
                            >
                                <Plus className="mr-1.5 size-3.5" />
                                New Schedule
                            </Button>
                        ) : null}
                    </div>
                }
            >
                <AppIndexFilters onSubmit={applyFilter}>
                    <Input
                        aria-label="Search schedules"
                        className="h-9 w-full sm:w-52"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search vehicle / schedule"
                    />
                    <select
                        aria-label="Filter by status"
                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm sm:w-44"
                        value={statusFilter}
                        onChange={(e) => setStatusFilter(e.target.value)}
                    >
                        <option value="">All statuses</option>
                        {options.statuses.map((s) => (
                            <option key={s.value} value={s.value}>
                                {s.label}
                            </option>
                        ))}
                    </select>
                    <select
                        aria-label="Filter by vehicle"
                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm sm:w-44"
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
                                <th className="px-3 py-2">Vehicle</th>
                                <th className="px-3 py-2">Schedule / Task</th>
                                <th className="px-3 py-2">
                                    Basis &amp; Interval
                                </th>
                                <th className="px-3 py-2">Next Due Date</th>
                                <th className="px-3 py-2">Next Due Odometer</th>
                                <th className="px-3 py-2">Status</th>
                                <th className="px-3 py-2 text-right">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {schedules.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-3 py-8 text-center text-muted-foreground"
                                    >
                                        No preventive service schedules
                                        configured yet.
                                    </td>
                                </tr>
                            ) : null}
                            {schedules.data.map((row) => (
                                <tr
                                    key={row.id}
                                    className="border-t border-border/60"
                                >
                                    <td className="px-3 py-2">
                                        <p className="font-semibold">
                                            {row.vehicle_number}
                                        </p>
                                        <p className="text-muted-foreground">
                                            Now:{' '}
                                            {row.current_odometer_km
                                                ? `${row.current_odometer_km} km`
                                                : '—'}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2">
                                        <p className="font-medium">
                                            {row.schedule_title}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {row.category_name ?? 'Maintenance'}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2">
                                        <p className="uppercase">
                                            {row.schedule_basis.replace(
                                                '_',
                                                ' ',
                                            )}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {row.interval_days
                                                ? `${row.interval_days}d`
                                                : ''}
                                            {row.interval_days &&
                                            row.interval_km
                                                ? ' / '
                                                : ''}
                                            {row.interval_km
                                                ? `${row.interval_km} km`
                                                : ''}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2">
                                        {row.next_due_date
                                            ? formatDisplayDate(
                                                  row.next_due_date,
                                              )
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {row.next_due_odometer_km
                                            ? `${row.next_due_odometer_km} km`
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                row.status === 'overdue'
                                                    ? 'destructive'
                                                    : row.status === 'due'
                                                      ? 'default'
                                                      : 'outline'
                                            }
                                        >
                                            {row.status_label}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        <div className="flex justify-end gap-1">
                                            <Button
                                                asChild
                                                size="sm"
                                                variant="outline"
                                                className="h-7 px-2 text-xs"
                                            >
                                                <Link
                                                    href={`${links.maintenance}?vehicle_id=${row.vehicle_id}`}
                                                >
                                                    Log Service
                                                </Link>
                                            </Button>
                                            {can_schedule &&
                                            row.status !== 'completed' &&
                                            row.status !== 'cancelled' ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 px-2 text-xs text-destructive hover:text-destructive"
                                                    onClick={() => {
                                                        cancelForm.setData(
                                                            'cancelled_reason',
                                                            '',
                                                        );
                                                        setCancelTarget(row);
                                                    }}
                                                >
                                                    <XCircle className="mr-1 size-3" />{' '}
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
                    meta={schedules.meta}
                    query={filters}
                />
            </AppIndexListCard>

            <Dialog open={createOpen} onOpenChange={setCreateOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Create Vehicle Service Schedule
                        </DialogTitle>
                        <DialogDescription>
                            Configure independent date/km preventive schedule
                            for a vehicle.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(links.store, {
                                preserveScroll: true,
                                onSuccess: () => setCreateOpen(false),
                            });
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Vehicle</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={form.data.vehicle_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'vehicle_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {options.vehicles.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.registration_number}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Schedule Basis</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={form.data.schedule_basis}
                                    onChange={(e) =>
                                        form.setData(
                                            'schedule_basis',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="first_of">
                                        Whichever Occurs First (Date or KM)
                                    </option>
                                    <option value="both">
                                        Both Date &amp; KM
                                    </option>
                                    <option value="date">Date Only</option>
                                    <option value="kilometres">
                                        Kilometres Only
                                    </option>
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Schedule Title</Label>
                                <Input
                                    value={form.data.schedule_title}
                                    onChange={(e) =>
                                        form.setData(
                                            'schedule_title',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="e.g. Engine Oil Change"
                                    required
                                />
                                <InputError
                                    message={form.errors.schedule_title}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Category</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={form.data.maintenance_category_id}
                                    onChange={(e) =>
                                        form.setData(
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
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Interval Days</Label>
                                <NumericInput
                                    integer
                                    min={1}
                                    value={form.data.interval_days}
                                    onChange={(value) =>
                                        form.setData('interval_days', value)
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Interval KM</Label>
                                <NumericInput
                                    decimals={2}
                                    min={1}
                                    value={form.data.interval_km}
                                    onChange={(value) =>
                                        form.setData('interval_km', value)
                                    }
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div className="space-y-1">
                                <Label>Override Next Due Date</Label>
                                <Input
                                    type="date"
                                    value={form.data.next_due_date}
                                    onChange={(e) =>
                                        form.setData(
                                            'next_due_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={form.errors.next_due_date}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Override Next Due Odometer</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={form.data.next_due_odometer_km}
                                    onChange={(value) =>
                                        form.setData(
                                            'next_due_odometer_km',
                                            value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={form.processing}
                            >
                                Save Schedule
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={cancelTarget !== null}
                onOpenChange={(o) => !o && setCancelTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Cancel Schedule — {cancelTarget?.schedule_title}
                        </DialogTitle>
                        <DialogDescription>
                            Provide a reason for cancelling this service
                            schedule.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!cancelTarget) {
                                return;
                            }
                            cancelForm.post(
                                `/fleet/service-schedules/${cancelTarget.id}/cancel`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setCancelTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Cancellation Reason</Label>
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
                                Cancel Schedule
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
