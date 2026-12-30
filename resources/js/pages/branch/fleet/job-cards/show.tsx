import { Head, router, useForm } from '@inertiajs/react';
import {
    CheckCircle2,
    Download,
    Play,
    Plus,
    Printer,
    XCircle,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { AppBackButton } from '@/components/app-back-button';
import { AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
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

type Props = {
    today: string;
    may_see_amounts: boolean;
    can_manage: boolean;
    can_complete: boolean;
    can_issue_parts: boolean;
    job_card: {
        id: string;
        job_card_number: string;
        status: string;
        status_label: string;
        vehicle_number: string;
        workshop_name: string;
        reported_issues: string;
        start_date: string;
        opening_odometer_km: string;
        closing_odometer_km: string | null;
        actual_parts_cost: string | null;
        actual_internal_labour_cost: string | null;
        actual_external_service_cost: string | null;
        actual_other_cost: string | null;
        actual_total_cost: string | null;
        is_financially_finalized: boolean;
        next_service: {
            schedule_title: string;
            next_due_date: string | null;
            next_due_odometer_km: string | null;
        } | null;
        tasks: Array<{
            id: string;
            sequence_no: number;
            task_title: string;
            status: string;
            status_label: string;
            actual_work_done: string | null;
        }>;
        parts: Array<{
            id: string;
            part_code: string;
            part_name: string;
            store_name: string;
            issued_qty: string;
            returned_qty: string;
            consumed_qty: string;
            total_cost: string | null;
        }>;
        labour: Array<{
            id: string;
            charge_type: string;
            description: string;
            actual_amount: string;
            is_estimated_only: boolean;
        }>;
        asset_operations: Array<{
            id: string;
            summary: string;
            asset_domain: string;
            operation_type: string;
        }>;
    };
    options: {
        tasks: Array<{
            id: string;
            name: string;
            standard_instructions: string | null;
        }>;
        stores: Array<{ id: string; name: string; store_code: string }>;
        parts: Array<{ id: string; part_code: string; name: string }>;
        stock_balances: Array<{
            store_id: string;
            spare_part_id: string;
            available_qty: string;
            average_cost: string;
        }>;
        accounts: Array<{ id: string; name: string; account_type: string }>;
    };
    links: {
        index: string;
        start: string;
        tasks: string;
        parts: string;
        labour: string;
        complete: string;
        cancel: string;
        print: string;
        pdf: string;
    };
};

export default function JobCardShow({
    today,
    may_see_amounts,
    can_manage,
    can_complete,
    can_issue_parts,
    job_card,
    options,
    links,
}: Props) {
    const [completeOpen, setCompleteOpen] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);

    const taskForm = useForm({
        task_title: '',
        maintenance_task_id: '',
        instructions: '',
    });
    const partForm = useForm({
        store_id: '',
        spare_part_id: '',
        quantity: '1',
        reserve_only: false,
    });
    const labourForm = useForm({
        charge_type: 'external_service',
        description: '',
        actual_amount: '',
        estimated_amount: '',
        is_estimated_only: false,
    });
    const completeForm = useForm({
        completed_date: today,
        closing_odometer_km: job_card.opening_odometer_km,
        schedule_next_service: true,
        next_service: {
            schedule_title: 'Next Service',
            schedule_basis: 'first_of',
            interval_days: '90',
            interval_km: '10000',
        },
        completion_remarks: '',
        paid_amount: '',
        bank_cash_account_id: '',
    });
    const cancelForm = useForm({ cancelled_reason: '' });

    const isOpen =
        !['completed', 'cancelled'].includes(job_card.status) &&
        !job_card.is_financially_finalized;

    const addTask = (e: FormEvent) => {
        e.preventDefault();
        taskForm.post(links.tasks, {
            preserveScroll: true,
            onSuccess: () => taskForm.reset(),
        });
    };
    const addPart = (e: FormEvent) => {
        e.preventDefault();
        partForm.post(links.parts, {
            preserveScroll: true,
            onSuccess: () => partForm.reset('quantity'),
        });
    };
    const addLabour = (e: FormEvent) => {
        e.preventDefault();
        labourForm.post(links.labour, {
            preserveScroll: true,
            onSuccess: () => labourForm.reset(),
        });
    };

    return (
        <AppIndexPage>
            <Head title={`Job Card ${job_card.job_card_number}`} />
            <div className="app-page-header mb-3">
                <div>
                    <h1 className="text-lg font-semibold">
                        Job Card {job_card.job_card_number}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {job_card.vehicle_number} · {job_card.workshop_name}
                    </p>
                </div>
                <div className="app-page-header__actions">
                    <Button asChild variant="outline" size="sm">
                        <a href={links.print} data-testid="job-card-print">
                            <Printer className="mr-1 size-4" />
                            Print
                        </a>
                    </Button>
                    <Button asChild variant="outline" size="sm">
                        <a href={links.pdf} data-testid="job-card-pdf">
                            <Download className="mr-1 size-4" />
                            PDF
                        </a>
                    </Button>
                    {can_manage && job_card.status === 'pending' ? (
                        <Button
                            size="sm"
                            onClick={() =>
                                router.post(
                                    links.start,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                            data-testid="job-card-start"
                        >
                            <Play className="mr-1 size-4" />
                            Start Work
                        </Button>
                    ) : null}
                    {can_complete && isOpen ? (
                        <Button
                            size="sm"
                            onClick={() => setCompleteOpen(true)}
                            data-testid="job-card-complete-open"
                        >
                            <CheckCircle2 className="mr-1 size-4" />
                            Complete
                        </Button>
                    ) : null}
                    {can_manage && isOpen ? (
                        <Button
                            size="sm"
                            variant="destructive"
                            onClick={() => setCancelOpen(true)}
                        >
                            <XCircle className="mr-1 size-4" />
                            Cancel
                        </Button>
                    ) : null}
                    <AppBackButton href={links.index} />
                </div>
            </div>

            <div className="grid gap-4 lg:grid-cols-3">
                <div className="space-y-3 rounded-lg border p-4 lg:col-span-2">
                    <div className="flex items-center gap-2">
                        <Badge>{job_card.status_label}</Badge>
                        <span className="text-sm text-muted-foreground">
                            Started {formatDisplayDate(job_card.start_date)} ·
                            Odo {job_card.opening_odometer_km} km
                        </span>
                    </div>
                    <p className="text-sm whitespace-pre-wrap">
                        {job_card.reported_issues}
                    </p>
                    {job_card.next_service ? (
                        <p className="text-sm text-emerald-700">
                            Next service: {job_card.next_service.schedule_title}
                            {job_card.next_service.next_due_date
                                ? ` on ${formatDisplayDate(job_card.next_service.next_due_date)}`
                                : ''}
                            {job_card.next_service.next_due_odometer_km
                                ? ` / ${job_card.next_service.next_due_odometer_km} km`
                                : ''}
                        </p>
                    ) : null}
                </div>
                <div className="space-y-2 rounded-lg border p-4 text-sm">
                    <div className="flex justify-between">
                        <span>Parts</span>
                        <span>
                            {may_see_amounts
                                ? formatAmount(job_card.actual_parts_cost)
                                : '—'}
                        </span>
                    </div>
                    <div className="flex justify-between">
                        <span>Internal Labour</span>
                        <span>
                            {may_see_amounts
                                ? formatAmount(
                                      job_card.actual_internal_labour_cost,
                                  )
                                : '—'}
                        </span>
                    </div>
                    <div className="flex justify-between">
                        <span>External</span>
                        <span>
                            {may_see_amounts
                                ? formatAmount(
                                      job_card.actual_external_service_cost,
                                  )
                                : '—'}
                        </span>
                    </div>
                    <div className="flex justify-between font-semibold">
                        <span>Total</span>
                        <span data-testid="job-card-total">
                            {may_see_amounts
                                ? formatAmount(job_card.actual_total_cost)
                                : '—'}
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-4 grid gap-4 lg:grid-cols-2">
                <section className="rounded-lg border p-4">
                    <h3 className="mb-3 font-medium">Tasks</h3>
                    <ul className="mb-3 space-y-2 text-sm">
                        {job_card.tasks.map((t) => (
                            <li
                                key={t.id}
                                className="flex items-center justify-between gap-2 border-b pb-2"
                            >
                                <span>
                                    {t.sequence_no}. {t.task_title}
                                </span>
                                <div className="flex items-center gap-2">
                                    <Badge variant="secondary">
                                        {t.status_label}
                                    </Badge>
                                    {can_manage &&
                                    isOpen &&
                                    t.status !== 'completed' ? (
                                        <Button
                                            size="sm"
                                            className="h-7 px-2 text-xs"
                                            variant="outline"
                                            onClick={() =>
                                                router.post(
                                                    `${links.tasks}/${t.id}/complete`,
                                                    {
                                                        actual_work_done:
                                                            'Completed',
                                                    },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Done
                                        </Button>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ul>
                    {can_manage && isOpen ? (
                        <form
                            className="flex flex-wrap items-end gap-2"
                            onSubmit={addTask}
                        >
                            <div className="min-w-48 flex-1">
                                <Label required>Add task</Label>
                                <Input
                                    value={taskForm.data.task_title}
                                    onChange={(e) =>
                                        taskForm.setData(
                                            'task_title',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Task title"
                                    required
                                />
                            </div>
                            <Button type="submit" size="sm">
                                <Plus className="mr-1 size-4" />
                                Add
                            </Button>
                        </form>
                    ) : null}
                </section>

                <section className="rounded-lg border p-4">
                    <h3 className="mb-3 font-medium">Spare Parts</h3>
                    <ul className="mb-3 space-y-2 text-sm">
                        {job_card.parts.map((p) => (
                            <li
                                key={p.id}
                                className="flex justify-between gap-2 border-b pb-2"
                            >
                                <span>
                                    {p.part_code} · {p.part_name} (
                                    {p.consumed_qty} used / {p.issued_qty}{' '}
                                    issued)
                                </span>
                                <span>
                                    {may_see_amounts
                                        ? formatAmount(p.total_cost)
                                        : '—'}
                                </span>
                            </li>
                        ))}
                    </ul>
                    {can_issue_parts && isOpen ? (
                        <form className="grid gap-2" onSubmit={addPart}>
                            <div className="grid gap-2 sm:grid-cols-3">
                                <div className="space-y-1">
                                    <Label htmlFor="jc-part-store">Store</Label>
                                    <select
                                        id="jc-part-store"
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={partForm.data.store_id}
                                        onChange={(e) =>
                                            partForm.setData(
                                                'store_id',
                                                e.target.value,
                                            )
                                        }
                                        required
                                        data-testid="job-card-part-store"
                                    >
                                        <option value="">Store</option>
                                        {options.stores.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="jc-part">Part</Label>
                                    <select
                                        id="jc-part"
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        value={partForm.data.spare_part_id}
                                        onChange={(e) =>
                                            partForm.setData(
                                                'spare_part_id',
                                                e.target.value,
                                            )
                                        }
                                        required
                                        data-testid="job-card-part"
                                    >
                                        <option value="">Part</option>
                                        {options.parts.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.part_code} · {p.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="jc-part-qty">
                                        Quantity
                                    </Label>
                                    <NumericInput
                                        id="jc-part-qty"
                                        decimals={3}
                                        value={partForm.data.quantity}
                                        onChange={(value) =>
                                            partForm.setData('quantity', value)
                                        }
                                        required
                                        data-testid="job-card-part-qty"
                                        aria-label="Issue part quantity"
                                    />
                                </div>
                            </div>
                            <InputError message={partForm.errors.quantity} />
                            <Button type="submit" size="sm">
                                Issue Parts
                            </Button>
                        </form>
                    ) : null}
                </section>
            </div>

            <section className="mt-4 rounded-lg border p-4">
                <h3 className="mb-3 font-medium">Labour & Services</h3>
                <ul className="mb-3 space-y-2 text-sm">
                    {job_card.labour.map((l) => (
                        <li
                            key={l.id}
                            className="flex justify-between border-b pb-2"
                        >
                            <span>
                                {l.charge_type}: {l.description}
                                {l.is_estimated_only ? ' (estimate)' : ''}
                            </span>
                            <span>
                                {may_see_amounts
                                    ? formatAmount(l.actual_amount)
                                    : '—'}
                            </span>
                        </li>
                    ))}
                </ul>
                {can_manage && isOpen ? (
                    <form
                        className="grid items-end gap-2 sm:grid-cols-4"
                        onSubmit={addLabour}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="jc-labour-type" required>
                                Charge Type
                            </Label>
                            <select
                                id="jc-labour-type"
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                value={labourForm.data.charge_type}
                                onChange={(e) =>
                                    labourForm.setData(
                                        'charge_type',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="internal_labour">
                                    Internal Labour
                                </option>
                                <option value="external_labour">
                                    External Labour
                                </option>
                                <option value="external_service">
                                    External Service
                                </option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="jc-labour-description">
                                Description
                            </Label>
                            <Input
                                id="jc-labour-description"
                                placeholder="Description"
                                value={labourForm.data.description}
                                onChange={(e) =>
                                    labourForm.setData(
                                        'description',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="jc-labour-amount">Amount</Label>
                            <NumericInput
                                id="jc-labour-amount"
                                decimals={2}
                                placeholder="Amount"
                                value={labourForm.data.actual_amount}
                                onChange={(value) =>
                                    labourForm.setData('actual_amount', value)
                                }
                            />
                        </div>
                        <Button type="submit" size="sm">
                            Add Charge
                        </Button>
                    </form>
                ) : null}
            </section>

            {job_card.asset_operations.length > 0 ? (
                <section className="mt-4 rounded-lg border p-4">
                    <h3 className="mb-3 font-medium">
                        Tyre / Battery Operations
                    </h3>
                    <ul className="space-y-1 text-sm">
                        {job_card.asset_operations.map((op) => (
                            <li key={op.id}>{op.summary}</li>
                        ))}
                    </ul>
                </section>
            ) : null}

            <Dialog open={completeOpen} onOpenChange={setCompleteOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Complete Job Card</DialogTitle>
                    </DialogHeader>
                    <form
                        className="space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            completeForm.post(links.complete, {
                                onSuccess: () => setCompleteOpen(false),
                            });
                        }}
                    >
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <Label required>Closing Odometer</Label>
                                <NumericInput
                                    decimals={1}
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
                                    data-testid="job-card-closing-odo"
                                />
                                <InputError
                                    message={
                                        completeForm.errors.closing_odometer_km
                                    }
                                />
                            </div>
                            <div>
                                <Label>Completed Date</Label>
                                <Input
                                    type="date"
                                    value={completeForm.data.completed_date}
                                    onChange={(e) =>
                                        completeForm.setData(
                                            'completed_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <label className="flex items-center gap-2 text-sm">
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
                                data-testid="job-card-schedule-next"
                            />
                            Schedule next service
                        </label>
                        {completeForm.data.schedule_next_service ? (
                            <div className="grid gap-2 sm:grid-cols-2">
                                <NumericInput
                                    integer
                                    min={1}
                                    placeholder="Interval days"
                                    value={
                                        completeForm.data.next_service
                                            .interval_days
                                    }
                                    onChange={(value) =>
                                        completeForm.setData('next_service', {
                                            ...completeForm.data.next_service,
                                            interval_days: value,
                                        })
                                    }
                                />
                                <NumericInput
                                    decimals={2}
                                    placeholder="Interval km"
                                    value={
                                        completeForm.data.next_service
                                            .interval_km
                                    }
                                    onChange={(value) =>
                                        completeForm.setData('next_service', {
                                            ...completeForm.data.next_service,
                                            interval_km: value,
                                        })
                                    }
                                />
                            </div>
                        ) : null}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCompleteOpen(false)}
                            >
                                Back
                            </Button>
                            <Button
                                type="submit"
                                disabled={completeForm.processing}
                                data-testid="job-card-complete-save"
                            >
                                Confirm Completion
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cancel Job Card</DialogTitle>
                    </DialogHeader>
                    <form
                        className="space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            cancelForm.post(links.cancel, {
                                onSuccess: () => setCancelOpen(false),
                            });
                        }}
                    >
                        <Label required>Cancellation remarks</Label>
                        <textarea
                            className="min-h-20 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                            value={cancelForm.data.cancelled_reason}
                            onChange={(e) =>
                                cancelForm.setData(
                                    'cancelled_reason',
                                    e.target.value,
                                )
                            }
                            required
                        />
                        <DialogFooter>
                            <Button type="submit" variant="destructive">
                                Cancel & Reverse Stock
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
