import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    Activity,
    ArrowLeftRight,
    BatteryCharging,
    Plus,
    RefreshCw,
    RotateCcw,
    Settings2,
    ShieldAlert,
    Trash2,
    Truck,
    Wrench,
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

type BatteryRow = {
    id: string;
    internal_number: string;
    serial_number: string;
    barcode_qr_code: string | null;
    brand: string;
    model: string | null;
    battery_type: string;
    voltage: string;
    capacity_ah: string;
    purchase_date: string | null;
    warranty_start_date: string | null;
    warranty_expiry_date: string | null;
    expected_life_months: number | null;
    current_condition: string;
    status: string;
    status_label: string;
    store_id: string | null;
    store_name: string | null;
    current_vehicle_id: string | null;
    current_vehicle_number: string | null;
    current_position_key: string | null;
    supplier_name: string | null;
    open_warranty_claim_id: string | null;
    latest_inspection: {
        inspection_date: string;
        voltage_reading: string | null;
        condition: string;
        charging_condition: string | null;
        next_inspection_date: string | null;
    } | null;
    analytics: {
        age_days: number;
        installed_days: number;
        total_km: string;
        warranty_status: string;
        warranty_status_label: string;
        warranty_days_remaining: number | null;
        purchase_cost: string | null;
        repair_cost: string | null;
        disposal_recovery: string | null;
        total_lifecycle_cost: string | null;
    };
};

type CatalogueItem = {
    id: string;
    name: string;
    code: string | null;
    is_active: boolean;
    is_system_default: boolean;
};

type VehicleSlotEntry = {
    current_odometer_km: string | null;
    slot_count: number;
    positions: Array<{ position_key: string; label: string }>;
};

type Props = {
    today: string;
    may_see_amounts: boolean;
    can_manage: boolean;
    filters: {
        search: string | null;
        status: string | null;
        brand: string | null;
        store_id: string | null;
        vehicle_id: string | null;
    };
    batteries: {
        data: BatteryRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    options: {
        statuses: Array<{ value: string; label: string }>;
        disposal_types: Array<{ value: string; label: string }>;
        stores: Array<{ id: string; store_code: string; name: string }>;
        battery_parts: Array<{
            id: string;
            part_code: string;
            part_name: string;
        }>;
        vehicles: Array<{ id: string; registration_number: string }>;
        vehicle_slots: Record<string, VehicleSlotEntry>;
        vendors: Array<{ id: string; name: string }>;
        catalogues: Record<string, CatalogueItem[]>;
    };
    links: {
        index: string;
        store: string;
        install: string;
        replace: string;
        catalogue_store: string;
    };
};

export default function BatteriesIndex({
    today,
    may_see_amounts,
    can_manage,
    filters,
    batteries,
    options,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [search, setSearch] = useState(filters.search ?? '');
    const [statusFilter, setStatusFilter] = useState(filters.status ?? '');
    const [storeFilter, setStoreFilter] = useState(filters.store_id ?? '');
    const [vehicleFilter, setVehicleFilter] = useState(
        filters.vehicle_id ?? '',
    );
    const [registerOpen, setRegisterOpen] = useState(false);
    const [catalogueOpen, setCatalogueOpen] = useState(false);
    const [installTarget, setInstallTarget] = useState<BatteryRow | null>(null);
    const [inspectTarget, setInspectTarget] = useState<BatteryRow | null>(null);
    const [replaceTarget, setReplaceTarget] = useState<BatteryRow | null>(null);
    const [removeTarget, setRemoveTarget] = useState<BatteryRow | null>(null);
    const [transferTarget, setTransferTarget] = useState<BatteryRow | null>(
        null,
    );
    const [repairTarget, setRepairTarget] = useState<BatteryRow | null>(null);
    const [warrantySubmitTarget, setWarrantySubmitTarget] =
        useState<BatteryRow | null>(null);
    const [warrantyResolveTarget, setWarrantyResolveTarget] =
        useState<BatteryRow | null>(null);
    const [disposeTarget, setDisposeTarget] = useState<BatteryRow | null>(null);

    const brands = (options.catalogues.brand ?? [])
        .filter((c) => c.is_active)
        .map((c) => c.name);
    const batteryTypes = (options.catalogues.battery_type ?? [])
        .filter((c) => c.is_active)
        .map((c) => c.name);
    const voltages = (options.catalogues.voltage ?? [])
        .filter((c) => c.is_active)
        .map((c) => c.name);
    const capacities = (options.catalogues.capacity_ah ?? [])
        .filter((c) => c.is_active)
        .map((c) => c.name);
    const conditions = (options.catalogues.condition ?? [])
        .filter((c) => c.is_active)
        .map((c) => c.name);

    const inStockBatteries = batteries.data.filter(
        (b) => b.status === 'in_stock',
    );

    const registerForm = useForm({
        serial_number: '',
        barcode_qr_code: '',
        spare_part_id: options.battery_parts[0]?.id ?? '',
        store_id: options.stores[0]?.id ?? '',
        record_store_receipt: false,
        brand: brands[0] ?? 'Exide',
        model: '',
        battery_type: batteryTypes[0] ?? 'Lead-Acid',
        voltage: voltages[0] ?? '12V',
        capacity_ah: capacities[0] ?? '150Ah',
        purchase_date: today,
        supplier_party_id: '',
        purchase_cost: '',
        warranty_start_date: today,
        warranty_expiry_date: '',
        expected_life_months: '24',
        initial_condition: 'New',
        remarks: '',
    });

    const installForm = useForm({
        battery_id: '',
        vehicle_id: options.vehicles[0]?.id ?? '',
        position_key: 'BAT-1',
        installed_at: today,
        odometer_km: '0',
        condition: 'New',
        remarks: '',
    });

    const inspectForm = useForm({
        inspection_date: today,
        odometer_km: '',
        voltage_reading: '',
        condition: 'Good',
        charging_condition: 'Normal',
        observed_issues: '',
        recommended_action: '',
        next_inspection_date: '',
    });

    const replaceForm = useForm({
        vehicle_id: '',
        old_battery_id: '',
        new_battery_id: '',
        replaced_at: today,
        odometer_km: '0',
        removal_reason: 'Weak / End of Life',
        old_condition: 'Weak',
        next_destination: 'repair',
        return_store_id: options.stores[0]?.id ?? '',
        is_exchange: false,
        exchange_credit_amount: '',
        is_warranty_replacement: false,
        new_condition: 'New',
        remarks: '',
    });

    const removeForm = useForm({
        removed_at: today,
        odometer_km: '0',
        removal_reason: 'Discharged / Charging',
        condition: 'Weak',
        next_destination: 'in_stock',
        return_store_id: options.stores[0]?.id ?? '',
        remarks: '',
    });

    const transferForm = useForm({
        target_vehicle_id: options.vehicles[0]?.id ?? '',
        target_position_key: 'BAT-1',
        transfer_date: today,
        source_odometer_km: '0',
        target_odometer_km: '0',
        condition: 'Good',
        remarks: '',
    });

    const repairForm = useForm({
        repair_type: 'charging',
        repair_date: today,
        vendor_party_id: options.vendors[0]?.id ?? '',
        cost: '0',
        return_store_id: options.stores[0]?.id ?? '',
        mark_returned_to_stock: true,
        description: '',
        remarks: '',
    });

    const warrantySubmitForm = useForm({
        vendor_party_id: options.vendors[0]?.id ?? '',
        claim_date: today,
        claim_reason: '',
        claimed_amount: '',
    });

    const warrantyResolveForm = useForm({
        status: 'approved_credit',
        resolved_date: today,
        approved_credit_amount: '0',
        return_store_id: options.stores[0]?.id ?? '',
        replacement_serial_number: '',
        resolution_notes: '',
    });

    const disposeForm = useForm({
        disposal_date: today,
        disposal_type: 'scrap',
        disposal_reason: 'End of Useful Life',
        disposal_recovery: '0',
        disposal_buyer_party_id: '',
        condition: 'Scrap',
        remarks: '',
        supporting_file: null as File | null,
    });

    const catalogueForm = useForm({
        catalogue_type: 'brand',
        name: '',
        code: '',
    });

    function applyFilter(e: FormEvent) {
        e.preventDefault();
        router.get(
            links.index,
            {
                search: search || undefined,
                status: statusFilter || undefined,
                store_id: storeFilter || undefined,
                vehicle_id: vehicleFilter || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    }

    function openInstall(row: BatteryRow) {
        const firstVeh = options.vehicles[0]?.id ?? '';
        const slots = options.vehicle_slots[firstVeh];
        installForm.setData({
            battery_id: row.id,
            vehicle_id: firstVeh,
            position_key: slots?.positions[0]?.position_key ?? 'BAT-1',
            installed_at: today,
            odometer_km: slots?.current_odometer_km ?? '0',
            condition: row.current_condition,
            remarks: '',
        });
        setInstallTarget(row);
    }

    return (
        <AppIndexPage>
            <Head title="Battery Management" />
            {flash?.success ? (
                <p
                    role="status"
                    className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                >
                    {flash.success}
                </p>
            ) : null}

            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 className="flex items-center gap-2 text-base font-semibold md:text-lg">
                        <BatteryCharging className="size-5 text-primary" />
                        Batteries
                    </h1>
                </div>
                {can_manage ? (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setCatalogueOpen(true)}
                        >
                            <Settings2 className="mr-1.5 size-3.5" />
                            Battery Masters
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="primary"
                            onClick={() => setRegisterOpen(true)}
                        >
                            <Plus className="mr-1.5 size-3.5" />
                            Register Battery
                        </Button>
                    </div>
                ) : null}
            </div>

            <AppIndexFilters onSubmit={applyFilter}>
                <div className="min-w-[220px] flex-1 space-y-1">
                    <Label className="text-xs">
                        Search Battery / S/N / Brand
                    </Label>
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="BAT-00001, serial, brand..."
                    />
                </div>
                <div className="w-44 space-y-1">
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
                    <Label className="text-xs">Store</Label>
                    <select
                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                        value={storeFilter}
                        onChange={(e) => setStoreFilter(e.target.value)}
                    >
                        <option value="">All stores</option>
                        {options.stores.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}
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

            <AppIndexListCard
                title={`Battery Register (${batteries.meta.total})`}
            >
                <div className="overflow-x-auto">
                    <table className="w-full border-collapse text-left text-xs">
                        <thead className="bg-muted/40 text-muted-foreground uppercase">
                            <tr>
                                <th className="px-3 py-2">Identity</th>
                                <th className="px-3 py-2">Spec &amp; Brand</th>
                                <th className="px-3 py-2">
                                    Location / Position
                                </th>
                                <th className="px-3 py-2">
                                    Warranty &amp; Inspection
                                </th>
                                <th className="px-3 py-2">Usage / Lifecycle</th>
                                <th className="px-3 py-2">Status</th>
                                <th className="px-3 py-2 text-right">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {batteries.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-3 py-8 text-center text-muted-foreground"
                                    >
                                        No batteries registered yet.
                                    </td>
                                </tr>
                            ) : null}
                            {batteries.data.map((row) => (
                                <tr
                                    key={row.id}
                                    className="border-t border-border/60 align-top"
                                >
                                    <td className="px-3 py-2">
                                        <p className="font-semibold">
                                            {row.internal_number}
                                        </p>
                                        <p className="text-muted-foreground">
                                            S/N: {row.serial_number}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2">
                                        <p className="font-medium">
                                            {row.brand} {row.model ?? ''}
                                        </p>
                                        <p className="text-muted-foreground">
                                            {row.voltage} · {row.capacity_ah} ·{' '}
                                            {row.battery_type}
                                        </p>
                                    </td>
                                    <td className="px-3 py-2">
                                        {row.current_vehicle_number ? (
                                            <span className="font-medium">
                                                {row.current_vehicle_number} [
                                                {row.current_position_key}]
                                            </span>
                                        ) : (
                                            <span>
                                                {row.store_name ?? 'No Store'}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge variant="outline">
                                            {
                                                row.analytics
                                                    .warranty_status_label
                                            }
                                        </Badge>
                                        {row.latest_inspection ? (
                                            <p className="mt-1 text-muted-foreground">
                                                Insp:{' '}
                                                {formatDisplayDate(
                                                    row.latest_inspection
                                                        .inspection_date,
                                                )}
                                                {row.latest_inspection
                                                    .voltage_reading
                                                    ? ` · ${row.latest_inspection.voltage_reading}V`
                                                    : ''}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2">
                                        <p>
                                            {row.analytics.total_km} km ·{' '}
                                            {row.analytics.installed_days}d
                                            fitted
                                        </p>
                                        {may_see_amounts ? (
                                            <p className="text-muted-foreground">
                                                Lifecycle:{' '}
                                                {formatAmount(
                                                    row.analytics
                                                        .total_lifecycle_cost ??
                                                        '0',
                                                )}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge
                                            variant={
                                                row.status === 'installed'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                        >
                                            {row.status_label}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2">
                                        {can_manage ? (
                                            <div className="flex flex-wrap justify-end gap-1">
                                                {row.status === 'in_stock' ? (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        className="h-7 px-2 text-xs"
                                                        variant="primary"
                                                        onClick={() =>
                                                            openInstall(row)
                                                        }
                                                    >
                                                        <Truck className="mr-1 size-3" />
                                                        Install
                                                    </Button>
                                                ) : null}
                                                {row.status === 'installed' ? (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() => {
                                                                replaceForm.setData(
                                                                    {
                                                                        vehicle_id:
                                                                            row.current_vehicle_id ??
                                                                            '',
                                                                        old_battery_id:
                                                                            row.id,
                                                                        new_battery_id:
                                                                            inStockBatteries[0]
                                                                                ?.id ??
                                                                            '',
                                                                        replaced_at:
                                                                            today,
                                                                        odometer_km:
                                                                            options
                                                                                .vehicle_slots[
                                                                                row.current_vehicle_id ??
                                                                                    ''
                                                                            ]
                                                                                ?.current_odometer_km ??
                                                                            '0',
                                                                        removal_reason:
                                                                            'Weak / End of Life',
                                                                        old_condition:
                                                                            'Weak',
                                                                        next_destination:
                                                                            'repair',
                                                                        return_store_id:
                                                                            options
                                                                                .stores[0]
                                                                                ?.id ??
                                                                            '',
                                                                        is_exchange: false,
                                                                        exchange_credit_amount:
                                                                            '',
                                                                        is_warranty_replacement: false,
                                                                        new_condition:
                                                                            'New',
                                                                        remarks:
                                                                            '',
                                                                    },
                                                                );
                                                                setReplaceTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            <RefreshCw className="mr-1 size-3" />
                                                            Replace
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() => {
                                                                const otherVeh =
                                                                    options.vehicles.find(
                                                                        (v) =>
                                                                            v.id !==
                                                                            row.current_vehicle_id,
                                                                    )?.id ??
                                                                    options
                                                                        .vehicles[0]
                                                                        ?.id ??
                                                                    '';
                                                                transferForm.setData(
                                                                    {
                                                                        target_vehicle_id:
                                                                            otherVeh,
                                                                        target_position_key:
                                                                            options
                                                                                .vehicle_slots[
                                                                                otherVeh
                                                                            ]
                                                                                ?.positions[0]
                                                                                ?.position_key ??
                                                                            'BAT-1',
                                                                        transfer_date:
                                                                            today,
                                                                        source_odometer_km:
                                                                            options
                                                                                .vehicle_slots[
                                                                                row.current_vehicle_id ??
                                                                                    ''
                                                                            ]
                                                                                ?.current_odometer_km ??
                                                                            '0',
                                                                        target_odometer_km:
                                                                            options
                                                                                .vehicle_slots[
                                                                                otherVeh
                                                                            ]
                                                                                ?.current_odometer_km ??
                                                                            '0',
                                                                        condition:
                                                                            row.current_condition,
                                                                        remarks:
                                                                            '',
                                                                    },
                                                                );
                                                                setTransferTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            <ArrowLeftRight className="mr-1 size-3" />
                                                            Transfer
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() => {
                                                                removeForm.setData(
                                                                    {
                                                                        removed_at:
                                                                            today,
                                                                        odometer_km:
                                                                            options
                                                                                .vehicle_slots[
                                                                                row.current_vehicle_id ??
                                                                                    ''
                                                                            ]
                                                                                ?.current_odometer_km ??
                                                                            '0',
                                                                        removal_reason:
                                                                            'Discharged / Charging',
                                                                        condition:
                                                                            'Weak',
                                                                        next_destination:
                                                                            'in_stock',
                                                                        return_store_id:
                                                                            options
                                                                                .stores[0]
                                                                                ?.id ??
                                                                            '',
                                                                        remarks:
                                                                            '',
                                                                    },
                                                                );
                                                                setRemoveTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            Remove
                                                        </Button>
                                                    </>
                                                ) : null}
                                                {row.status !== 'scrapped' &&
                                                row.status !== 'sold' &&
                                                row.status !== 'disposed' ? (
                                                    <>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() => {
                                                                inspectForm.setData(
                                                                    {
                                                                        inspection_date:
                                                                            today,
                                                                        odometer_km:
                                                                            options
                                                                                .vehicle_slots[
                                                                                row.current_vehicle_id ??
                                                                                    ''
                                                                            ]
                                                                                ?.current_odometer_km ??
                                                                            '',
                                                                        voltage_reading:
                                                                            '',
                                                                        condition:
                                                                            row.current_condition,
                                                                        charging_condition:
                                                                            'Normal',
                                                                        observed_issues:
                                                                            '',
                                                                        recommended_action:
                                                                            '',
                                                                        next_inspection_date:
                                                                            '',
                                                                    },
                                                                );
                                                                setInspectTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            <Activity className="mr-1 size-3" />
                                                            Inspect
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() => {
                                                                repairForm.setData(
                                                                    {
                                                                        repair_type:
                                                                            'charging',
                                                                        repair_date:
                                                                            today,
                                                                        vendor_party_id:
                                                                            options
                                                                                .vendors[0]
                                                                                ?.id ??
                                                                            '',
                                                                        cost: '0',
                                                                        return_store_id:
                                                                            row.store_id ??
                                                                            options
                                                                                .stores[0]
                                                                                ?.id ??
                                                                            '',
                                                                        mark_returned_to_stock:
                                                                            row.status !==
                                                                            'installed',
                                                                        description:
                                                                            'Battery charging & terminal service',
                                                                        remarks:
                                                                            '',
                                                                    },
                                                                );
                                                                setRepairTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            <Wrench className="mr-1 size-3" />
                                                            Charge / Repair
                                                        </Button>
                                                        {row.open_warranty_claim_id ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs"
                                                                variant="secondary"
                                                                onClick={() =>
                                                                    setWarrantyResolveTarget(
                                                                        row,
                                                                    )
                                                                }
                                                            >
                                                                <ShieldAlert className="mr-1 size-3" />
                                                                Resolve Claim
                                                            </Button>
                                                        ) : (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs"
                                                                variant="outline"
                                                                onClick={() => {
                                                                    warrantySubmitForm.setData(
                                                                        {
                                                                            vendor_party_id:
                                                                                options
                                                                                    .vendors[0]
                                                                                    ?.id ??
                                                                                '',
                                                                            claim_date:
                                                                                today,
                                                                            claim_reason:
                                                                                '',
                                                                            claimed_amount:
                                                                                '',
                                                                        },
                                                                    );
                                                                    setWarrantySubmitTarget(
                                                                        row,
                                                                    );
                                                                }}
                                                            >
                                                                <ShieldAlert className="mr-1 size-3" />
                                                                Warranty
                                                            </Button>
                                                        )}
                                                        {row.status !==
                                                        'installed' ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs text-destructive hover:text-destructive"
                                                                variant="outline"
                                                                onClick={() =>
                                                                    setDisposeTarget(
                                                                        row,
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 className="mr-1 size-3" />
                                                                Dispose
                                                            </Button>
                                                        ) : null}
                                                    </>
                                                ) : null}
                                            </div>
                                        ) : null}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <TablePagination
                    baseUrl={links.index}
                    meta={batteries.meta}
                    query={filters}
                />
            </AppIndexListCard>

            {/* Register Battery Dialog */}
            <Dialog open={registerOpen} onOpenChange={setRegisterOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Register Physical Battery</DialogTitle>
                        <DialogDescription>
                            Assigns an individual lifecycle identity (BAT-xxxxx)
                            and optional store opening receipt.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            registerForm.post(links.store, {
                                preserveScroll: true,
                                onSuccess: () => {
                                    registerForm.reset(
                                        'serial_number',
                                        'barcode_qr_code',
                                        'model',
                                        'remarks',
                                    );
                                    setRegisterOpen(false);
                                },
                            });
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Serial Number</Label>
                                <Input
                                    value={registerForm.data.serial_number}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'serial_number',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={registerForm.errors.serial_number}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Barcode / QR (Optional)</Label>
                                <Input
                                    value={registerForm.data.barcode_qr_code}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'barcode_qr_code',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div className="space-y-1">
                                <Label required>Brand</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.brand}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'brand',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {brands.map((b) => (
                                        <option key={b} value={b}>
                                            {b}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Voltage</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.voltage}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'voltage',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {voltages.map((v) => (
                                        <option key={v} value={v}>
                                            {v}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Capacity (Ah)</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.capacity_ah}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'capacity_ah',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {capacities.map((c) => (
                                        <option key={c} value={c}>
                                            {c}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Store</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.store_id}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'store_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">No Store</option>
                                    {options.stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} — {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Battery SKU (Spare Part)</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.spare_part_id}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'spare_part_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">Unlinked</option>
                                    {options.battery_parts.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.part_code} — {p.part_name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div className="space-y-1">
                                <Label>Purchase Cost</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={registerForm.data.purchase_cost}
                                    onChange={(value) =>
                                        registerForm.setData(
                                            'purchase_cost',
                                            value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Warranty Start</Label>
                                <Input
                                    type="date"
                                    value={
                                        registerForm.data.warranty_start_date
                                    }
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'warranty_start_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Warranty Expiry</Label>
                                <Input
                                    type="date"
                                    value={
                                        registerForm.data.warranty_expiry_date
                                    }
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'warranty_expiry_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <label className="flex items-center gap-2 text-xs">
                            <input
                                type="checkbox"
                                checked={registerForm.data.record_store_receipt}
                                onChange={(e) =>
                                    registerForm.setData(
                                        'record_store_receipt',
                                        e.target.checked,
                                    )
                                }
                            />
                            Also post Store Opening Receipt into Stock Ledger
                            (for linked SKU + Store)
                        </label>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRegisterOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={registerForm.processing}
                            >
                                Register Battery
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Install Battery Dialog */}
            <Dialog
                open={installTarget !== null}
                onOpenChange={(o) => !o && setInstallTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Install Battery — {installTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Select owned vehicle and battery slot.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            installForm.post(links.install, {
                                preserveScroll: true,
                                onSuccess: () => setInstallTarget(null),
                            });
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Vehicle</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={installForm.data.vehicle_id}
                                onChange={(e) => {
                                    const vid = e.target.value;
                                    const slots = options.vehicle_slots[vid];
                                    installForm.setData({
                                        ...installForm.data,
                                        vehicle_id: vid,
                                        position_key:
                                            slots?.positions[0]?.position_key ??
                                            'BAT-1',
                                        odometer_km:
                                            slots?.current_odometer_km ?? '0',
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
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Battery Position</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={installForm.data.position_key}
                                    onChange={(e) =>
                                        installForm.setData(
                                            'position_key',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {(
                                        options.vehicle_slots[
                                            installForm.data.vehicle_id
                                        ]?.positions ?? [
                                            {
                                                position_key: 'BAT-1',
                                                label: 'Battery Slot 1',
                                            },
                                        ]
                                    ).map((p) => (
                                        <option
                                            key={p.position_key}
                                            value={p.position_key}
                                        >
                                            {p.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={installForm.data.odometer_km}
                                    onChange={(value) =>
                                        installForm.setData(
                                            'odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setInstallTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={installForm.processing}
                            >
                                Install
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Inspect Battery Dialog */}
            <Dialog
                open={inspectTarget !== null}
                onOpenChange={(o) => !o && setInspectTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Battery Inspection —{' '}
                            {inspectTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Record observed voltage, condition, and next check
                            schedule.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!inspectTarget) {
                                return;
                            }
                            inspectForm.post(
                                `/fleet/batteries/${inspectTarget.id}/inspect`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setInspectTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Inspection Date</Label>
                                <Input
                                    type="date"
                                    value={inspectForm.data.inspection_date}
                                    onChange={(e) =>
                                        inspectForm.setData(
                                            'inspection_date',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Voltage Reading (V)</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={inspectForm.data.voltage_reading}
                                    onChange={(value) =>
                                        inspectForm.setData(
                                            'voltage_reading',
                                            value,
                                        )
                                    }
                                    placeholder="e.g. 12.60"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Condition</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={inspectForm.data.condition}
                                    onChange={(e) =>
                                        inspectForm.setData(
                                            'condition',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {conditions.map((c) => (
                                        <option key={c} value={c}>
                                            {c}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Charging Condition</Label>
                                <Input
                                    value={inspectForm.data.charging_condition}
                                    onChange={(e) =>
                                        inspectForm.setData(
                                            'charging_condition',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label>Observed Issues</Label>
                            <Input
                                value={inspectForm.data.observed_issues}
                                onChange={(e) =>
                                    inspectForm.setData(
                                        'observed_issues',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label>Next Inspection Date</Label>
                            <Input
                                type="date"
                                value={inspectForm.data.next_inspection_date}
                                onChange={(e) =>
                                    inspectForm.setData(
                                        'next_inspection_date',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setInspectTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={inspectForm.processing}
                            >
                                Save Inspection
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Replace Battery Dialog */}
            <Dialog
                open={replaceTarget !== null}
                onOpenChange={(o) => !o && setReplaceTarget(null)}
            >
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Replace Battery — {replaceTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Replaces battery on{' '}
                            {replaceTarget?.current_vehicle_number} [
                            {replaceTarget?.current_position_key}] atomically.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            replaceForm.post(links.replace, {
                                preserveScroll: true,
                                onSuccess: () => setReplaceTarget(null),
                            });
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Replacement In-Stock Battery</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={replaceForm.data.new_battery_id}
                                onChange={(e) =>
                                    replaceForm.setData(
                                        'new_battery_id',
                                        e.target.value,
                                    )
                                }
                                required
                            >
                                <option value="">
                                    Select in-stock battery...
                                </option>
                                {inStockBatteries.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.internal_number} · {b.brand} (
                                        {b.voltage} / {b.capacity_ah})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={replaceForm.data.odometer_km}
                                    onChange={(value) =>
                                        replaceForm.setData(
                                            'odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label required>Old Battery Destination</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={replaceForm.data.next_destination}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'next_destination',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="in_stock">
                                        Store Stock
                                    </option>
                                    <option value="repair">
                                        Charging / Repair
                                    </option>
                                    <option value="warranty">
                                        Warranty Claim
                                    </option>
                                    <option value="scrap">Scrap</option>
                                    <option value="disposal">
                                        Old Battery Exchange
                                    </option>
                                </select>
                            </div>
                        </div>
                        <div className="flex gap-4 text-xs">
                            <label className="flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={replaceForm.data.is_exchange}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'is_exchange',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Old-Battery Exchange
                            </label>
                            <label className="flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={
                                        replaceForm.data.is_warranty_replacement
                                    }
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'is_warranty_replacement',
                                            e.target.checked,
                                        )
                                    }
                                />
                                Warranty Replacement
                            </label>
                        </div>
                        {replaceForm.data.is_exchange ? (
                            <div className="space-y-1">
                                <Label>Exchange Credit Amount</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={
                                        replaceForm.data.exchange_credit_amount
                                    }
                                    onChange={(value) =>
                                        replaceForm.setData(
                                            'exchange_credit_amount',
                                            value,
                                        )
                                    }
                                />
                            </div>
                        ) : null}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setReplaceTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={replaceForm.processing}
                            >
                                Confirm Replace
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Remove Battery Dialog */}
            <Dialog
                open={removeTarget !== null}
                onOpenChange={(o) => !o && setRemoveTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Remove Battery — {removeTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Remove from vehicle and route to next destination.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!removeTarget) {
                                return;
                            }
                            removeForm.post(
                                `/fleet/batteries/${removeTarget.id}/remove`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setRemoveTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={removeForm.data.odometer_km}
                                    onChange={(value) =>
                                        removeForm.setData('odometer_km', value)
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label required>Destination</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={removeForm.data.next_destination}
                                    onChange={(e) =>
                                        removeForm.setData(
                                            'next_destination',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="in_stock">
                                        Store Stock
                                    </option>
                                    <option value="repair">
                                        Charging / Repair
                                    </option>
                                    <option value="warranty">
                                        Warranty Claim
                                    </option>
                                    <option value="scrap">Scrap</option>
                                    <option value="disposal">Disposal</option>
                                </select>
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label required>Removal Reason</Label>
                            <Input
                                value={removeForm.data.removal_reason}
                                onChange={(e) =>
                                    removeForm.setData(
                                        'removal_reason',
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
                                onClick={() => setRemoveTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={removeForm.processing}
                            >
                                Remove
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Transfer Battery Dialog */}
            <Dialog
                open={transferTarget !== null}
                onOpenChange={(o) => !o && setTransferTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Inter-Vehicle Battery Transfer —{' '}
                            {transferTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Moves battery cleanly from current vehicle while
                            preserving cumulative lifecycle km.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!transferTarget) {
                                return;
                            }
                            transferForm.post(
                                `/fleet/batteries/${transferTarget.id}/transfer`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setTransferTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Target Vehicle</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={transferForm.data.target_vehicle_id}
                                onChange={(e) => {
                                    const vid = e.target.value;
                                    const slots = options.vehicle_slots[vid];
                                    transferForm.setData({
                                        ...transferForm.data,
                                        target_vehicle_id: vid,
                                        target_position_key:
                                            slots?.positions[0]?.position_key ??
                                            'BAT-1',
                                        target_odometer_km:
                                            slots?.current_odometer_km ?? '0',
                                    });
                                }}
                                required
                            >
                                {options.vehicles
                                    .filter(
                                        (v) =>
                                            v.id !==
                                            transferTarget?.current_vehicle_id,
                                    )
                                    .map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.registration_number}
                                        </option>
                                    ))}
                            </select>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Source Vehicle Odometer</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={transferForm.data.source_odometer_km}
                                    onChange={(value) =>
                                        transferForm.setData(
                                            'source_odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label required>Target Vehicle Odometer</Label>
                                <NumericInput
                                    decimals={1}
                                    min={0}
                                    value={transferForm.data.target_odometer_km}
                                    onChange={(value) =>
                                        transferForm.setData(
                                            'target_odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setTransferTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={transferForm.processing}
                            >
                                Transfer Battery
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Charging / Repair Dialog */}
            <Dialog
                open={repairTarget !== null}
                onOpenChange={(o) => !o && setRepairTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Charging / Repair — {repairTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Record external/internal battery charging or repair
                            expenses.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!repairTarget) {
                                return;
                            }
                            repairForm.post(
                                `/fleet/batteries/${repairTarget.id}/repair`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setRepairTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Work Type</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={repairForm.data.repair_type}
                                    onChange={(e) =>
                                        repairForm.setData(
                                            'repair_type',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="charging">Charging</option>
                                    <option value="repair">Repair</option>
                                    <option value="terminal_service">
                                        Terminal Service
                                    </option>
                                    <option value="electrolyte_topup">
                                        Electrolyte Top-up
                                    </option>
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Cost</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={repairForm.data.cost}
                                    onChange={(value) =>
                                        repairForm.setData('cost', value)
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label required>Description</Label>
                            <Input
                                value={repairForm.data.description}
                                onChange={(e) =>
                                    repairForm.setData(
                                        'description',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <label className="flex items-center gap-2 text-xs">
                            <input
                                type="checkbox"
                                checked={repairForm.data.mark_returned_to_stock}
                                onChange={(e) =>
                                    repairForm.setData(
                                        'mark_returned_to_stock',
                                        e.target.checked,
                                    )
                                }
                            />
                            Return battery to In Stock after charging/repair
                        </label>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRepairTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={repairForm.processing}
                            >
                                Save Work
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Submit Warranty Claim Dialog */}
            <Dialog
                open={warrantySubmitTarget !== null}
                onOpenChange={(o) => !o && setWarrantySubmitTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Submit Warranty Claim —{' '}
                            {warrantySubmitTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Submits claim for vendor review without prematurely
                            recognizing reimbursement.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!warrantySubmitTarget) {
                                return;
                            }
                            warrantySubmitForm.post(
                                `/fleet/batteries/${warrantySubmitTarget.id}/warranty`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () =>
                                        setWarrantySubmitTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Claim Reason</Label>
                            <Input
                                value={warrantySubmitForm.data.claim_reason}
                                onChange={(e) =>
                                    warrantySubmitForm.setData(
                                        'claim_reason',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <div className="space-y-1">
                            <Label>Claimed Amount</Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                value={warrantySubmitForm.data.claimed_amount}
                                onChange={(value) =>
                                    warrantySubmitForm.setData(
                                        'claimed_amount',
                                        value,
                                    )
                                }
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setWarrantySubmitTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={warrantySubmitForm.processing}
                            >
                                Submit Claim
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Resolve Warranty Claim Dialog */}
            <Dialog
                open={warrantyResolveTarget !== null}
                onOpenChange={(o) => !o && setWarrantyResolveTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Resolve Warranty Claim —{' '}
                            {warrantyResolveTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Record vendor credit, replacement issuance, or
                            rejection.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (
                                !warrantyResolveTarget?.open_warranty_claim_id
                            ) {
                                return;
                            }
                            warrantyResolveForm.post(
                                `/fleet/batteries/warranty/${warrantyResolveTarget.open_warranty_claim_id}/resolve`,
                                {
                                    preserveScroll: true,
                                    onSuccess: () =>
                                        setWarrantyResolveTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Resolution</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={warrantyResolveForm.data.status}
                                onChange={(e) =>
                                    warrantyResolveForm.setData(
                                        'status',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="approved_credit">
                                    Approved Credit
                                </option>
                                <option value="replacement_issued">
                                    Replacement Issued
                                </option>
                                <option value="rejected">Rejected</option>
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label>Approved Credit Amount</Label>
                            <NumericInput
                                decimals={2}
                                min={0}
                                value={
                                    warrantyResolveForm.data
                                        .approved_credit_amount
                                }
                                onChange={(value) =>
                                    warrantyResolveForm.setData(
                                        'approved_credit_amount',
                                        value,
                                    )
                                }
                            />
                        </div>
                        {warrantyResolveForm.data.status ===
                        'replacement_issued' ? (
                            <div className="space-y-1">
                                <Label required>
                                    Replacement Battery Serial Number
                                </Label>
                                <Input
                                    value={
                                        warrantyResolveForm.data
                                            .replacement_serial_number
                                    }
                                    onChange={(e) =>
                                        warrantyResolveForm.setData(
                                            'replacement_serial_number',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        ) : null}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setWarrantyResolveTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={warrantyResolveForm.processing}
                            >
                                Resolve Claim
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Dispose Battery Dialog */}
            <Dialog
                open={disposeTarget !== null}
                onOpenChange={(o) => !o && setDisposeTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Dispose Battery — {disposeTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Scrap, sell, or write off battery while preserving
                            full lifecycle history.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!disposeTarget) {
                                return;
                            }
                            disposeForm.post(
                                `/fleet/batteries/${disposeTarget.id}/dispose`,
                                {
                                    forceFormData: true,
                                    preserveScroll: true,
                                    onSuccess: () => setDisposeTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Disposal Type</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={disposeForm.data.disposal_type}
                                    onChange={(e) =>
                                        disposeForm.setData(
                                            'disposal_type',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {options.disposal_types.map((d) => (
                                        <option key={d.value} value={d.value}>
                                            {d.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Recovery Value</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={disposeForm.data.disposal_recovery}
                                    onChange={(value) =>
                                        disposeForm.setData(
                                            'disposal_recovery',
                                            value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label required>Reason</Label>
                            <Input
                                value={disposeForm.data.disposal_reason}
                                onChange={(e) =>
                                    disposeForm.setData(
                                        'disposal_reason',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <div className="space-y-1">
                            <Label>Supporting Document</Label>
                            <Input
                                type="file"
                                onChange={(e) =>
                                    disposeForm.setData(
                                        'supporting_file',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDisposeTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={disposeForm.processing}
                            >
                                Confirm Disposal
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Battery Masters Catalogue Dialog */}
            <Dialog open={catalogueOpen} onOpenChange={setCatalogueOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Battery Master Catalogues</DialogTitle>
                        <DialogDescription>
                            Configure company-wide battery brands, voltages,
                            capacities, conditions, and removal reasons.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            catalogueForm.post(links.catalogue_store, {
                                preserveScroll: true,
                                onSuccess: () =>
                                    catalogueForm.reset('name', 'code'),
                            });
                        }}
                        className="flex flex-wrap items-end gap-2"
                    >
                        <div className="w-40 space-y-1">
                            <Label className="text-xs" required>
                                Catalogue
                            </Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={catalogueForm.data.catalogue_type}
                                onChange={(e) =>
                                    catalogueForm.setData(
                                        'catalogue_type',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="brand">Brand</option>
                                <option value="model">Model</option>
                                <option value="battery_type">
                                    Battery Type
                                </option>
                                <option value="voltage">Voltage</option>
                                <option value="capacity_ah">
                                    Capacity (Ah)
                                </option>
                                <option value="condition">Condition</option>
                                <option value="removal_reason">
                                    Removal Reason
                                </option>
                            </select>
                        </div>
                        <div className="flex-1 space-y-1">
                            <Label className="text-xs" required>
                                Value
                            </Label>
                            <Input
                                value={catalogueForm.data.name}
                                onChange={(e) =>
                                    catalogueForm.setData(
                                        'name',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </div>
                        <Button
                            type="submit"
                            size="sm"
                            variant="primary"
                            disabled={catalogueForm.processing}
                        >
                            Add
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </AppIndexPage>
    );
}
