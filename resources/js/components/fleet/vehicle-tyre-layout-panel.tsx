import { router, useForm } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Disc,
    PlusCircle,
    RefreshCw,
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
import { formatAmount } from '@/lib/display-format';

export type TyreLayoutSlot = {
    position_id: string | null;
    position_key: string;
    label: string;
    axle_sequence: number;
    side: string;
    ring: string;
    occupied: boolean;
    fitment: {
        id: string;
        tyre_id: string;
        internal_number: string;
        serial_number: string;
        brand: string;
        size: string;
        installed_at: string;
        install_odometer_km: string;
        km_on_position: string;
        total_tyre_km: string;
        current_condition: string;
        retread_count: number;
        cost_per_km: string | null;
    } | null;
};

export type InStockTyreOption = {
    id: string;
    internal_number: string;
    serial_number: string;
    brand: string;
    size: string;
    condition: string;
    store_name: string;
};

export type StoreOption = {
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
    maySeeAmounts: boolean;
    slots: TyreLayoutSlot[];
    inStockOptions: InStockTyreOption[];
    stores: StoreOption[];
    catalogues: Record<
        string,
        Array<{ id: string; name: string; is_active: boolean }>
    >;
    routes: {
        install: string | null;
        replace: string | null;
        rotate: string | null;
    };
};

export function VehicleTyreLayoutPanel({
    vehicleId,
    vehicleRegistration,
    currentOdometerKm,
    today,
    canManage,
    maySeeAmounts,
    slots,
    inStockOptions,
    stores,
    catalogues,
    routes,
}: Props) {
    const [installSlot, setInstallSlot] = useState<TyreLayoutSlot | null>(null);
    const [replaceSlot, setReplaceSlot] = useState<TyreLayoutSlot | null>(null);
    const [removeSlot, setRemoveSlot] = useState<TyreLayoutSlot | null>(null);
    const [rotateOpen, setRotateOpen] = useState(false);

    const conditions = catalogues.condition?.map((c) => c.name) ?? [
        'New',
        'Good',
        'Fair',
        'Worn',
        'Retreaded',
        'Damaged',
    ];
    const removalReasons = catalogues.removal_reason?.map((c) => c.name) ?? [
        'Tread Worn',
        'Puncture / Cut',
        'Sidewall Damage',
        'Retread Due',
        'Warranty Claim',
    ];

    const installForm = useForm({
        tyre_id: '',
        vehicle_id: vehicleId,
        position_key: '',
        installed_at: today,
        odometer_km: currentOdometerKm ?? '0',
        condition: 'Good',
        tread_depth_mm: '',
        remarks: '',
    });

    const replaceForm = useForm({
        vehicle_id: vehicleId,
        old_tyre_id: '',
        new_tyre_id: '',
        replaced_at: today,
        odometer_km: currentOdometerKm ?? '0',
        removal_reason: removalReasons[0] ?? 'Tread Worn',
        old_condition: 'Worn',
        next_destination: 'retread',
        return_store_id: stores[0]?.id ?? '',
        new_condition: 'New',
        remarks: '',
    });

    const removeForm = useForm({
        removed_at: today,
        odometer_km: currentOdometerKm ?? '0',
        removal_reason: removalReasons[0] ?? 'Tread Worn',
        condition: 'Worn',
        tread_depth_mm: '',
        next_destination: 'in_stock',
        return_store_id: stores[0]?.id ?? '',
        remarks: '',
    });

    const rotateForm = useForm({
        vehicle_id: vehicleId,
        from_position_key: '',
        to_position_key: '',
        rotation_date: today,
        odometer_km: currentOdometerKm ?? '0',
        remarks: '',
    });

    const occupiedSlots = slots.filter((s) => s.occupied && s.fitment);

    // Group positions by axle_sequence for a crisp visual layout
    const axlesMap = new Map<number, TyreLayoutSlot[]>();
    for (const slot of slots) {
        const list = axlesMap.get(slot.axle_sequence) ?? [];
        list.push(slot);
        axlesMap.set(slot.axle_sequence, list);
    }
    const orderedAxles = Array.from(axlesMap.entries()).sort(
        ([a], [b]) => a - b,
    );

    function openInstall(slot: TyreLayoutSlot) {
        installForm.reset();
        installForm.setData({
            tyre_id: inStockOptions[0]?.id ?? '',
            vehicle_id: vehicleId,
            position_key: slot.position_key,
            installed_at: today,
            odometer_km: currentOdometerKm ?? '0',
            condition: inStockOptions[0]?.condition ?? 'New',
            tread_depth_mm: '',
            remarks: '',
        });
        setInstallSlot(slot);
    }

    function openReplace(slot: TyreLayoutSlot) {
        if (!slot.fitment) {
            return;
        }
        replaceForm.reset();
        replaceForm.setData({
            vehicle_id: vehicleId,
            old_tyre_id: slot.fitment.tyre_id,
            new_tyre_id: inStockOptions[0]?.id ?? '',
            replaced_at: today,
            odometer_km:
                currentOdometerKm ?? slot.fitment.install_odometer_km ?? '0',
            removal_reason: removalReasons[0] ?? 'Tread Worn',
            old_condition: 'Worn',
            next_destination: 'retread',
            return_store_id: stores[0]?.id ?? '',
            new_condition: inStockOptions[0]?.condition ?? 'New',
            remarks: '',
        });
        setReplaceSlot(slot);
    }

    function openRemove(slot: TyreLayoutSlot) {
        if (!slot.fitment) {
            return;
        }
        removeForm.reset();
        removeForm.setData({
            removed_at: today,
            odometer_km:
                currentOdometerKm ?? slot.fitment.install_odometer_km ?? '0',
            removal_reason: removalReasons[0] ?? 'Tread Worn',
            condition: 'Worn',
            tread_depth_mm: '',
            next_destination: 'in_stock',
            return_store_id: stores[0]?.id ?? '',
            remarks: '',
        });
        setRemoveSlot(slot);
    }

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
        router.post(
            `/fleet/tyres/${removeSlot.fitment.tyre_id}/remove`,
            removeForm.data,
            {
                preserveScroll: true,
                onSuccess: () => setRemoveSlot(null),
            },
        );
    }

    function submitRotate(e: FormEvent) {
        e.preventDefault();
        if (!routes.rotate) {
            return;
        }
        rotateForm.post(routes.rotate, {
            preserveScroll: true,
            onSuccess: () => setRotateOpen(false),
        });
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border bg-card p-3">
                <div>
                    <h3 className="text-sm font-semibold text-foreground">
                        Visual Wheel & Axle Positions — {vehicleRegistration}
                    </h3>
                    <p className="text-xs text-muted-foreground">
                        Install, replace, rotate, or remove tyres directly from
                        their physical position.
                    </p>
                </div>
                {canManage && routes.rotate && occupiedSlots.length > 0 ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="gap-1.5"
                        onClick={() => {
                            rotateForm.setData({
                                vehicle_id: vehicleId,
                                from_position_key:
                                    occupiedSlots[0]?.position_key ?? '',
                                to_position_key:
                                    slots.find(
                                        (s) =>
                                            s.position_key !==
                                            occupiedSlots[0]?.position_key,
                                    )?.position_key ?? '',
                                rotation_date: today,
                                odometer_km: currentOdometerKm ?? '0',
                                remarks: '',
                            });
                            setRotateOpen(true);
                        }}
                    >
                        <ArrowLeftRight className="size-3.5" />
                        Rotate Tyres
                    </Button>
                ) : null}
            </div>

            <div className="space-y-3">
                {orderedAxles.map(([axleSeq, axleSlots]) => (
                    <div
                        key={axleSeq}
                        className="rounded-lg border border-border bg-muted/20 p-3"
                    >
                        <div className="mb-2 flex items-center justify-between">
                            <span className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">
                                {axleSeq >= 90
                                    ? 'Spare Tyre Rack'
                                    : `Axle ${axleSeq}`}
                            </span>
                            <span className="text-xs text-muted-foreground">
                                {axleSlots.filter((s) => s.occupied).length} /{' '}
                                {axleSlots.length} fitted
                            </span>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            {axleSlots.map((slot) => (
                                <div
                                    key={slot.position_key}
                                    className={`flex flex-col justify-between rounded-md border p-3 ${
                                        slot.occupied
                                            ? 'border-emerald-200 bg-card shadow-xs'
                                            : 'border-dashed border-slate-300 bg-background/60'
                                    }`}
                                >
                                    <div>
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-foreground">
                                                <Disc className="size-3.5 text-muted-foreground" />
                                                {slot.position_key}
                                            </span>
                                            <Badge
                                                variant={
                                                    slot.occupied
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {slot.occupied
                                                    ? (slot.fitment
                                                          ?.current_condition ??
                                                      'Fitted')
                                                    : 'Vacant'}
                                            </Badge>
                                        </div>
                                        <p className="mt-0.5 text-[11px] text-muted-foreground">
                                            {slot.label}
                                        </p>

                                        {slot.fitment ? (
                                            <div className="mt-2 space-y-1 border-t border-border/60 pt-2 text-xs">
                                                <p className="font-medium text-foreground">
                                                    {
                                                        slot.fitment
                                                            .internal_number
                                                    }{' '}
                                                    · {slot.fitment.brand}
                                                </p>
                                                <p className="text-muted-foreground">
                                                    SN:{' '}
                                                    {slot.fitment.serial_number}{' '}
                                                    ({slot.fitment.size})
                                                </p>
                                                <p className="text-muted-foreground">
                                                    Fitted:{' '}
                                                    {formatDisplayDate(
                                                        slot.fitment
                                                            .installed_at,
                                                    )}{' '}
                                                    @{' '}
                                                    {
                                                        slot.fitment
                                                            .install_odometer_km
                                                    }{' '}
                                                    km
                                                </p>
                                                <div className="flex flex-wrap items-center justify-between gap-1 text-[11px] text-foreground">
                                                    <span>
                                                        Run:{' '}
                                                        <strong>
                                                            {
                                                                slot.fitment
                                                                    .km_on_position
                                                            }{' '}
                                                            km
                                                        </strong>
                                                    </span>
                                                    {maySeeAmounts ? (
                                                        <span>
                                                            Cost/km:{' '}
                                                            {slot.fitment
                                                                .cost_per_km
                                                                ? formatAmount(
                                                                      slot
                                                                          .fitment
                                                                          .cost_per_km,
                                                                  )
                                                                : 'N/A'}
                                                        </span>
                                                    ) : null}
                                                </div>
                                            </div>
                                        ) : (
                                            <p className="mt-3 text-xs text-muted-foreground">
                                                No tyre currently installed.
                                            </p>
                                        )}
                                    </div>

                                    {canManage ? (
                                        <div className="mt-3 flex flex-wrap gap-1.5 border-t border-border/50 pt-2">
                                            {!slot.occupied ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="primary"
                                                    className="h-7 gap-1 px-2 text-xs"
                                                    disabled={
                                                        inStockOptions.length ===
                                                        0
                                                    }
                                                    onClick={() =>
                                                        openInstall(slot)
                                                    }
                                                >
                                                    <PlusCircle className="size-3" />
                                                    Install
                                                </Button>
                                            ) : (
                                                <>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        className="h-7 gap-1 px-2 text-xs"
                                                        disabled={
                                                            inStockOptions.length ===
                                                            0
                                                        }
                                                        onClick={() =>
                                                            openReplace(slot)
                                                        }
                                                    >
                                                        <RefreshCw className="size-3" />
                                                        Replace
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        className="h-7 gap-1 px-2 text-xs text-destructive hover:text-destructive"
                                                        onClick={() =>
                                                            openRemove(slot)
                                                        }
                                                    >
                                                        <Trash2 className="size-3" />
                                                        Remove
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                    ) : null}
                                </div>
                            ))}
                        </div>
                    </div>
                ))}
            </div>

            {/* Install Tyre Modal */}
            <Dialog
                open={installSlot !== null}
                onOpenChange={(open) => !open && setInstallSlot(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Install Tyre — {installSlot?.position_key} (
                            {installSlot?.label})
                        </DialogTitle>
                        <DialogDescription>
                            Select an available in-stock tyre and record fitment
                            odometer.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitInstall} className="space-y-3">
                        <div className="space-y-1">
                            <Label>Available Tyre *</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={installForm.data.tyre_id}
                                onChange={(e) =>
                                    installForm.setData(
                                        'tyre_id',
                                        e.target.value,
                                    )
                                }
                                required
                            >
                                <option value="">Select tyre</option>
                                {inStockOptions.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.internal_number} · {t.serial_number}{' '}
                                        ({t.brand} {t.size} — {t.store_name})
                                    </option>
                                ))}
                            </select>
                            <InputError message={installForm.errors.tyre_id} />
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
                                <InputError
                                    message={installForm.errors.odometer_km}
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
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
                                <Label>Tread Depth (mm)</Label>
                                <Input
                                    type="number"
                                    step="0.1"
                                    value={installForm.data.tread_depth_mm}
                                    onChange={(e) =>
                                        installForm.setData(
                                            'tread_depth_mm',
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
                                onClick={() => setInstallSlot(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={installForm.processing}
                            >
                                Confirm Installation
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Replace Tyre Modal */}
            <Dialog
                open={replaceSlot !== null}
                onOpenChange={(open) => !open && setReplaceSlot(null)}
            >
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            Replace Tyre — {replaceSlot?.position_key}
                        </DialogTitle>
                        <DialogDescription>
                            Atomically removes{' '}
                            {replaceSlot?.fitment?.internal_number} and installs
                            replacement tyre on {replaceSlot?.position_key}.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitReplace} className="space-y-3">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Removal Reason *</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={replaceForm.data.removal_reason}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'removal_reason',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {removalReasons.map((r) => (
                                        <option key={r} value={r}>
                                            {r}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>Old Tyre Destination *</Label>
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
                        {replaceForm.data.next_destination === 'in_stock' ? (
                            <div className="space-y-1">
                                <Label>Return Store *</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={replaceForm.data.return_store_id}
                                    onChange={(e) =>
                                        replaceForm.setData(
                                            'return_store_id',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    <option value="">Select store</option>
                                    {stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.store_code} · {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label>Replacement Tyre (In Stock) *</Label>
                            <select
                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                value={replaceForm.data.new_tyre_id}
                                onChange={(e) =>
                                    replaceForm.setData(
                                        'new_tyre_id',
                                        e.target.value,
                                    )
                                }
                                required
                            >
                                <option value="">
                                    Select replacement tyre
                                </option>
                                {inStockOptions.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.internal_number} · {t.serial_number}{' '}
                                        ({t.brand} {t.size})
                                    </option>
                                ))}
                            </select>
                            <InputError
                                message={replaceForm.errors.new_tyre_id}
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
                                <InputError
                                    message={replaceForm.errors.odometer_km}
                                />
                            </div>
                        </div>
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
                                Complete Replacement
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Remove Tyre Modal */}
            <Dialog
                open={removeSlot !== null}
                onOpenChange={(open) => !open && setRemoveSlot(null)}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Remove Tyre — {removeSlot?.fitment?.internal_number}{' '}
                            ({removeSlot?.position_key})
                        </DialogTitle>
                        <DialogDescription>
                            Closes the current vehicle fitment stint and moves
                            the tyre to its next destination.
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
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Removal Reason *</Label>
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
                                        <option key={r} value={r}>
                                            {r}
                                        </option>
                                    ))}
                                </select>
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
                                <Label>Destination Store *</Label>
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
                                    <option value="">Select store</option>
                                    {stores.map((s) => (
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
                                onClick={() => setRemoveSlot(null)}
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

            {/* Rotate Tyres Modal */}
            <Dialog open={rotateOpen} onOpenChange={setRotateOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Rotate Tyres — {vehicleRegistration}
                        </DialogTitle>
                        <DialogDescription>
                            Move an active tyre to a vacant slot or swap two
                            installed positions atomically without resetting
                            cumulative km.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitRotate} className="space-y-3">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>From Position *</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={rotateForm.data.from_position_key}
                                    onChange={(e) =>
                                        rotateForm.setData(
                                            'from_position_key',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {occupiedSlots.map((s) => (
                                        <option
                                            key={s.position_key}
                                            value={s.position_key}
                                        >
                                            {s.position_key} (
                                            {s.fitment?.internal_number})
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label>To Position *</Label>
                                <select
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={rotateForm.data.to_position_key}
                                    onChange={(e) =>
                                        rotateForm.setData(
                                            'to_position_key',
                                            e.target.value,
                                        )
                                    }
                                    required
                                >
                                    {slots.map((s) => (
                                        <option
                                            key={s.position_key}
                                            value={s.position_key}
                                        >
                                            {s.position_key}{' '}
                                            {s.occupied && s.fitment
                                                ? `(Swap w/ ${s.fitment.internal_number})`
                                                : '(Vacant)'}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1">
                                <Label>Rotation Date *</Label>
                                <Input
                                    type="date"
                                    value={rotateForm.data.rotation_date}
                                    onChange={(e) =>
                                        rotateForm.setData(
                                            'rotation_date',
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
                                    value={rotateForm.data.odometer_km}
                                    onChange={(e) =>
                                        rotateForm.setData(
                                            'odometer_km',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <InputError
                                    message={rotateForm.errors.odometer_km}
                                />
                            </div>
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setRotateOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={rotateForm.processing}
                            >
                                Confirm Rotation
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
