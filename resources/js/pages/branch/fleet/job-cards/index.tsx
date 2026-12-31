import { Head, Link, router, useForm } from '@inertiajs/react';
import { Plus, RotateCcw } from 'lucide-react';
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
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type JobCardRow = {
    id: string;
    job_card_number: string;
    status: string;
    status_label: string;
    priority: string;
    vehicle_number: string;
    workshop_name: string;
    start_date: string;
    actual_total_cost: string | null;
    show_url: string;
};

type Props = {
    today: string;
    can_create: boolean;
    may_see_amounts: boolean;
    filters: {
        search: string | null;
        status: string | null;
        vehicle_id: string | null;
        workshop_id: string | null;
    };
    job_cards: {
        data: JobCardRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    options: {
        statuses: Array<{ value: string; label: string }>;
        vehicles: Array<{
            id: string;
            registration_number?: string;
            name?: string;
        }>;
        workshops: Array<{ id: string; name: string; workshop_type: string }>;
        categories: Array<{ id: string; name: string }>;
    };
    links: {
        index: string;
        store: string;
        workshops: string;
    };
};

export default function JobCardsIndex({
    today,
    can_create,
    may_see_amounts,
    filters,
    job_cards,
    options,
    links,
}: Props) {
    const [open, setOpen] = useState(false);
    const filterForm = useForm({
        search: filters.search ?? '',
        status: filters.status ?? '',
        vehicle_id: filters.vehicle_id ?? '',
        workshop_id: filters.workshop_id ?? '',
    });
    const createForm = useForm({
        vehicle_id: '',
        workshop_id: '',
        workflow_type: 'corrective',
        priority: 'normal',
        maintenance_category_id: '',
        reported_issues: '',
        opening_odometer_km: '',
        start_date: today,
        assigned_to_name: '',
        expected_completion_date: '',
    });

    const applyFilter = (e: FormEvent) => {
        e.preventDefault();
        filterForm.get(links.index, { preserveState: true });
    };

    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        createForm.post(links.store, {
            onSuccess: () => {
                createForm.reset();
                setOpen(false);
            },
        });
    };

    return (
        <AppIndexPage>
            <Head title="Job Cards" />
            <AppIndexListCard
                title="Job Cards"
                toolbar={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.workshops}>Workshops</Link>
                        </Button>
                        {can_create ? (
                            <Button
                                size="sm"
                                onClick={() => setOpen(true)}
                                data-testid="job-card-create"
                            >
                                <Plus className="mr-1 size-4" />
                                Create Job Card
                            </Button>
                        ) : null}
                    </div>
                }
            >
                <AppIndexFilters onSubmit={applyFilter}>
                    <Input
                        aria-label="Search job cards"
                        className="h-9 w-full sm:w-52"
                        placeholder="Search JC / vehicle / issue"
                        value={filterForm.data.search}
                        onChange={(e) =>
                            filterForm.setData('search', e.target.value)
                        }
                    />
                    <select
                        aria-label="Filter by status"
                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm sm:w-44"
                        value={filterForm.data.status}
                        onChange={(e) =>
                            filterForm.setData('status', e.target.value)
                        }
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
                        value={filterForm.data.vehicle_id}
                        onChange={(e) =>
                            filterForm.setData('vehicle_id', e.target.value)
                        }
                    >
                        <option value="">All vehicles</option>
                        {options.vehicles.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.registration_number ?? v.name}
                            </option>
                        ))}
                    </select>
                    <select
                        aria-label="Filter by workshop"
                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm sm:w-44"
                        value={filterForm.data.workshop_id}
                        onChange={(e) =>
                            filterForm.setData('workshop_id', e.target.value)
                        }
                    >
                        <option value="">All workshops</option>
                        {options.workshops.map((w) => (
                            <option key={w.id} value={w.id}>
                                {w.name}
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
                {job_cards.data.length === 0 ? (
                    <p className="px-4 py-8 text-center text-sm text-muted-foreground">
                        No job cards yet.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[800px] text-sm">
                            <thead className="bg-muted/40 text-left text-xs tracking-wide text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-3 py-2">Job Card</th>
                                    <th className="px-3 py-2">Vehicle</th>
                                    <th className="px-3 py-2">Workshop</th>
                                    <th className="px-3 py-2">Start</th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="px-3 py-2 text-right">
                                        Total
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {job_cards.data.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="border-t"
                                        data-testid={`job-card-row-${row.job_card_number}`}
                                    >
                                        <td className="px-3 py-2">
                                            <Link
                                                href={row.show_url}
                                                className="font-medium text-primary underline-offset-2 hover:underline"
                                            >
                                                {row.job_card_number}
                                            </Link>
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.vehicle_number}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.workshop_name}
                                        </td>
                                        <td className="px-3 py-2">
                                            {formatDisplayDate(row.start_date)}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge variant="secondary">
                                                {row.status_label}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {may_see_amounts
                                                ? formatAmount(
                                                      row.actual_total_cost,
                                                  )
                                                : '—'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <TablePagination
                    baseUrl={links.index}
                    meta={job_cards.meta}
                    query={{
                        search: filters.search ?? undefined,
                        status: filters.status ?? undefined,
                        vehicle_id: filters.vehicle_id ?? undefined,
                        workshop_id: filters.workshop_id ?? undefined,
                    }}
                />
            </AppIndexListCard>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-xl">
                    <DialogHeader>
                        <DialogTitle>Create Job Card</DialogTitle>
                    </DialogHeader>
                    <form className="space-y-3" onSubmit={submitCreate}>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label required>Vehicle</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.vehicle_id}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'vehicle_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    data-testid="job-card-vehicle"
                                >
                                    <option value="">Select vehicle</option>
                                    {options.vehicles.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.registration_number ?? v.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={createForm.errors.vehicle_id}
                                />
                            </div>
                            <div>
                                <Label required>Workshop</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    value={createForm.data.workshop_id}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'workshop_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    data-testid="job-card-workshop"
                                >
                                    <option value="">Select workshop</option>
                                    {options.workshops.map((w) => (
                                        <option key={w.id} value={w.id}>
                                            {w.name}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={createForm.errors.workshop_id}
                                />
                            </div>
                        </div>
                        <div>
                            <Label required>Reported Issues</Label>
                            <textarea
                                className="min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                value={createForm.data.reported_issues}
                                onChange={(e) =>
                                    createForm.setData(
                                        'reported_issues',
                                        e.target.value,
                                    )
                                }
                                required
                                data-testid="job-card-issues"
                            />
                            <InputError
                                message={createForm.errors.reported_issues}
                            />
                        </div>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div>
                                <Label required>Opening Odo</Label>
                                <NumericInput
                                    decimals={1}
                                    value={createForm.data.opening_odometer_km}
                                    onChange={(value) =>
                                        createForm.setData(
                                            'opening_odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                    data-testid="job-card-odo"
                                />
                            </div>
                            <div>
                                <Label>Start Date</Label>
                                <Input
                                    type="date"
                                    value={createForm.data.start_date}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'start_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div>
                                <Label>Assigned To</Label>
                                <Input
                                    value={createForm.data.assigned_to_name}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'assigned_to_name',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={createForm.processing}
                                data-testid="job-card-save"
                            >
                                Create
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
