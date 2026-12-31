import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Disc,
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

type TyreRow = {
    id: string;
    internal_number: string;
    serial_number: string;
    barcode_qr_code: string | null;
    brand: string;
    model: string | null;
    size: string;
    tyre_type: string;
    purchase_date: string | null;
    warranty_expiry_date: string | null;
    expected_life_km: string | null;
    current_tread_depth_mm: string | null;
    current_condition: string;
    status: string;
    status_label: string;
    store_id: string | null;
    store_name: string | null;
    current_vehicle_id: string | null;
    current_vehicle_number: string | null;
    current_position_key: string | null;
    supplier_name: string | null;
    retread_count: number;
    open_retread_id: string | null;
    open_warranty_claim_id: string | null;
    analytics: {
        total_km: string;
        age_days: number;
        purchase_cost: string | null;
        retread_cost: string | null;
        repair_cost: string | null;
        disposal_recovery: string | null;
        total_lifecycle_cost: string | null;
        cost_per_km: string | null;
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
    tyres: {
        data: TyreRow[];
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
        tyre_parts: Array<{ id: string; part_code: string; part_name: string }>;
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
        rotate: string;
        catalogue_store: string;
    };
};

function badgeTone(
    status: string,
): 'default' | 'secondary' | 'destructive' | 'outline' {
    switch (status) {
        case 'installed':
            return 'secondary';
        case 'in_stock':
            return 'default';
        case 'scrapped':
        case 'disposed':
            return 'destructive';
        default:
            return 'outline';
    }
}

export default function FleetTyresIndex({
    today,
    may_see_amounts,
    can_manage,
    filters,
    tyres,
    options,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [search, setSearch] = useState(filters.search ?? '');
    const [statusFilter, setStatusFilter] = useState(filters.status ?? '');
    const [storeFilter, setStoreFilter] = useState(filters.store_id ?? '');

    const [registerOpen, setRegisterOpen] = useState(false);
    const [catalogueOpen, setCatalogueOpen] = useState(false);
    const [installTarget, setInstallTarget] = useState<TyreRow | null>(null);
    const [removeTarget, setRemoveTarget] = useState<TyreRow | null>(null);
    const [transferTarget, setTransferTarget] = useState<TyreRow | null>(null);
    const [sendRetreadTarget, setSendRetreadTarget] = useState<TyreRow | null>(
        null,
    );
    const [receiveRetreadTarget, setReceiveRetreadTarget] =
        useState<TyreRow | null>(null);
    const [repairTarget, setRepairTarget] = useState<TyreRow | null>(null);
    const [submitWarrantyTarget, setSubmitWarrantyTarget] =
        useState<TyreRow | null>(null);
    const [resolveWarrantyTarget, setResolveWarrantyTarget] =
        useState<TyreRow | null>(null);
    const [disposeTarget, setDisposeTarget] = useState<TyreRow | null>(null);

    const brands = (options.catalogues.brand ?? []).filter((c) => c.is_active);
    const models = (options.catalogues.model ?? []).filter((c) => c.is_active);
    const sizes = (options.catalogues.size ?? []).filter((c) => c.is_active);
    const tyreTypes = (options.catalogues.tyre_type ?? []).filter(
        (c) => c.is_active,
    );
    const conditions = (options.catalogues.condition ?? []).filter(
        (c) => c.is_active,
    );
    const retreadTypes = (options.catalogues.retread_type ?? []).filter(
        (c) => c.is_active,
    );
    const removalReasons = (options.catalogues.removal_reason ?? []).filter(
        (c) => c.is_active,
    );
    const disposalReasons = (options.catalogues.disposal_reason ?? []).filter(
        (c) => c.is_active,
    );

    const registerForm = useForm({
        serial_number: '',
        barcode_qr_code: '',
        spare_part_id: options.tyre_parts[0]?.id ?? '',
        store_id: options.stores[0]?.id ?? '',
        record_store_receipt: false,
        brand: brands[0]?.name ?? 'MRF',
        model: models[0]?.name ?? '',
        size: sizes[0]?.name ?? '10.00R20',
        tyre_type: tyreTypes[0]?.name ?? 'Radial',
        purchase_date: today,
        supplier_party_id: '',
        purchase_cost: '0',
        warranty_expiry_date: '',
        expected_life_km: '80000',
        initial_tread_depth_mm: '16',
        initial_condition: conditions[0]?.name ?? 'New',
        remarks: '',
    });

    const catForm = useForm({
        catalogue_type: 'brand',
        name: '',
        code: '',
    });

    const installForm = useForm({
        tyre_id: '',
        vehicle_id: options.vehicles[0]?.id ?? '',
        position_key:
            options.vehicle_slots[options.vehicles[0]?.id ?? '']?.positions[0]
                ?.position_key ?? 'FL',
        installed_at: today,
        odometer_km:
            options.vehicle_slots[options.vehicles[0]?.id ?? '']
                ?.current_odometer_km ?? '0',
        condition: 'New',
        tread_depth_mm: '',
        remarks: '',
    });

    const removeForm = useForm({
        removed_at: today,
        odometer_km: '0',
        removal_reason: removalReasons[0]?.name ?? 'Tread Worn',
        condition: 'Worn',
        tread_depth_mm: '',
        next_destination: 'in_stock',
        return_store_id: options.stores[0]?.id ?? '',
        remarks: '',
    });

    const transferForm = useForm({
        target_vehicle_id: options.vehicles[0]?.id ?? '',
        target_position_key:
            options.vehicle_slots[options.vehicles[0]?.id ?? '']?.positions[0]
                ?.position_key ?? 'FL',
        transfer_date: today,
        source_odometer_km: '0',
        target_odometer_km:
            options.vehicle_slots[options.vehicles[0]?.id ?? '']
                ?.current_odometer_km ?? '0',
        remarks: '',
    });

    const sendRetreadForm = useForm({
        vendor_party_id: options.vendors[0]?.id ?? '',
        retread_type: retreadTypes[0]?.name ?? 'Cold Retread (Precured)',
        dispatch_date: today,
        expected_return_date: '',
        dispatch_condition: 'Worn',
        remarks: '',
    });

    const receiveRetreadForm = useForm({
        received_date: today,
        return_store_id: options.stores[0]?.id ?? '',
        retread_cost: '0',
        received_condition: 'Retreaded',
        tread_depth_mm: '14',
        warranty_months: '12',
        warranty_km: '45000',
        remarks: '',
    });

    const repairForm = useForm({
        repair_type: 'puncture',
        repair_date: today,
        vendor_party_id: '',
        cost: '0',
        return_store_id: options.stores[0]?.id ?? '',
        mark_returned_to_stock: false,
        description: '',
        remarks: '',
    });

    const submitWarrantyForm = useForm({
        vendor_party_id: options.vendors[0]?.id ?? '',
        claim_date: today,
        claim_reason: '',
        claimed_amount: '0',
    });

    const resolveWarrantyForm = useForm({
        status: 'approved_credit',
        resolved_date: today,
        approved_credit_amount: '0',
        return_store_id: options.stores[0]?.id ?? '',
        resolution_notes: '',
    });

    const disposeForm = useForm<{
        disposal_date: string;
        disposal_type: string;
        disposal_reason: string;
        disposal_recovery: string;
        disposal_buyer_party_id: string;
        remarks: string;
        supporting_file: File | null;
    }>({
        disposal_date: today,
        disposal_type: options.disposal_types[0]?.value ?? 'scrap',
        disposal_reason: disposalReasons[0]?.name ?? 'Tread Exhausted',
        disposal_recovery: '0',
        disposal_buyer_party_id: '',
        remarks: '',
        supporting_file: null,
    });

    function applyFilters(e: FormEvent) {
        e.preventDefault();
        router.get(
            links.index,
            {
                search: search || undefined,
                status: statusFilter || undefined,
                store_id: storeFilter || undefined,
            },
            { preserveState: true, replace: true },
        );
    }

    return (
        <>
            <Head title="Tyre Management" />
            <AppIndexPage>
                {flash?.success ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                <AppIndexListCard
                    title="Tyres"
                    toolbar={
                        can_manage ? (
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="gap-1.5"
                                    onClick={() => setCatalogueOpen(true)}
                                >
                                    <Settings2 className="size-3.5" />
                                    Tyre Masters
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="primary"
                                    className="gap-1.5"
                                    onClick={() => setRegisterOpen(true)}
                                >
                                    <Plus className="size-3.5" />
                                    Register Tyre
                                </Button>
                            </div>
                        ) : null
                    }
                >
                    <AppIndexFilters onSubmit={applyFilters}>
                        <Input
                            placeholder="Search internal #, serial #, brand, size..."
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            className="max-w-xs"
                        />
                        <select
                            aria-label="Filter by status"
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            value={statusFilter}
                            onChange={(e) => setStatusFilter(e.target.value)}
                        >
                            <option value="">All Statuses</option>
                            {options.statuses.map((st) => (
                                <option key={st.value} value={st.value}>
                                    {st.label}
                                </option>
                            ))}
                        </select>
                        <select
                            aria-label="Filter by store"
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            value={storeFilter}
                            onChange={(e) => setStoreFilter(e.target.value)}
                        >
                            <option value="">All Stores</option>
                            {options.stores.map((st) => (
                                <option key={st.id} value={st.id}>
                                    {st.store_code} · {st.name}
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
                                    router.get(
                                        links.index,
                                        {},
                                        { replace: true },
                                    )
                                }
                            >
                                <RotateCcw className="size-3.5" />
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    <div className="overflow-x-auto rounded-lg border border-border">
                        <table className="w-full border-collapse text-left text-sm">
                            <thead className="bg-muted/40 text-xs text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-3 py-2">Tyre / Serial</th>
                                    <th className="px-3 py-2">Spec</th>
                                    <th className="px-3 py-2">
                                        Location / Slot
                                    </th>
                                    <th className="px-3 py-2">Status</th>
                                    <th className="px-3 py-2 text-right">
                                        Life KM / Retreads
                                    </th>
                                    {may_see_amounts ? (
                                        <th className="px-3 py-2 text-right">
                                            Lifecycle Cost / Cost per KM
                                        </th>
                                    ) : null}
                                    {can_manage ? (
                                        <th className="px-3 py-2 text-right">
                                            Actions
                                        </th>
                                    ) : null}
                                </tr>
                            </thead>
                            <tbody>
                                {tyres.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={can_manage ? 7 : 6}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            No physical tyres registered
                                            matching current filters.
                                        </td>
                                    </tr>
                                ) : null}
                                {tyres.data.map((t) => (
                                    <tr
                                        key={t.id}
                                        className="border-t border-border/60 align-top"
                                    >
                                        <td className="px-3 py-2">
                                            <div className="font-semibold text-foreground">
                                                {t.internal_number}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                SN: {t.serial_number}
                                            </div>
                                            <div className="text-[11px] text-muted-foreground">
                                                Age: {t.analytics.age_days}d ·{' '}
                                                {t.current_condition}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2">
                                            <div className="font-medium">
                                                {t.brand}{' '}
                                                {t.model ? t.model : ''}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {t.size} · {t.tyre_type}
                                            </div>
                                            {t.warranty_expiry_date ? (
                                                <div className="text-[11px] text-muted-foreground">
                                                    Warranty:{' '}
                                                    {formatDisplayDate(
                                                        t.warranty_expiry_date,
                                                    )}
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-2">
                                            {t.current_vehicle_number ? (
                                                <div>
                                                    <span className="font-medium">
                                                        {
                                                            t.current_vehicle_number
                                                        }
                                                    </span>
                                                    <div className="text-xs text-muted-foreground">
                                                        Slot:{' '}
                                                        {t.current_position_key}
                                                    </div>
                                                </div>
                                            ) : (
                                                <span>
                                                    {t.store_name ?? 'Outside'}
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            <Badge
                                                variant={badgeTone(t.status)}
                                            >
                                                {t.status_label}
                                            </Badge>
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            <div className="font-medium">
                                                {t.analytics.total_km} km
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                Retreads: {t.retread_count}
                                            </div>
                                        </td>
                                        {may_see_amounts ? (
                                            <td className="px-3 py-2 text-right">
                                                <div className="font-medium">
                                                    {t.analytics
                                                        .total_lifecycle_cost
                                                        ? formatAmount(
                                                              t.analytics
                                                                  .total_lifecycle_cost,
                                                          )
                                                        : '—'}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {t.analytics.cost_per_km
                                                        ? `${formatAmount(t.analytics.cost_per_km)} / km`
                                                        : 'Cost/km unavailable'}
                                                </div>
                                            </td>
                                        ) : null}
                                        {can_manage ? (
                                            <td className="px-3 py-2 text-right">
                                                <div className="flex flex-wrap justify-end gap-1">
                                                    {t.status === 'in_stock' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="primary"
                                                            onClick={() => {
                                                                const vId =
                                                                    options
                                                                        .vehicles[0]
                                                                        ?.id ??
                                                                    '';
                                                                installForm.setData(
                                                                    {
                                                                        tyre_id:
                                                                            t.id,
                                                                        vehicle_id:
                                                                            vId,
                                                                        position_key:
                                                                            options
                                                                                .vehicle_slots[
                                                                                vId
                                                                            ]
                                                                                ?.positions[0]
                                                                                ?.position_key ??
                                                                            'FL',
                                                                        installed_at:
                                                                            today,
                                                                        odometer_km:
                                                                            options
                                                                                .vehicle_slots[
                                                                                vId
                                                                            ]
                                                                                ?.current_odometer_km ??
                                                                            '0',
                                                                        condition:
                                                                            t.current_condition,
                                                                        tread_depth_mm:
                                                                            t.current_tread_depth_mm ??
                                                                            '',
                                                                        remarks:
                                                                            '',
                                                                    },
                                                                );
                                                                setInstallTarget(
                                                                    t,
                                                                );
                                                            }}
                                                        >
                                                            <Truck className="mr-1 size-3" />
                                                            Install
                                                        </Button>
                                                    ) : null}
                                                    {t.status ===
                                                    'installed' ? (
                                                        <>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs"
                                                                variant="outline"
                                                                onClick={() => {
                                                                    const curOdo =
                                                                        options
                                                                            .vehicle_slots[
                                                                            t.current_vehicle_id ??
                                                                                ''
                                                                        ]
                                                                            ?.current_odometer_km ??
                                                                        '0';
                                                                    removeForm.setData(
                                                                        {
                                                                            removed_at:
                                                                                today,
                                                                            odometer_km:
                                                                                curOdo,
                                                                            removal_reason:
                                                                                removalReasons[0]
                                                                                    ?.name ??
                                                                                'Tread Worn',
                                                                            condition:
                                                                                t.current_condition,
                                                                            tread_depth_mm:
                                                                                '',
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
                                                                        t,
                                                                    );
                                                                }}
                                                            >
                                                                Remove
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                className="h-7 px-2 text-xs"
                                                                variant="outline"
                                                                onClick={() => {
                                                                    const otherV =
                                                                        options.vehicles.find(
                                                                            (
                                                                                v,
                                                                            ) =>
                                                                                v.id !==
                                                                                t.current_vehicle_id,
                                                                        ) ??
                                                                        options
                                                                            .vehicles[0];
                                                                    transferForm.setData(
                                                                        {
                                                                            target_vehicle_id:
                                                                                otherV?.id ??
                                                                                '',
                                                                            target_position_key:
                                                                                options
                                                                                    .vehicle_slots[
                                                                                    otherV?.id ??
                                                                                        ''
                                                                                ]
                                                                                    ?.positions[0]
                                                                                    ?.position_key ??
                                                                                'FL',
                                                                            transfer_date:
                                                                                today,
                                                                            source_odometer_km:
                                                                                options
                                                                                    .vehicle_slots[
                                                                                    t.current_vehicle_id ??
                                                                                        ''
                                                                                ]
                                                                                    ?.current_odometer_km ??
                                                                                '0',
                                                                            target_odometer_km:
                                                                                options
                                                                                    .vehicle_slots[
                                                                                    otherV?.id ??
                                                                                        ''
                                                                                ]
                                                                                    ?.current_odometer_km ??
                                                                                '0',
                                                                            remarks:
                                                                                '',
                                                                        },
                                                                    );
                                                                    setTransferTarget(
                                                                        t,
                                                                    );
                                                                }}
                                                            >
                                                                <ArrowLeftRight className="mr-1 size-3" />
                                                                Transfer
                                                            </Button>
                                                        </>
                                                    ) : null}
                                                    {(t.status === 'in_stock' ||
                                                        t.status ===
                                                            'under_repair') && (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() =>
                                                                setSendRetreadTarget(
                                                                    t,
                                                                )
                                                            }
                                                        >
                                                            <RefreshCw className="mr-1 size-3" />
                                                            Retread
                                                        </Button>
                                                    )}
                                                    {t.status ===
                                                        'retreading' &&
                                                    t.open_retread_id ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="primary"
                                                            onClick={() =>
                                                                setReceiveRetreadTarget(
                                                                    t,
                                                                )
                                                            }
                                                        >
                                                            Receive Retread
                                                        </Button>
                                                    ) : null}
                                                    {t.status !== 'scrapped' &&
                                                    t.status !== 'disposed' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() =>
                                                                setRepairTarget(
                                                                    t,
                                                                )
                                                            }
                                                        >
                                                            <Wrench className="mr-1 size-3" />
                                                            Repair
                                                        </Button>
                                                    ) : null}
                                                    {(t.status === 'in_stock' ||
                                                        t.status ===
                                                            'under_repair') && (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="outline"
                                                            onClick={() =>
                                                                setSubmitWarrantyTarget(
                                                                    t,
                                                                )
                                                            }
                                                        >
                                                            <ShieldAlert className="mr-1 size-3" />
                                                            Warranty
                                                        </Button>
                                                    )}
                                                    {t.status ===
                                                        'warranty_claim' &&
                                                    t.open_warranty_claim_id ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="h-7 px-2 text-xs"
                                                            variant="primary"
                                                            onClick={() =>
                                                                setResolveWarrantyTarget(
                                                                    t,
                                                                )
                                                            }
                                                        >
                                                            Resolve Claim
                                                        </Button>
                                                    ) : null}
                                                    {t.status !== 'installed' &&
                                                    t.status !== 'scrapped' &&
                                                    t.status !== 'disposed' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 px-2 text-xs text-destructive hover:text-destructive"
                                                            onClick={() =>
                                                                setDisposeTarget(
                                                                    t,
                                                                )
                                                            }
                                                        >
                                                            <Trash2 className="mr-1 size-3" />
                                                            Dispose
                                                        </Button>
                                                    ) : null}
                                                </div>
                                            </td>
                                        ) : null}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        meta={tyres.meta}
                        baseUrl={links.index}
                        query={filters}
                    />
                </AppIndexListCard>
            </AppIndexPage>

            {/* Register Tyre Modal */}
            <Dialog open={registerOpen} onOpenChange={setRegisterOpen}>
                <DialogContent className="max-h-[90vh] max-w-xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Register Physical Tyre</DialogTitle>
                        <DialogDescription>
                            Assigns a unique lifecycle identity tracked across
                            fitments, retreads, and disposal.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            registerForm.post(links.store, {
                                onSuccess: () => {
                                    setRegisterOpen(false);
                                    registerForm.reset();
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
                                    placeholder="e.g. MRF-2026-0001"
                                    required
                                />
                                <InputError
                                    message={registerForm.errors.serial_number}
                                />
                            </div>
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
                                    <option value="">Unassigned</option>
                                    {options.stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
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
                                    required
                                >
                                    {brands.map((b) => (
                                        <option key={b.id} value={b.name}>
                                            {b.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Model</Label>
                                <Input
                                    value={registerForm.data.model}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'model',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label required>Size</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.size}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'size',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {sizes.map((s) => (
                                        <option key={s.id} value={s.name}>
                                            {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div className="space-y-1">
                                <Label>Purchase Date</Label>
                                <Input
                                    type="date"
                                    value={registerForm.data.purchase_date}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'purchase_date',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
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
                                <Label>Initial Condition</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.initial_condition}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'initial_condition',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {conditions.map((c) => (
                                        <option key={c.id} value={c.name}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div className="space-y-1">
                                <Label>Supplier</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={registerForm.data.supplier_party_id}
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'supplier_party_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">Optional</option>
                                    {options.vendors.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Expected Life (km)</Label>
                                <NumericInput
                                    decimals={2}
                                    value={registerForm.data.expected_life_km}
                                    onChange={(value) =>
                                        registerForm.setData(
                                            'expected_life_km',
                                            value,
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
                        {options.tyre_parts.length > 0 &&
                        registerForm.data.store_id ? (
                            <div className="flex items-center gap-2 rounded-md border border-border p-2">
                                <input
                                    id="reg-stock-sync"
                                    type="checkbox"
                                    checked={
                                        registerForm.data.record_store_receipt
                                    }
                                    onChange={(e) =>
                                        registerForm.setData(
                                            'record_store_receipt',
                                            e.target.checked,
                                        )
                                    }
                                />
                                <Label
                                    htmlFor="reg-stock-sync"
                                    className="text-xs"
                                >
                                    Also post Store Receipt (+1 qty) against
                                    linked Tyre SKU
                                </Label>
                            </div>
                        ) : null}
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
                                Register Tyre
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Tyre Master Catalogues Modal */}
            <Dialog open={catalogueOpen} onOpenChange={setCatalogueOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Tyre Master Catalogues</DialogTitle>
                        <DialogDescription>
                            Configure Brands, Models, Sizes, Retread Types,
                            Removal Reasons, and Disposal Reasons.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            catForm.post(links.catalogue_store, {
                                preserveScroll: true,
                                onSuccess: () => catForm.reset('name', 'code'),
                            });
                        }}
                        className="flex flex-wrap gap-2"
                    >
                        <select
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            value={catForm.data.catalogue_type}
                            onChange={(e) =>
                                catForm.setData(
                                    'catalogue_type',
                                    e.target.value,
                                )
                            }
                        >
                            <option value="brand">Brand</option>
                            <option value="model">Model</option>
                            <option value="size">Size</option>
                            <option value="tyre_type">Tyre Type</option>
                            <option value="condition">Condition</option>
                            <option value="retread_type">Retread Type</option>
                            <option value="removal_reason">
                                Removal Reason
                            </option>
                            <option value="disposal_reason">
                                Disposal Reason
                            </option>
                        </select>
                        <Input
                            placeholder="New value name..."
                            className="flex-1"
                            value={catForm.data.name}
                            onChange={(e) =>
                                catForm.setData('name', e.target.value)
                            }
                            required
                        />
                        <Button
                            type="submit"
                            size="sm"
                            variant="primary"
                            disabled={catForm.processing}
                        >
                            Add
                        </Button>
                    </form>
                    <div className="max-h-60 space-y-2 overflow-y-auto pt-2 text-xs">
                        {Object.entries(options.catalogues).map(
                            ([group, list]) => (
                                <div
                                    key={group}
                                    className="rounded border border-border p-2"
                                >
                                    <div className="mb-1 font-semibold uppercase">
                                        {group.replace('_', ' ')}
                                    </div>
                                    <div className="flex flex-wrap gap-1">
                                        {list.map((c) => (
                                            <Badge
                                                key={c.id}
                                                variant={
                                                    c.is_active
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {c.name}
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            ),
                        )}
                    </div>
                </DialogContent>
            </Dialog>

            {/* Install Modal */}
            <Dialog
                open={installTarget !== null}
                onOpenChange={(o) => !o && setInstallTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            <Disc className="mr-1.5 inline size-4" />
                            Install {installTarget?.internal_number}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            installForm.post(links.install, {
                                onSuccess: () => setInstallTarget(null),
                            });
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Owned Vehicle</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={installForm.data.vehicle_id}
                                onChange={(e) => {
                                    const vId = e.target.value;
                                    const info = options.vehicle_slots[vId];
                                    installForm.setData({
                                        ...installForm.data,
                                        vehicle_id: vId,
                                        position_key:
                                            info?.positions[0]?.position_key ??
                                            'FL',
                                        odometer_km:
                                            info?.current_odometer_km ?? '0',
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
                                <Label required>Position</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={installForm.data.position_key}
                                    onChange={(e) =>
                                        installForm.setData(
                                            'position_key',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {(
                                        options.vehicle_slots[
                                            installForm.data.vehicle_id
                                        ]?.positions ?? []
                                    ).map((p) => (
                                        <option
                                            key={p.position_key}
                                            value={p.position_key}
                                        >
                                            {p.position_key} · {p.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={installForm.errors.position_key}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="tyre-install-odometer">
                                    Odometer (km)
                                </Label>
                                <NumericInput
                                    id="tyre-install-odometer"
                                    decimals={1}
                                    value={installForm.data.odometer_km}
                                    onChange={(value) =>
                                        installForm.setData(
                                            'odometer_km',
                                            value,
                                        )
                                    }
                                    required
                                    data-testid="tyre-install-odometer"
                                    aria-label="Install odometer km"
                                />
                                <InputError
                                    message={installForm.errors.odometer_km}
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
                            <Button type="submit" variant="primary">
                                Install Tyre
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Remove Modal */}
            <Dialog
                open={removeTarget !== null}
                onOpenChange={(o) => !o && setRemoveTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Remove {removeTarget?.internal_number} from{' '}
                            {removeTarget?.current_vehicle_number}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!removeTarget) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/${removeTarget.id}/remove`,
                                removeForm.data,
                                {
                                    onSuccess: () => setRemoveTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Removal Date</Label>
                                <Input
                                    type="date"
                                    value={removeForm.data.removed_at}
                                    onChange={(e) =>
                                        removeForm.setData(
                                            'removed_at',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="tyre-remove-odometer">
                                    Odometer (km)
                                </Label>
                                <NumericInput
                                    id="tyre-remove-odometer"
                                    decimals={1}
                                    value={removeForm.data.odometer_km}
                                    onChange={(value) =>
                                        removeForm.setData('odometer_km', value)
                                    }
                                    required
                                    data-testid="tyre-remove-odometer"
                                    aria-label="Remove odometer km"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Reason</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={removeForm.data.removal_reason}
                                    onChange={(e) =>
                                        removeForm.setData(
                                            'removal_reason',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {removalReasons.map((r) => (
                                        <option key={r.id} value={r.name}>
                                            {r.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Next Destination</Label>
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
                                        Available Store Stock
                                    </option>
                                    <option value="repair">Repair</option>
                                    <option value="retread">Retreading</option>
                                    <option value="warranty">
                                        Warranty Claim
                                    </option>
                                    <option value="scrap">Scrap</option>
                                    <option value="disposal">Disposal</option>
                                </select>
                            </div>
                        </div>
                        {removeForm.data.next_destination === 'in_stock' ? (
                            <div className="space-y-1">
                                <Label required>Return Store</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={removeForm.data.return_store_id}
                                    onChange={(e) =>
                                        removeForm.setData(
                                            'return_store_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {options.stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRemoveTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary">
                                Confirm Removal
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Inter-vehicle Transfer Modal */}
            <Dialog
                open={transferTarget !== null}
                onOpenChange={(o) => !o && setTransferTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Transfer {transferTarget?.internal_number} to
                            Another Vehicle
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!transferTarget) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/${transferTarget.id}/transfer`,
                                transferForm.data,
                                {
                                    onSuccess: () => setTransferTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Target Vehicle</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={transferForm.data.target_vehicle_id}
                                    onChange={(e) =>
                                        transferForm.setData(
                                            'target_vehicle_id',
                                            e.target.value,
                                        )
                                    }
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
                            <div className="space-y-1">
                                <Label required>Target Position</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={
                                        transferForm.data.target_position_key
                                    }
                                    onChange={(e) =>
                                        transferForm.setData(
                                            'target_position_key',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {(
                                        options.vehicle_slots[
                                            transferForm.data.target_vehicle_id
                                        ]?.positions ?? []
                                    ).map((p) => (
                                        <option
                                            key={p.position_key}
                                            value={p.position_key}
                                        >
                                            {p.position_key} · {p.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Source Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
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
                                <Label required>Target Odometer (km)</Label>
                                <NumericInput
                                    decimals={1}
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
                            <Button type="submit" variant="primary">
                                Transfer Tyre
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Send Retread Modal */}
            <Dialog
                open={sendRetreadTarget !== null}
                onOpenChange={(o) => !o && setSendRetreadTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Send {sendRetreadTarget?.internal_number} for
                            Retreading
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!sendRetreadTarget) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/${sendRetreadTarget.id}/retread`,
                                sendRetreadForm.data,
                                {
                                    onSuccess: () => setSendRetreadTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Retread Vendor</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={sendRetreadForm.data.vendor_party_id}
                                onChange={(e) =>
                                    sendRetreadForm.setData(
                                        'vendor_party_id',
                                        e.target.value,
                                    )
                                }
                                required
                            >
                                <option value="">Select vendor</option>
                                {options.vendors.map((v) => (
                                    <option key={v.id} value={v.id}>
                                        {v.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Retread Type</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={sendRetreadForm.data.retread_type}
                                    onChange={(e) =>
                                        sendRetreadForm.setData(
                                            'retread_type',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {retreadTypes.map((r) => (
                                        <option key={r.id} value={r.name}>
                                            {r.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Dispatch Date</Label>
                                <Input
                                    type="date"
                                    value={sendRetreadForm.data.dispatch_date}
                                    onChange={(e) =>
                                        sendRetreadForm.setData(
                                            'dispatch_date',
                                            e.target.value,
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
                                onClick={() => setSendRetreadTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary">
                                Dispatch for Retread
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Receive Retread Modal */}
            <Dialog
                open={receiveRetreadTarget !== null}
                onOpenChange={(o) => !o && setReceiveRetreadTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Receive Retreaded{' '}
                            {receiveRetreadTarget?.internal_number}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!receiveRetreadTarget?.open_retread_id) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/retreads/${receiveRetreadTarget.open_retread_id}/receive`,
                                receiveRetreadForm.data,
                                {
                                    onSuccess: () =>
                                        setReceiveRetreadTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Return Store</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={
                                        receiveRetreadForm.data.return_store_id
                                    }
                                    onChange={(e) =>
                                        receiveRetreadForm.setData(
                                            'return_store_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {options.stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Retread Cost</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={receiveRetreadForm.data.retread_cost}
                                    onChange={(value) =>
                                        receiveRetreadForm.setData(
                                            'retread_cost',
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
                                onClick={() => setReceiveRetreadTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary">
                                Receive into Stock
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Repair Modal */}
            <Dialog
                open={repairTarget !== null}
                onOpenChange={(o) => !o && setRepairTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Log Repair — {repairTarget?.internal_number}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!repairTarget) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/${repairTarget.id}/repair`,
                                repairForm.data,
                                {
                                    onSuccess: () => setRepairTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label required>Repair Type</Label>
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
                                    <option value="puncture">
                                        Puncture Repair
                                    </option>
                                    <option value="repair">Tyre Repair</option>
                                    <option value="valve_stem">
                                        Valve / Flap
                                    </option>
                                    <option value="tube">Tube Patch</option>
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label required>Repair Cost</Label>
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
                            <Label required>Work Description</Label>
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
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRepairTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary">
                                Save Repair
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Warranty Submit Modal */}
            <Dialog
                open={submitWarrantyTarget !== null}
                onOpenChange={(o) => !o && setSubmitWarrantyTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Submit Warranty Claim —{' '}
                            {submitWarrantyTarget?.internal_number}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!submitWarrantyTarget) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/${submitWarrantyTarget.id}/warranty`,
                                submitWarrantyForm.data,
                                {
                                    onSuccess: () =>
                                        setSubmitWarrantyTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Claim Reason</Label>
                            <Input
                                value={submitWarrantyForm.data.claim_reason}
                                onChange={(e) =>
                                    submitWarrantyForm.setData(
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
                                value={submitWarrantyForm.data.claimed_amount}
                                onChange={(value) =>
                                    submitWarrantyForm.setData(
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
                                onClick={() => setSubmitWarrantyTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary">
                                Submit Claim
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Resolve Warranty Modal */}
            <Dialog
                open={resolveWarrantyTarget !== null}
                onOpenChange={(o) => !o && setResolveWarrantyTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Resolve Warranty Claim —{' '}
                            {resolveWarrantyTarget?.internal_number}
                        </DialogTitle>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (
                                !resolveWarrantyTarget?.open_warranty_claim_id
                            ) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/warranty/${resolveWarrantyTarget.open_warranty_claim_id}/resolve`,
                                resolveWarrantyForm.data,
                                {
                                    onSuccess: () =>
                                        setResolveWarrantyTarget(null),
                                },
                            );
                        }}
                        className="space-y-3"
                    >
                        <div className="space-y-1">
                            <Label required>Outcome</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={resolveWarrantyForm.data.status}
                                onChange={(e) =>
                                    resolveWarrantyForm.setData(
                                        'status',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="approved_credit">
                                    Approved Vendor Credit
                                </option>
                                <option value="replacement_issued">
                                    Replacement Issued
                                </option>
                                <option value="rejected">
                                    Rejected (Return to Store)
                                </option>
                            </select>
                        </div>
                        {resolveWarrantyForm.data.status ===
                        'approved_credit' ? (
                            <div className="space-y-1">
                                <Label>Approved Credit Amount</Label>
                                <NumericInput
                                    decimals={2}
                                    min={0}
                                    value={
                                        resolveWarrantyForm.data
                                            .approved_credit_amount
                                    }
                                    onChange={(value) =>
                                        resolveWarrantyForm.setData(
                                            'approved_credit_amount',
                                            value,
                                        )
                                    }
                                />
                            </div>
                        ) : null}
                        {resolveWarrantyForm.data.status === 'rejected' ? (
                            <div className="space-y-1">
                                <Label>Return Store</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={
                                        resolveWarrantyForm.data.return_store_id
                                    }
                                    onChange={(e) =>
                                        resolveWarrantyForm.setData(
                                            'return_store_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {options.stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setResolveWarrantyTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" variant="primary">
                                Record Outcome
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Dispose Modal */}
            <Dialog
                open={disposeTarget !== null}
                onOpenChange={(o) => !o && setDisposeTarget(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Dispose / Scrap {disposeTarget?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Permanently closes this tyre against future
                            installation while preserving complete lifecycle
                            history.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!disposeTarget) {
                                return;
                            }
                            router.post(
                                `/fleet/tyres/${disposeTarget.id}/dispose`,
                                disposeForm.data,
                                {
                                    forceFormData: true,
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
                                <Label>Recovery / Sale Value</Label>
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
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={disposeForm.data.disposal_reason}
                                onChange={(e) =>
                                    disposeForm.setData(
                                        'disposal_reason',
                                        e.target.value,
                                    )
                                }
                            >
                                {disposalReasons.map((r) => (
                                    <option key={r.id} value={r.name}>
                                        {r.name}
                                    </option>
                                ))}
                            </select>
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
                            <Button type="submit" variant="destructive">
                                Confirm Disposal
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
