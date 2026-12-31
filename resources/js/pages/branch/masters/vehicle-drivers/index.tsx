import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { History, Plus, RefreshCw, UserMinus, UserPlus } from 'lucide-react';
import { useState } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import {
    formText,
    useFormConfirmation,
} from '@/components/form-confirmation/use-form-confirmation';
import {
    DriverAdvanceConfirmationDialog,
    type DriverAdvanceEntryType,
    type DriverAdvanceReview,
} from '@/components/masters/driver-advance-confirmation-dialog';
import {
    VehicleDriverAssignmentModal,
    VehicleDriverRemoveModal,
    type DriverAssignmentVehicleOption,
} from '@/components/masters/vehicle-driver-assignment-modal';
import type { PartyOption } from '@/components/searchable-party-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate, todayIsoDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type RegisterRow = {
    vehicle_id: string;
    registration_number: string;
    vehicle_is_active: boolean;
    truck_type_name: string | null;
    assignment_id: string | null;
    driver_party_id: string | null;
    driver_name: string | null;
    driver_contact_number: string | null;
    driver_license_number: string | null;
    driver_license_expiry: string | null;
    license_expired: boolean;
    assignment_date: string | null;
    assigned_to: string | null;
    scheduled_driver_name: string | null;
    scheduled_from: string | null;
    assignment_status: 'assigned' | 'scheduled' | 'unassigned';
    history_count: number;
    assign_url: string;
    remove_url: string;
    history_url: string;
    vehicle_url: string;
};

const DRIVER_ADVANCE_FORM_ID = 'driver-advance-entry-form';

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    defaultDate: string;
    filters: { q: string; status: string };
    permissions: {
        can_assign: boolean;
        can_remove: boolean;
        can_record_advance?: boolean;
        can_view_freight?: boolean;
        can_create_party: boolean;
        can_create_vehicle: boolean;
    };
    rows: RegisterRow[];
    driverAdvanceSummary?: {
        entries: Array<{
            id: string;
            entry_date: string;
            driver_party_id: string;
            driver_name: string | null;
            entry_type: string;
            amount: string | null;
            payment_mode: string;
            reference: string | null;
            remark: string | null;
        }>;
        driver_balances: Array<{
            driver_party_id: string;
            driver_name: string;
            advances: string | null;
            settlements: string | null;
            recoveries: string | null;
            net_balance: string | null;
        }>;
        total_outstanding: string | null;
    };
    bankCashAccounts?: Array<{ id: string; name: string }>;
    driverOptions: PartyOption[];
    ownVehicleOptions: DriverAssignmentVehicleOption[];
    urls: {
        index: string;
        assign_base: string;
        driver_advance_store?: string;
        parties_options: string;
        parties_store: string;
        vehicles_index: string;
        dashboard: string;
    };
};

function assignmentBadge(status: RegisterRow['assignment_status']) {
    if (status === 'assigned') {
        return <Badge variant="secondary">Assigned</Badge>;
    }
    if (status === 'scheduled') {
        return <Badge variant="outline">Scheduled</Badge>;
    }
    return <Badge variant="destructive">Unassigned</Badge>;
}

export default function VehicleDriversIndex({
    branch,
    defaultDate,
    filters,
    permissions,
    rows,
    driverAdvanceSummary,
    bankCashAccounts = [],
    driverOptions,
    ownVehicleOptions,
    urls,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null; error?: string | null };
    }>().props;

    const [q, setQ] = useState(filters.q);
    const [status, setStatus] = useState(filters.status);

    const [assignModalOpen, setAssignModalOpen] = useState(false);
    const [assignTarget, setAssignTarget] = useState<{
        vehicle: {
            id: string;
            registration_number: string;
            current_driver_name?: string | null;
        } | null;
        mode: 'assign' | 'change';
    }>({ vehicle: null, mode: 'assign' });

    const [removeTarget, setRemoveTarget] = useState<RegisterRow | null>(null);

    const [advanceReview, setAdvanceReview] = useState<DriverAdvanceReview>({
        driverName: '',
        entryType: 'advance',
        amount: '',
        accountName: null,
        entryDate: defaultDate,
        currentNetBalance: null,
    });
    const advanceConfirmation = useFormConfirmation(
        DRIVER_ADVANCE_FORM_ID,
        (data) => {
            const driverId = formText(data, 'driver_party_id');
            const accountId = formText(data, 'bank_cash_account_id');
            setAdvanceReview({
                driverName:
                    driverOptions.find((driver) => driver.id === driverId)
                        ?.name ?? '—',
                entryType: (formText(data, 'entry_type') ||
                    'advance') as DriverAdvanceEntryType,
                amount: formText(data, 'amount'),
                accountName:
                    bankCashAccounts.find((account) => account.id === accountId)
                        ?.name ?? null,
                entryDate: todayIsoDate(),
                currentNetBalance:
                    driverAdvanceSummary?.driver_balances.find(
                        (balance) => balance.driver_party_id === driverId,
                    )?.net_balance ?? null,
            });
        },
    );

    const applyFilters = () => {
        router.get(
            urls.index,
            {
                q: q.trim() || undefined,
                status: status || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title={`Vehicle Drivers · ${branch.name}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title="Vehicle Drivers"
                    toolbar={
                        permissions.can_assign &&
                        ownVehicleOptions.length > 0 ? (
                            <Button
                                type="button"
                                variant="primary"
                                size="sm"
                                className="gap-1.5"
                                onClick={() => {
                                    setAssignTarget({
                                        vehicle: null,
                                        mode: 'assign',
                                    });
                                    setAssignModalOpen(true);
                                }}
                            >
                                <Plus className="size-3.5" />
                                Assign Driver
                            </Button>
                        ) : null
                    }
                >
                    {flash?.success ? (
                        <p
                            role="status"
                            className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-[#334155]"
                        >
                            {flash.success}
                        </p>
                    ) : null}

                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyFilters();
                        }}
                    >
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="vd-q">Search</Label>
                            <Input
                                id="vd-q"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder="Vehicle, driver, phone, licence…"
                                className="w-full sm:w-auto sm:min-w-[14rem]"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="vd-status">Status</Label>
                            <select
                                id="vd-status"
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
                                className="block h-9 w-full rounded-md border border-input bg-background px-3 text-sm sm:w-auto sm:min-w-[9rem]"
                            >
                                <option value="">All vehicles</option>
                                <option value="assigned">Assigned</option>
                                <option value="scheduled">Scheduled</option>
                                <option value="unassigned">Unassigned</option>
                            </select>
                        </div>
                        <Button
                            type="submit"
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        >
                            Filter
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
                            <thead>
                                <tr>
                                    <th>Vehicle Registration</th>
                                    <th>Primary Driver</th>
                                    <th>Contact Number</th>
                                    <th>Assignment Date</th>
                                    <th>Driving Licence & Expiry</th>
                                    <th>Status</th>
                                    <th className="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={7}>
                                            <p className="app-index-empty">
                                                No Own Vehicles found in this
                                                branch. Add an Own Vehicle in{' '}
                                                <Link
                                                    href={urls.vehicles_index}
                                                    className="font-medium text-primary underline"
                                                >
                                                    Vehicle Master
                                                </Link>{' '}
                                                to assign a Primary Driver.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row) => (
                                        <tr key={row.vehicle_id}>
                                            <td className="font-medium">
                                                <Link
                                                    href={row.vehicle_url}
                                                    className="text-primary hover:underline"
                                                >
                                                    {row.registration_number}
                                                </Link>
                                                {row.truck_type_name ? (
                                                    <div className="text-xs font-normal text-muted-foreground">
                                                        {row.truck_type_name}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td>
                                                {row.driver_name ?? '—'}
                                                {row.scheduled_driver_name &&
                                                row.assignment_status ===
                                                    'scheduled' ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        Scheduled:{' '}
                                                        {
                                                            row.scheduled_driver_name
                                                        }
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td>
                                                {row.driver_contact_number ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {row.assignment_date
                                                    ? formatDisplayDate(
                                                          row.assignment_date,
                                                      )
                                                    : '—'}
                                            </td>
                                            <td>
                                                {row.driver_license_number ||
                                                row.driver_license_expiry ? (
                                                    <div className="space-y-0.5 text-xs">
                                                        <div>
                                                            {row.driver_license_number ??
                                                                'No number'}
                                                        </div>
                                                        <div
                                                            className={
                                                                row.license_expired
                                                                    ? 'font-medium text-destructive'
                                                                    : 'text-muted-foreground'
                                                            }
                                                        >
                                                            {row.driver_license_expiry
                                                                ? `Exp: ${formatDisplayDate(row.driver_license_expiry)}`
                                                                : 'No expiry'}
                                                            {row.license_expired
                                                                ? ' (Expired)'
                                                                : ''}
                                                        </div>
                                                    </div>
                                                ) : (
                                                    '—'
                                                )}
                                            </td>
                                            <td>
                                                {assignmentBadge(
                                                    row.assignment_status,
                                                )}
                                            </td>
                                            <td>
                                                <div className="flex flex-wrap items-center justify-center gap-1.5">
                                                    {permissions.can_assign ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 gap-1 px-2 text-xs"
                                                            onClick={() => {
                                                                setAssignTarget(
                                                                    {
                                                                        vehicle:
                                                                            {
                                                                                id: row.vehicle_id,
                                                                                registration_number:
                                                                                    row.registration_number,
                                                                                current_driver_name:
                                                                                    row.driver_name,
                                                                            },
                                                                        mode:
                                                                            row.driver_party_id !==
                                                                            null
                                                                                ? 'change'
                                                                                : 'assign',
                                                                    },
                                                                );
                                                                setAssignModalOpen(
                                                                    true,
                                                                );
                                                            }}
                                                        >
                                                            {row.driver_party_id !==
                                                            null ? (
                                                                <>
                                                                    <RefreshCw className="size-3" />
                                                                    Change
                                                                </>
                                                            ) : (
                                                                <>
                                                                    <UserPlus className="size-3" />
                                                                    Assign
                                                                </>
                                                            )}
                                                        </Button>
                                                    ) : null}
                                                    {permissions.can_remove &&
                                                    row.driver_party_id !==
                                                        null ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 gap-1 px-2 text-xs text-destructive hover:text-destructive"
                                                            onClick={() =>
                                                                setRemoveTarget(
                                                                    row,
                                                                )
                                                            }
                                                        >
                                                            <UserMinus className="size-3" />
                                                            Remove
                                                        </Button>
                                                    ) : null}
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="ghost"
                                                        className="h-7 gap-1 px-2 text-xs"
                                                    >
                                                        <Link
                                                            href={
                                                                row.history_url
                                                            }
                                                        >
                                                            <History className="size-3" />
                                                            History (
                                                            {row.history_count})
                                                        </Link>
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>

                {permissions.can_view_freight && driverAdvanceSummary ? (
                    <div className="mt-6">
                        <AppIndexListCard
                            title={`Driver Advance Balances & Settlement${driverAdvanceSummary.total_outstanding ? ` · Total ${formatAmount(driverAdvanceSummary.total_outstanding)}` : ''}`}
                        >
                            {permissions.can_record_advance &&
                            urls.driver_advance_store ? (
                                <Form
                                    {...advanceConfirmation.formProps}
                                    action={urls.driver_advance_store}
                                    method="post"
                                    className="grid gap-3 border-b p-4 md:grid-cols-5"
                                >
                                    {({ processing }) => (
                                        <>
                                            <DriverAdvanceConfirmationDialog
                                                open={advanceConfirmation.open}
                                                onOpenChange={
                                                    advanceConfirmation.setOpen
                                                }
                                                review={advanceReview}
                                                processing={processing}
                                                errors={
                                                    advanceConfirmation.errors
                                                }
                                                onConfirm={
                                                    advanceConfirmation.confirm
                                                }
                                            />
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="vd_driver_party_id"
                                                    required
                                                >
                                                    Driver
                                                </Label>
                                                <select
                                                    id="vd_driver_party_id"
                                                    name="driver_party_id"
                                                    required
                                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                >
                                                    <option value="">
                                                        Select driver
                                                    </option>
                                                    {driverOptions.map((d) => (
                                                        <option
                                                            key={d.id}
                                                            value={d.id}
                                                        >
                                                            {d.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="vd_entry_type"
                                                    required
                                                >
                                                    Type
                                                </Label>
                                                <select
                                                    id="vd_entry_type"
                                                    name="entry_type"
                                                    required
                                                    defaultValue="advance"
                                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                >
                                                    <option value="advance">
                                                        Advance
                                                    </option>
                                                    <option value="settlement">
                                                        Settlement
                                                    </option>
                                                    <option value="recovery">
                                                        Recovery
                                                    </option>
                                                </select>
                                            </div>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="vd_amount"
                                                    required
                                                >
                                                    Amount
                                                </Label>
                                                <NumericInput
                                                    decimals={2}
                                                    min={0.01}
                                                    id="vd_amount"
                                                    name="amount"
                                                    required
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="vd_bank_cash_account_id">
                                                    Bank / Cash
                                                </Label>
                                                <select
                                                    id="vd_bank_cash_account_id"
                                                    name="bank_cash_account_id"
                                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                    defaultValue=""
                                                >
                                                    <option value="">
                                                        Adjustment / None
                                                    </option>
                                                    {bankCashAccounts.map(
                                                        (acc) => (
                                                            <option
                                                                key={acc.id}
                                                                value={acc.id}
                                                            >
                                                                {acc.name}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div className="flex items-end">
                                                <Button
                                                    type="submit"
                                                    disabled={processing}
                                                    className="w-full bg-[#2FB36F] text-white hover:bg-[#279960]"
                                                >
                                                    Save Entry
                                                </Button>
                                            </div>
                                        </>
                                    )}
                                </Form>
                            ) : null}
                            <div className="overflow-x-auto">
                                <table className="app-index-table min-w-full">
                                    <thead>
                                        <tr>
                                            <th>Driver</th>
                                            <th>Advances</th>
                                            <th>Settlements</th>
                                            <th>Recoveries</th>
                                            <th>Net Balance</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {driverAdvanceSummary.driver_balances
                                            .length === 0 ? (
                                            <tr>
                                                <td colSpan={5}>
                                                    <p className="app-index-empty">
                                                        No driver advance
                                                        balances recorded yet.
                                                    </p>
                                                </td>
                                            </tr>
                                        ) : (
                                            driverAdvanceSummary.driver_balances.map(
                                                (b) => (
                                                    <tr key={b.driver_party_id}>
                                                        <td className="font-medium">
                                                            {b.driver_name}
                                                        </td>
                                                        <td>
                                                            {formatAmount(
                                                                b.advances,
                                                            )}
                                                        </td>
                                                        <td>
                                                            {formatAmount(
                                                                b.settlements,
                                                            )}
                                                        </td>
                                                        <td>
                                                            {formatAmount(
                                                                b.recoveries,
                                                            )}
                                                        </td>
                                                        <td className="font-semibold">
                                                            {formatAmount(
                                                                b.net_balance,
                                                            )}
                                                        </td>
                                                    </tr>
                                                ),
                                            )
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </AppIndexListCard>
                    </div>
                ) : null}
            </AppIndexPage>

            <VehicleDriverAssignmentModal
                open={assignModalOpen}
                onOpenChange={setAssignModalOpen}
                assignBaseUrl={urls.assign_base}
                fixedVehicle={assignTarget.vehicle}
                vehicleOptions={ownVehicleOptions}
                driverOptions={driverOptions}
                partiesOptionsUrl={urls.parties_options}
                partiesStoreUrl={urls.parties_store}
                canCreateParty={permissions.can_create_party}
                defaultDate={defaultDate}
                mode={assignTarget.mode}
            />

            {removeTarget ? (
                <VehicleDriverRemoveModal
                    open
                    onOpenChange={(next) => {
                        if (!next) {
                            setRemoveTarget(null);
                        }
                    }}
                    removeUrl={removeTarget.remove_url}
                    registrationNumber={removeTarget.registration_number}
                    driverName={removeTarget.driver_name ?? 'Primary Driver'}
                    defaultDate={defaultDate}
                />
            ) : null}
        </>
    );
}
