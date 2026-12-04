import { useForm } from '@inertiajs/react';
import {
    Activity,
    BatteryCharging,
    PlusCircle,
    RefreshCw,
    Settings2,
    Trash2,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import InputError from '@/components/input-error';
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
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';

export type BatterySlot = {
    position_key: string;
    label: string;
    occupied: boolean;
    fitment: {
        id: string;
        battery_id: string;
        internal_number: string;
        serial_number: string;
        brand: string;
        voltage: string;
        capacity_ah: string;
        installed_at: string;
        install_odometer_km: string;
        current_condition: string;
        warranty_status_label: string;
        warranty_expiry_date: string | null;
    } | null;
};

export type InStockBatteryOption = {
    id: string;
    internal_number: string;
    serial_number: string;
    brand: string;
    voltage: string;
    capacity_ah: string;
    condition: string;
    store_name: string;
};

type StoreOption = {
    id: string;
    store_code: string;
    name: string;
};

type Props = {
    vehicleId: string;
    vehicleRegistration: string;
    currentOdometerKm: string | null;
    today: string;
    canManage: boolean;
    slotCount: number;
    slots: BatterySlot[];
    inStockOptions: InStockBatteryOption[];
    stores: StoreOption[];
    catalogues: Record<
        string,
        Array<{ id: string; name: string; is_active: boolean }>
    >;
    routes: {
        install: string | null;
        replace: string | null;
        slot_config: string | null;
    };
};

export function VehicleBatteryPanel({
    vehicleId,
    vehicleRegistration,
    currentOdometerKm,
    today,
    canManage,
    slotCount,
    slots,
    inStockOptions,
    stores,
    catalogues,
    routes,
}: Props) {
    const [installSlot, setInstallSlot] = useState<BatterySlot | null>(null);
    const [replaceSlot, setReplaceSlot] = useState<BatterySlot | null>(null);
    const [removeSlot, setRemoveSlot] = useState<BatterySlot | null>(null);
    const [inspectSlot, setInspectSlot] = useState<BatterySlot | null>(null);
    const [configOpen, setConfigOpen] = useState(false);

    const conditions = catalogues.condition?.map((c) => c.name) ?? [
        'New',
        'Good',
        'Weak',
        'Discharged',
        'Damaged',
    ];
    const removalReasons = catalogues.removal_reason?.map((c) => c.name) ?? [
        'Weak / End of Life',
        'Discharged / Charging',
        'Warranty Claim',
        'Old Battery Exchange',
    ];

    const installForm = useForm({
        battery_id: '',
        vehicle_id: vehicleId,
        position_key: '',
        installed_at: today,
        odometer_km: currentOdometerKm ?? '0',
        condition: 'New',
        remarks: '',
    });

    const replaceForm = useForm({
        vehicle_id: vehicleId,
        old_battery_id: '',
        new_battery_id: '',
        replaced_at: today,
        odometer_km: currentOdometerKm ?? '0',
        removal_reason: removalReasons[0] ?? 'Weak / End of Life',
        old_condition: 'Weak',
        next_destination: 'repair',
        return_store_id: stores[0]?.id ?? '',
        is_exchange: false,
        exchange_credit_amount: '',
        is_warranty_replacement: false,
        new_condition: 'New',
        remarks: '',
    });

    const removeForm = useForm({
        removed_at: today,
        odometer_km: currentOdometerKm ?? '0',
        removal_reason: removalReasons[0] ?? 'Discharged / Charging',
        condition: 'Weak',
        next_destination: 'in_stock',
        return_store_id: stores[0]?.id ?? '',
        remarks: '',
    });

    const inspectForm = useForm({
        inspection_date: today,
        odometer_km: currentOdometerKm ?? '',
        voltage_reading: '',
        condition: 'Good',
        charging_condition: 'Normal',
        observed_issues: '',
        recommended_action: '',
        next_inspection_date: '',
    });

    const configForm = useForm({
        slot_count: String(slotCount),
    });

    function submitInstall(e: FormEvent) {
        e.preventDefault();
        if (!routes.install) {
            return;
        }
        installForm.post(routes.install, {
            preserveScroll: true,
            onSuccess: () => setInstallSlot(null),
        });
    }

    function submitReplace(e: FormEvent) {
        e.preventDefault();
        if (!routes.replace) {
            return;
        }
        replaceForm.post(routes.replace, {
            preserveScroll: true,
            onSuccess: () => setReplaceSlot(null),
        });
    }

    function submitRemove(e: FormEvent) {
        e.preventDefault();
        if (!removeSlot?.fitment) {
            return;
        }
        removeForm.post(
            `/fleet/batteries/${removeSlot.fitment.battery_id}/remove`,
            {
                preserveScroll: true,
                onSuccess: () => setRemoveSlot(null),
            },
        );
    }

    function submitInspect(e: FormEvent) {
        e.preventDefault();
        if (!inspectSlot?.fitment) {
            return;
        }
        inspectForm.post(
            `/fleet/batteries/${inspectSlot.fitment.battery_id}/inspect`,
            {
                preserveScroll: true,
                onSuccess: () => setInspectSlot(null),
            },
        );
    }

    function submitConfig(e: FormEvent) {
        e.preventDefault();
        if (!routes.slot_config) {
            return;
        }
        configForm.patch(routes.slot_config, {
            preserveScroll: true,
            onSuccess: () => setConfigOpen(false),
        });
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border bg-card px-4 py-3">
                <div>
                    <h3 className="flex items-center gap-2 text-sm font-semibold">
                        <BatteryCharging className="size-4 text-primary" />
                        Battery Bank &amp; Position Layout —{' '}
                        {vehicleRegistration}
                    </h3>
                    <p className="text-xs text-muted-foreground">
                        {slots.filter((s) => s.occupied).length} /{' '}
                        {slots.length} battery position(s) installed ·
                        Configurable multi-battery bank
                    </p>
                </div>
                {canManage && routes.slot_config ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            configForm.setData('slot_count', String(slotCount));
                            setConfigOpen(true);
                        }}
                    >
                        <Settings2 className="mr-1.5 size-3.5" />
                        Configure Slots ({slotCount})
                    </Button>
                ) : null}
            </div>

            <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                {slots.map((slot) => (
                    <div
                        key={slot.position_key}
                        className="rounded-lg border border-border bg-card p-3"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                {slot.label}
                            </span>
                            <Badge
                                variant={
                                    slot.occupied ? 'secondary' : 'outline'
                                }
                            >
                                {slot.occupied ? 'Installed' : 'Empty Slot'}
                            </Badge>
                        </div>

                        {slot.occupied && slot.fitment ? (
                            <div className="mt-2 space-y-1.5 text-xs">
                                <p className="text-sm font-semibold">
                                    {slot.fitment.internal_number} ·{' '}
                                    {slot.fitment.brand}
                                </p>
                                <p className="text-muted-foreground">
                                    S/N: {slot.fitment.serial_number} ·{' '}
                                    {slot.fitment.voltage} /{' '}
                                    {slot.fitment.capacity_ah}
                                </p>
                                <p className="text-muted-foreground">
                                    Installed{' '}
                                    {formatDisplayDate(
                                        slot.fitment.installed_at,
                                    )}{' '}
                                    at {slot.fitment.install_odometer_km} km
                                </p>
                                <div className="flex flex-wrap gap-1.5 pt-1">
                                    <Badge variant="outline">
                                        {slot.fitment.current_condition}
                                    </Badge>
                                    <Badge variant="outline">
                                        {slot.fitment.warranty_status_label}
                                    </Badge>
                                </div>

                                {canManage ? (
                                    <div className="flex flex-wrap gap-1.5 pt-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-7 px-2 text-xs"
                                            onClick={() => {
                                                inspectForm.setData({
                                                    inspection_date: today,
                                                    odometer_km:
                                                        currentOdometerKm ?? '',
                                                    voltage_reading: '',
                                                    condition:
                                                        slot.fitment
                                                            ?.current_condition ??
                                                        'Good',
                                                    charging_condition:
                                                        'Normal',
                                                    observed_issues: '',
                                                    recommended_action: '',
                                                    next_inspection_date: '',
                                                });
                                                setInspectSlot(slot);
                                            }}
                                        >
                                            <Activity className="mr-1 size-3" />
                                            Inspect
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-7 px-2 text-xs"
                                            onClick={() => {
                                                replaceForm.setData({
                                                    vehicle_id: vehicleId,
                                                    old_battery_id:
                                                        slot.fitment
                                                            ?.battery_id ?? '',
                                                    new_battery_id:
                                                        inStockOptions[0]?.id ??
                                                        '',
                                                    replaced_at: today,
                                                    odometer_km:
                                                        currentOdometerKm ??
                                                        '0',
                                                    removal_reason:
                                                        removalReasons[0] ??
                                                        'Weak / End of Life',
                                                    old_condition: 'Weak',
                                                    next_destination: 'repair',
                                                    return_store_id:
                                                        stores[0]?.id ?? '',
                                                    is_exchange: false,
                                                    exchange_credit_amount: '',
                                                    is_warranty_replacement: false,
                                                    new_condition: 'New',
                                                    remarks: '',
                                                });
                                                setReplaceSlot(slot);
                                            }}
                                        >
                                            <RefreshCw className="mr-1 size-3" />
                                            Replace
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-7 px-2 text-xs text-destructive hover:text-destructive"
                                            onClick={() => {
                                                removeForm.setData({
                                                    removed_at: today,
                                                    odometer_km:
                                                        currentOdometerKm ??
                                                        '0',
                                                    removal_reason:
                                                        removalReasons[0] ??
                                                        'Discharged / Charging',
                                                    condition: 'Weak',
                                                    next_destination:
                                                        'in_stock',
                                                    return_store_id:
                                                        stores[0]?.id ?? '',
                                                    remarks: '',
                                                });
                                                setRemoveSlot(slot);
                                            }}
                                        >
                                            <Trash2 className="mr-1 size-3" />
                                            Remove
                                        </Button>
                                    </div>
                                ) : null}
                            </div>
                        ) : (
                            <div className="mt-3 space-y-2">
                                <p className="text-xs text-muted-foreground">
                                    No battery fitted in {slot.position_key}.
                                </p>
                                {canManage ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="primary"
                                        className="h-7 px-2 text-xs"
                                        onClick={() => {
                                            installForm.setData({
                                                battery_id:
                                                    inStockOptions[0]?.id ?? '',
                                                vehicle_id: vehicleId,
                                                position_key: slot.position_key,
                                                installed_at: today,
                                                odometer_km:
                                                    currentOdometerKm ?? '0',
                                                condition: 'New',
                                                remarks: '',
                                            });
                                            setInstallSlot(slot);
                                        }}
                                    >
                                        <PlusCircle className="mr-1 size-3" />
                                        Install Battery
                                    </Button>
                                ) : null}
                            </div>
                        )}
                    </div>
                ))}
            </div>

            {/* Install Battery Modal */}
            <Dialog
                open={installSlot !== null}
                onOpenChange={(o) => !o && setInstallSlot(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Install Battery — {installSlot?.label}
                        </DialogTitle>
                        <DialogDescription>
                            Select an available in-stock battery for{' '}
                            {vehicleRegistration}.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitInstall} className="space-y-3">
                        <div className="space-y-1">
                            <Label>Available Battery *</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={installForm.data.battery_id}
                                onChange={(e) =>
                                    installForm.setData(
                                        'battery_id',
                                        e.target.value,
                                    )
                                }
                                required
                            >
                                <option value="">Select battery...</option>
                                {inStockOptions.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.internal_number} · {b.brand} (
                                        {b.voltage} / {b.capacity_ah}) —{' '}
                                        {b.store_name}
                                    </option>
                                ))}
                            </select>
                            <InputError
                                message={installForm.errors.battery_id}
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Install Date *</Label>
                                <Input
                                    type="date"
                                    value={installForm.data.installed_at}
                                    onChange={(e) =>
                                        installForm.setData(
                                            'installed_at',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Odometer (km) *</Label>
                                <Input
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    value={installForm.data.odometer_km}
                                    onChange={(e) =>
                                        installForm.setData(
                                            'odometer_km',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label>Condition</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={installForm.data.condition}
                                onChange={(e) =>
                                    installForm.setData(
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
                            <Label>Remarks</Label>
                            <Input
                                value={installForm.data.remarks}
                                onChange={(e) =>
                                    installForm.setData(
                                        'remarks',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setInstallSlot(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={installForm.processing}
                            >
                                Confirm Install
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Replace Battery Modal */}
            <Dialog
                open={replaceSlot !== null}
                onOpenChange={(o) => !o && setReplaceSlot(null)}
            >
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Replace Battery — {replaceSlot?.label} (
                            {replaceSlot?.fitment?.internal_number})
                        </DialogTitle>
                        <DialogDescription>
                            Atomically removes the current battery and fits the
                            replacement battery into {replaceSlot?.position_key}
                            .
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitReplace} className="space-y-3">
                        <div className="space-y-1">
                            <Label>Replacement In-Stock Battery *</Label>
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
                                    Select replacement battery...
                                </option>
                                {inStockOptions.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        {b.internal_number} · {b.brand} (
                                        {b.voltage} / {b.capacity_ah}) —{' '}
                                        {b.store_name}
                                    </option>
                                ))}
                            </select>
                            <InputError
                                message={replaceForm.errors.new_battery_id}
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Replacement Date *</Label>
                                <Input
                                    type="date"
                                    value={replaceForm.data.replaced_at}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'replaced_at',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Odometer (km) *</Label>
                                <Input
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    value={replaceForm.data.odometer_km}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'odometer_km',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Removal Reason *</Label>
                                <Input
                                    value={replaceForm.data.removal_reason}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'removal_reason',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Old Battery Destination *</Label>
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
                                        Return to Store Stock
                                    </option>
                                    <option value="repair">
                                        Charging / Repair
                                    </option>
                                    <option value="warranty">
                                        Warranty Claim
                                    </option>
                                    <option value="scrap">Scrap</option>
                                    <option value="disposal">
                                        Old Battery Disposal / Exchange
                                    </option>
                                </select>
                            </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-4 text-xs">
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
                                <Label>
                                    Old-Battery Exchange Credit Amount
                                </Label>
                                <Input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={
                                        replaceForm.data.exchange_credit_amount
                                    }
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'exchange_credit_amount',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                        ) : null}
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setReplaceSlot(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={replaceForm.processing}
                            >
                                Confirm Replacement
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Remove Battery Modal */}
            <Dialog
                open={removeSlot !== null}
                onOpenChange={(o) => !o && setRemoveSlot(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Remove Battery —{' '}
                            {removeSlot?.fitment?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Close the current installation and route the battery
                            cleanly.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitRemove} className="space-y-3">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Removal Date *</Label>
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
                                <Label>Odometer (km) *</Label>
                                <Input
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    value={removeForm.data.odometer_km}
                                    onChange={(e) =>
                                        removeForm.setData(
                                            'odometer_km',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>
                        <div className="space-y-1">
                            <Label>Reason *</Label>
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
                        <div className="space-y-1">
                            <Label>Next Destination *</Label>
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
                                <option value="repair">
                                    Charging / Repair
                                </option>
                                <option value="warranty">Warranty Claim</option>
                                <option value="scrap">Scrap</option>
                                <option value="disposal">Disposal</option>
                            </select>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRemoveSlot(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={removeForm.processing}
                            >
                                Confirm Removal
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Periodic Inspection Modal */}
            <Dialog
                open={inspectSlot !== null}
                onOpenChange={(o) => !o && setInspectSlot(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Record Inspection —{' '}
                            {inspectSlot?.fitment?.internal_number}
                        </DialogTitle>
                        <DialogDescription>
                            Log observed battery condition, voltage reading, and
                            optional next inspection date.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitInspect} className="space-y-3">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Inspection Date *</Label>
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
                                <Input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={inspectForm.data.voltage_reading}
                                    onChange={(e) =>
                                        inspectForm.setData(
                                            'voltage_reading',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="e.g. 12.60"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Battery Condition *</Label>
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
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Recommended Action</Label>
                                <Input
                                    value={inspectForm.data.recommended_action}
                                    onChange={(e) =>
                                        inspectForm.setData(
                                            'recommended_action',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label>Next Inspection Date</Label>
                                <Input
                                    type="date"
                                    value={
                                        inspectForm.data.next_inspection_date
                                    }
                                    onChange={(e) =>
                                        inspectForm.setData(
                                            'next_inspection_date',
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
                                onClick={() => setInspectSlot(null)}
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

            {/* Configure Multi-Battery Slots */}
            <Dialog open={configOpen} onOpenChange={setConfigOpen}>
                <DialogContent className="max-w-sm">
                    <DialogHeader>
                        <DialogTitle>
                            Configure Battery Slots — {vehicleRegistration}
                        </DialogTitle>
                        <DialogDescription>
                            Set how many physical batteries this vehicle bank
                            supports (1 to 6).
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitConfig} className="space-y-3">
                        <div className="space-y-1">
                            <Label>Battery Slot Count *</Label>
                            <Input
                                type="number"
                                min={1}
                                max={6}
                                value={configForm.data.slot_count}
                                onChange={(e) =>
                                    configForm.setData(
                                        'slot_count',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                            <InputError
                                message={configForm.errors.slot_count}
                            />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setConfigOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={configForm.processing}
                            >
                                Update Configuration
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
