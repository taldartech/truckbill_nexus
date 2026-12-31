import { Head, Link, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    BatteryCharging,
    Disc,
    FileText,
    Gauge,
    History,
    RefreshCw,
    UserMinus,
    UserPlus,
    Wrench,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    ArchivedRecordBanner,
    type ArchivedRecordInfo,
} from '@/components/archived-record-banner';
import {
    FbCompactTable,
    FbDetailCard,
    FbDetailPage,
    FbInfoGrid,
    FbInfoItem,
} from '@/components/fb-detail';
import {
    VehicleBatteryPanel,
    type BatterySlot,
    type InStockBatteryOption,
} from '@/components/fleet/vehicle-battery-panel';
import {
    VehicleTyreLayoutPanel,
    type InStockTyreOption,
    type StoreOption,
    type TyreLayoutSlot,
} from '@/components/fleet/vehicle-tyre-layout-panel';
import InputError from '@/components/input-error';
import {
    DocumentDrawer,
    DocumentSectionList,
    type DocumentDrawerProps,
} from '@/components/masters/document-drawer';
import { MasterRecordActions } from '@/components/masters/master-record-actions';
import {
    VehicleDriverAssignmentModal,
    VehicleDriverRemoveModal,
} from '@/components/masters/vehicle-driver-assignment-modal';
import type { PartyOption } from '@/components/searchable-party-select';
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
import {
    EchallanLookup,
    type EchallanLookupResult,
} from '@/components/ulip/echallan-lookup';
import {
    FastagDetails,
    type FastagDetailsPayload,
} from '@/components/ulip/fastag-details';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate, todayIsoDate } from '@/lib/dates';
import { formatAmount, formatWeightMt } from '@/lib/display-format';
import { useUlipFeature } from '@/lib/ulip-availability';

type VehicleDetail = {
    id: string;
    registration_number: string;
    registration_date: string | null;
    vehicle_type: string | null;
    make: string | null;
    model: string | null;
    manufacture_year: number | null;
    chassis_number: string | null;
    engine_number: string | null;
    capacity_mt: string | number | null;
    is_active: boolean;
    ownership: string | null;
    truck_type_name: string | null;
    tyre_layout_name: string | null;
    owner_party_name: string | null;
    primary_driver_name: string | null;
};

type DriverManagement = {
    can_manage: boolean;
    can_create_party: boolean;
    active_assignment: {
        id: string;
        driver_party_id: string;
        driver_name: string | null;
        driver_contact_number: string | null;
        assigned_from: string;
        assigned_to: string | null;
    } | null;
    history: Array<{
        id: string;
        driver_name: string;
        assigned_from: string;
        assigned_to: string | null;
        status: 'active' | 'scheduled' | 'ended';
        remarks: string | null;
    }>;
    driver_options: PartyOption[];
} | null;

type AssetWorkspace = {
    overview: {
        operational_status: string;
        operational_status_label: string;
        current_odometer_km: string | null;
        odometer_updated_at: string | null;
        upcoming_document: {
            type_name: string;
            expiry_date: string | null;
            status: string;
            status_label: string;
        } | null;
        document_warnings: Array<{
            document_id: string;
            type_name: string;
            status: string;
            message: string;
        }>;
        tyre_summary: {
            total_slots: number;
            installed_count: number;
            vacant_count: number;
        };
        battery_summary: {
            configured_slots: number;
            installed_count: number;
            vacant_count?: number;
        };
        open_job_cards_count: number;
        last_service: {
            record_number: string;
            date: string | null;
            odometer_km: string;
            description: string;
        } | null;
        next_service: {
            title: string;
            due_date: string | null;
            due_odometer_km: string | null;
            status: string;
            status_label: string;
        } | null;
        maintenance_expense_total: string | null;
        tyre_lifecycle_total: string | null;
        battery_lifecycle_total?: string | null;
    };
    documents: {
        enabled: boolean;
        items: Array<{
            id: string;
            document_type_name: string;
            document_number: string | null;
            issue_date: string | null;
            expiry_date: string | null;
            status: string;
            status_label: string;
            version: number;
            amount: string | null;
        }>;
        manage_url: string | null;
    };
    tyres: {
        enabled: boolean;
        can_manage: boolean;
        slots: TyreLayoutSlot[];
        in_stock_options: InStockTyreOption[];
        stores: StoreOption[];
        catalogues: Record<
            string,
            Array<{ id: string; name: string; is_active: boolean }>
        >;
        routes: {
            index: string | null;
            install: string | null;
            replace: string | null;
            rotate: string | null;
        };
    };
    batteries?: {
        enabled: boolean;
        can_manage: boolean;
        slot_count: number;
        slots: BatterySlot[];
        in_stock_options: InStockBatteryOption[];
        stores: StoreOption[];
        catalogues: Record<
            string,
            Array<{ id: string; name: string; is_active: boolean }>
        >;
        routes: {
            index: string | null;
            install: string | null;
            replace: string | null;
            slot_config: string | null;
        };
    };
    maintenance?: {
        enabled: boolean;
        can_manage: boolean;
        records: Array<{
            id: string;
            record_number: string;
            workflow_mode: string;
            status: string;
            status_label: string;
            date: string;
            odometer_km: string;
            category_name: string | null;
            work_description: string;
            vendor_name: string | null;
            total_cost: string | null;
        }>;
        schedules: Array<{
            id: string;
            schedule_title: string;
            schedule_basis: string;
            next_due_date: string | null;
            next_due_odometer_km: string | null;
            status: string;
            status_label: string;
        }>;
        manage_url: string | null;
        schedules_url: string | null;
    };
    timeline: Array<{
        id: string;
        category: string;
        title: string;
        description: string;
        event_date: string;
        odometer_km: string | null;
        amount: string | null;
        url: string | null;
    }>;
    today: string;
    may_see_amounts: boolean;
    can_update_odometer: boolean;
    odometer_route: string;
};

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    permissions: {
        can_create?: boolean;
        can_edit: boolean;
        can_delete: boolean;
    };
    vehicle: VehicleDetail;
    echallanRecords?: EchallanLookupResult | null;
    fastagDetails?: FastagDetailsPayload | null;
    assetWorkspace?: AssetWorkspace | null;
    driverManagement?: DriverManagement;
    documentDrawer: Omit<DocumentDrawerProps, 'open' | 'onOpenChange'> | null;
    links: {
        hub: string;
        dashboard: string;
        index: string;
        edit: string | null;
        destroy: string | null;
        documents: string;
        driverAssign?: string | null;
        driverRemove?: string | null;
        driverHistory?: string | null;
        vehicleDriversIndex?: string | null;
        partiesOptionsUrl?: string | null;
        partiesStoreUrl?: string | null;
    };
    is_archived?: boolean;
    archived_info?: ArchivedRecordInfo | null;
};

type WorkspaceTab =
    | 'overview'
    | 'documents'
    | 'tyres'
    | 'batteries'
    | 'maintenance'
    | 'timeline';

function humanizeVehicleType(value: string | null): string {
    if (!value) {
        return '—';
    }
    const normalized = value.trim().toLowerCase();
    if (normalized === 'truck') {
        return 'Truck';
    }
    if (normalized === 'trailer') {
        return 'Trailer';
    }
    return value;
}

function ownershipLabel(value: string | null): string {
    if (!value) {
        return '—';
    }
    if (value === 'own') {
        return 'Own Vehicle';
    }
    if (value === 'market') {
        return 'Market Vehicle';
    }
    return value;
}

export default function VehicleShow({
    permissions,
    vehicle,
    echallanRecords = null,
    fastagDetails = null,
    assetWorkspace = null,
    driverManagement = null,
    documentDrawer,
    links,
    is_archived = false,
    archived_info = null,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null; warning?: string | null };
    }>().props;
    const [docsOpen, setDocsOpen] = useState(false);
    const isMarket = vehicle.ownership === 'market';
    const [assignModalOpen, setAssignModalOpen] = useState(false);
    const [removeModalOpen, setRemoveModalOpen] = useState(false);
    const [activeTab, setActiveTab] = useState<WorkspaceTab>('overview');
    const [odoOpen, setOdoOpen] = useState(false);
    const echallanLookupAvailable = useUlipFeature('echallan_lookup');
    const canFetchEchallans =
        !is_archived &&
        echallanLookupAvailable &&
        Boolean(permissions.can_edit || permissions.can_create);
    const hasSavedEchallans =
        (echallanRecords?.pending_count ?? 0) +
            (echallanRecords?.disposed_count ?? 0) >
        0;
    const today = assetWorkspace?.today ?? todayIsoDate();

    const odoForm = useForm({
        odometer_km: assetWorkspace?.overview.current_odometer_km ?? '0',
        is_meter_correction: false,
        remark: '',
    });

    function submitOdometer(e: FormEvent) {
        e.preventDefault();
        if (!assetWorkspace?.odometer_route) {
            return;
        }
        odoForm.post(assetWorkspace.odometer_route, {
            preserveScroll: true,
            onSuccess: () => setOdoOpen(false),
        });
    }

    return (
        <>
            <Head title={vehicle.registration_number} />
            <FbDetailPage
                backHref={is_archived ? links.index : undefined}
                backLabel="Back to Archived Trucks"
            >
                {is_archived ? (
                    <ArchivedRecordBanner
                        info={archived_info}
                        recordLabel="truck"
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
                {flash?.warning ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                    >
                        {flash.warning}
                    </p>
                ) : null}

                {!isMarket && assetWorkspace ? (
                    <div className="mb-4 flex flex-wrap gap-1.5 rounded-lg border border-border bg-card p-1.5">
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                activeTab === 'overview' ? 'primary' : 'ghost'
                            }
                            onClick={() => setActiveTab('overview')}
                        >
                            Overview
                        </Button>
                        {assetWorkspace.documents.enabled ? (
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    activeTab === 'documents'
                                        ? 'primary'
                                        : 'ghost'
                                }
                                onClick={() => setActiveTab('documents')}
                            >
                                <FileText className="mr-1.5 size-3.5" />
                                Documents (
                                {assetWorkspace.documents.items.length})
                            </Button>
                        ) : null}
                        {assetWorkspace.tyres.enabled ? (
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    activeTab === 'tyres' ? 'primary' : 'ghost'
                                }
                                onClick={() => setActiveTab('tyres')}
                            >
                                <Disc className="mr-1.5 size-3.5" />
                                Tyres (
                                {
                                    assetWorkspace.overview.tyre_summary
                                        .installed_count
                                }
                                /
                                {
                                    assetWorkspace.overview.tyre_summary
                                        .total_slots
                                }
                                )
                            </Button>
                        ) : null}
                        {assetWorkspace.batteries?.enabled ? (
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    activeTab === 'batteries'
                                        ? 'primary'
                                        : 'ghost'
                                }
                                onClick={() => setActiveTab('batteries')}
                            >
                                <BatteryCharging className="mr-1.5 size-3.5" />
                                Batteries (
                                {
                                    assetWorkspace.overview.battery_summary
                                        .installed_count
                                }
                                /
                                {
                                    assetWorkspace.overview.battery_summary
                                        .configured_slots
                                }
                                )
                            </Button>
                        ) : null}
                        {assetWorkspace.maintenance?.enabled ? (
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    activeTab === 'maintenance'
                                        ? 'primary'
                                        : 'ghost'
                                }
                                onClick={() => setActiveTab('maintenance')}
                            >
                                <Wrench className="mr-1.5 size-3.5" />
                                Maintenance (
                                {assetWorkspace.maintenance.records.length})
                            </Button>
                        ) : null}
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                activeTab === 'timeline' ? 'primary' : 'ghost'
                            }
                            onClick={() => setActiveTab('timeline')}
                        >
                            <History className="mr-1.5 size-3.5" />
                            Asset History ({assetWorkspace.timeline.length})
                        </Button>
                    </div>
                ) : null}

                {activeTab === 'overview' ? (
                    <>
                        {!isMarket &&
                        assetWorkspace &&
                        assetWorkspace.overview.document_warnings.length > 0 ? (
                            <div className="mb-4 flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50/70 px-3 py-2 text-xs text-amber-900">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                <div>
                                    <span className="font-semibold">
                                        Document compliance alerts:{' '}
                                    </span>
                                    {assetWorkspace.overview.document_warnings
                                        .map(
                                            (w) =>
                                                `${w.type_name} (${w.status})`,
                                        )
                                        .join(' · ')}
                                </div>
                            </div>
                        ) : null}

                        {!isMarket && assetWorkspace ? (
                            <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Operational Availability
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {
                                            assetWorkspace.overview
                                                .operational_status_label
                                        }
                                    </p>
                                </div>
                                <div className="flex items-start justify-between rounded-lg border border-border bg-card p-3">
                                    <div>
                                        <p className="text-xs text-muted-foreground">
                                            Current Odometer
                                        </p>
                                        <p className="mt-1 text-sm font-semibold">
                                            {assetWorkspace.overview
                                                .current_odometer_km
                                                ? `${assetWorkspace.overview.current_odometer_km} km`
                                                : 'Not recorded'}
                                        </p>
                                    </div>
                                    {assetWorkspace.can_update_odometer ? (
                                        <Button
                                            type="button"
                                            size="sm"
                                            className="h-7 px-2 text-xs"
                                            variant="outline"
                                            onClick={() => {
                                                odoForm.setData({
                                                    odometer_km:
                                                        assetWorkspace.overview
                                                            .current_odometer_km ??
                                                        '0',
                                                    is_meter_correction: false,
                                                    remark: '',
                                                });
                                                setOdoOpen(true);
                                            }}
                                        >
                                            <Gauge className="mr-1 size-3" />
                                            Update
                                        </Button>
                                    ) : null}
                                </div>
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Tyre &amp; Battery Fitment
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {
                                            assetWorkspace.overview.tyre_summary
                                                .installed_count
                                        }{' '}
                                        /{' '}
                                        {
                                            assetWorkspace.overview.tyre_summary
                                                .total_slots
                                        }{' '}
                                        tyres ·{' '}
                                        {
                                            assetWorkspace.overview
                                                .battery_summary.installed_count
                                        }{' '}
                                        /{' '}
                                        {
                                            assetWorkspace.overview
                                                .battery_summary
                                                .configured_slots
                                        }{' '}
                                        batteries
                                    </p>
                                </div>
                                <div className="rounded-lg border border-border bg-card p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Next Document Expiry
                                    </p>
                                    <p className="mt-1 text-sm font-semibold">
                                        {assetWorkspace.overview
                                            .upcoming_document
                                            ? `${assetWorkspace.overview.upcoming_document.type_name} (${assetWorkspace.overview.upcoming_document.expiry_date ?? 'No expiry'})`
                                            : 'All up to date'}
                                    </p>
                                    {assetWorkspace.overview.next_service ? (
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            Next Service:{' '}
                                            {
                                                assetWorkspace.overview
                                                    .next_service.title
                                            }{' '}
                                            (
                                            {
                                                assetWorkspace.overview
                                                    .next_service.status_label
                                            }
                                            )
                                        </p>
                                    ) : null}
                                </div>
                            </div>
                        ) : null}

                        <FbDetailCard
                            title={vehicle.registration_number}
                            badges={
                                <WorkspaceStatusBadge
                                    status={
                                        vehicle.is_active
                                            ? 'Active'
                                            : 'Inactive'
                                    }
                                />
                            }
                            actions={
                                <MasterRecordActions
                                    noun="vehicle"
                                    editHref={
                                        permissions.can_edit ? links.edit : null
                                    }
                                    onOpenDocuments={
                                        documentDrawer
                                            ? () => setDocsOpen(true)
                                            : undefined
                                    }
                                    documentsHref={links.documents}
                                    destroy={
                                        permissions.can_delete && links.destroy
                                            ? {
                                                  url: links.destroy,
                                                  description: `Soft-delete ${vehicle.registration_number}. History and linked records are preserved.`,
                                              }
                                            : null
                                    }
                                />
                            }
                        >
                            <FbInfoGrid>
                                <FbInfoItem
                                    label="Ownership"
                                    value={ownershipLabel(vehicle.ownership)}
                                />
                                {isMarket ? (
                                    <FbInfoItem
                                        label="Truck Owner"
                                        value={vehicle.owner_party_name}
                                    />
                                ) : null}
                                <FbInfoItem
                                    label="Truck Type"
                                    value={vehicle.truck_type_name}
                                />
                                {!isMarket ? (
                                    <FbInfoItem
                                        label="Tyre Layout"
                                        value={vehicle.tyre_layout_name}
                                    />
                                ) : null}
                                <FbInfoItem
                                    label={
                                        isMarket ? 'Driver' : 'Primary Driver'
                                    }
                                    value={
                                        driverManagement?.active_assignment
                                            ?.driver_name ??
                                        vehicle.primary_driver_name ??
                                        (vehicle.ownership === 'own'
                                            ? 'Unassigned'
                                            : '—')
                                    }
                                />
                                <FbInfoItem
                                    label="Registration Date"
                                    value={
                                        vehicle.registration_date
                                            ? formatDisplayDate(
                                                  vehicle.registration_date,
                                              )
                                            : '—'
                                    }
                                />
                                {!isMarket ? (
                                    <>
                                        <FbInfoItem
                                            label="Vehicle type"
                                            value={humanizeVehicleType(
                                                vehicle.vehicle_type,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Make"
                                            value={vehicle.make}
                                        />
                                        <FbInfoItem
                                            label="Model"
                                            value={vehicle.model}
                                        />
                                        <FbInfoItem
                                            label="Year"
                                            value={
                                                vehicle.manufacture_year !==
                                                null
                                                    ? String(
                                                          vehicle.manufacture_year,
                                                      )
                                                    : '—'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Capacity"
                                            value={formatWeightMt(
                                                vehicle.capacity_mt,
                                            )}
                                        />
                                        <FbInfoItem
                                            label="Chassis no."
                                            value={vehicle.chassis_number}
                                        />
                                        <FbInfoItem
                                            label="Engine no."
                                            value={vehicle.engine_number}
                                        />
                                    </>
                                ) : null}
                            </FbInfoGrid>
                        </FbDetailCard>

                        {is_archived ? null : (
                            <FastagDetails
                                vehicleId={vehicle.id}
                                details={fastagDetails}
                            />
                        )}

                        {canFetchEchallans || hasSavedEchallans ? (
                            <div className="mt-4">
                                <FbDetailCard title="E-Challan">
                                    <div className="px-4 py-3">
                                        <EchallanLookup
                                            vehicleId={vehicle.id}
                                            vehicleNumber={
                                                vehicle.registration_number
                                            }
                                            allowed={canFetchEchallans}
                                            saved={echallanRecords}
                                        />
                                    </div>
                                </FbDetailCard>
                            </div>
                        ) : null}

                        {documentDrawer ? (
                            <div className="mt-4">
                                <FbDetailCard
                                    title={documentDrawer.title}
                                    actions={
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="secondary"
                                            onClick={() => setDocsOpen(true)}
                                        >
                                            Manage vehicle documents
                                        </Button>
                                    }
                                >
                                    <div className="px-4 py-3">
                                        <DocumentSectionList
                                            sections={documentDrawer.sections}
                                            attachments={
                                                documentDrawer.attachments
                                            }
                                        />
                                    </div>
                                </FbDetailCard>
                            </div>
                        ) : null}

                        {driverManagement && !isMarket ? (
                            <div className="mt-4 space-y-4">
                                <FbDetailCard
                                    title="Primary Driver Assignment"
                                    actions={
                                        <>
                                            {driverManagement.can_manage &&
                                            links.driverAssign ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="primary"
                                                    className="gap-1.5"
                                                    onClick={() =>
                                                        setAssignModalOpen(true)
                                                    }
                                                >
                                                    {driverManagement.active_assignment ? (
                                                        <>
                                                            <RefreshCw className="size-3.5" />
                                                            Change Driver
                                                        </>
                                                    ) : (
                                                        <>
                                                            <UserPlus className="size-3.5" />
                                                            Assign Driver
                                                        </>
                                                    )}
                                                </Button>
                                            ) : null}
                                            {driverManagement.can_manage &&
                                            driverManagement.active_assignment &&
                                            links.driverRemove ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="gap-1.5 text-destructive hover:text-destructive"
                                                    onClick={() =>
                                                        setRemoveModalOpen(true)
                                                    }
                                                >
                                                    <UserMinus className="size-3.5" />
                                                    Remove Driver
                                                </Button>
                                            ) : null}
                                            {links.driverHistory ? (
                                                <Button
                                                    asChild
                                                    size="sm"
                                                    variant="outline"
                                                >
                                                    <Link
                                                        href={
                                                            links.driverHistory
                                                        }
                                                    >
                                                        <History className="size-3.5" />
                                                        Full History
                                                    </Link>
                                                </Button>
                                            ) : null}
                                        </>
                                    }
                                >
                                    <FbInfoGrid>
                                        <FbInfoItem
                                            label="Primary driver"
                                            value={
                                                driverManagement
                                                    .active_assignment
                                                    ?.driver_name ??
                                                vehicle.primary_driver_name ??
                                                'Unassigned'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Driver contact"
                                            value={
                                                driverManagement
                                                    .active_assignment
                                                    ?.driver_contact_number ??
                                                '—'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Assignment date"
                                            value={
                                                driverManagement
                                                    .active_assignment
                                                    ?.assigned_from
                                                    ? formatDisplayDate(
                                                          driverManagement
                                                              .active_assignment
                                                              .assigned_from,
                                                      )
                                                    : '—'
                                            }
                                        />
                                    </FbInfoGrid>
                                </FbDetailCard>

                                <FbCompactTable
                                    title="Recent Driver Assignments"
                                    count={driverManagement.history.length}
                                    headers={[
                                        'Driver',
                                        'Effective From',
                                        'Effective To',
                                        'Status',
                                        'Remarks',
                                    ]}
                                    empty="No driver assignment history recorded yet."
                                >
                                    {driverManagement.history.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-t border-slate-100"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {row.driver_name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {formatDisplayDate(
                                                    row.assigned_from,
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.assigned_to
                                                    ? formatDisplayDate(
                                                          row.assigned_to,
                                                      )
                                                    : 'Ongoing'}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Badge
                                                    variant={
                                                        row.status === 'active'
                                                            ? 'secondary'
                                                            : row.status ===
                                                                'scheduled'
                                                              ? 'default'
                                                              : 'outline'
                                                    }
                                                >
                                                    {row.status === 'active'
                                                        ? 'Active'
                                                        : row.status ===
                                                            'scheduled'
                                                          ? 'Scheduled'
                                                          : 'Ended'}
                                                </Badge>
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.remarks ?? '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </FbCompactTable>
                            </div>
                        ) : null}
                    </>
                ) : null}

                {activeTab === 'documents' && assetWorkspace ? (
                    <FbDetailCard
                        title={`Vehicle Documents — ${vehicle.registration_number}`}
                        actions={
                            assetWorkspace.documents.manage_url ? (
                                <Button asChild size="sm" variant="primary">
                                    <Link
                                        href={
                                            assetWorkspace.documents.manage_url
                                        }
                                    >
                                        Manage & Renew Documents
                                    </Link>
                                </Button>
                            ) : null
                        }
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full border-collapse text-left text-sm">
                                <thead className="bg-muted/40 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">
                                            Document Type
                                        </th>
                                        <th className="px-3 py-2">Number</th>
                                        <th className="px-3 py-2">Expiry</th>
                                        <th className="px-3 py-2">Version</th>
                                        <th className="px-3 py-2">Status</th>
                                        {assetWorkspace.may_see_amounts ? (
                                            <th className="px-3 py-2 text-right">
                                                Fee
                                            </th>
                                        ) : null}
                                    </tr>
                                </thead>
                                <tbody>
                                    {assetWorkspace.documents.items.length ===
                                    0 ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-3 py-6 text-center text-muted-foreground"
                                            >
                                                No vehicle documents recorded
                                                yet.
                                            </td>
                                        </tr>
                                    ) : null}
                                    {assetWorkspace.documents.items.map((d) => (
                                        <tr
                                            key={d.id}
                                            className="border-t border-border/60"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {d.document_type_name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {d.document_number ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {d.expiry_date
                                                    ? formatDisplayDate(
                                                          d.expiry_date,
                                                      )
                                                    : 'No expiry'}
                                            </td>
                                            <td className="px-3 py-2">
                                                v{d.version}
                                            </td>
                                            <td className="px-3 py-2">
                                                <Badge variant="outline">
                                                    {d.status_label}
                                                </Badge>
                                            </td>
                                            {assetWorkspace.may_see_amounts ? (
                                                <td className="px-3 py-2 text-right">
                                                    {d.amount
                                                        ? formatAmount(d.amount)
                                                        : '—'}
                                                </td>
                                            ) : null}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </FbDetailCard>
                ) : null}

                {activeTab === 'tyres' && assetWorkspace ? (
                    <VehicleTyreLayoutPanel
                        vehicleId={vehicle.id}
                        vehicleRegistration={vehicle.registration_number}
                        currentOdometerKm={
                            assetWorkspace.overview.current_odometer_km
                        }
                        today={today}
                        canManage={assetWorkspace.tyres.can_manage}
                        maySeeAmounts={assetWorkspace.may_see_amounts}
                        slots={assetWorkspace.tyres.slots}
                        inStockOptions={assetWorkspace.tyres.in_stock_options}
                        stores={assetWorkspace.tyres.stores}
                        catalogues={assetWorkspace.tyres.catalogues}
                        routes={assetWorkspace.tyres.routes}
                    />
                ) : null}

                {activeTab === 'batteries' &&
                assetWorkspace?.batteries?.enabled ? (
                    <VehicleBatteryPanel
                        vehicleId={vehicle.id}
                        vehicleRegistration={vehicle.registration_number}
                        currentOdometerKm={
                            assetWorkspace.overview.current_odometer_km
                        }
                        today={today}
                        canManage={assetWorkspace.batteries.can_manage}
                        slotCount={assetWorkspace.batteries.slot_count}
                        slots={assetWorkspace.batteries.slots}
                        inStockOptions={
                            assetWorkspace.batteries.in_stock_options
                        }
                        stores={assetWorkspace.batteries.stores}
                        catalogues={assetWorkspace.batteries.catalogues}
                        routes={assetWorkspace.batteries.routes}
                    />
                ) : null}

                {activeTab === 'maintenance' &&
                assetWorkspace?.maintenance?.enabled ? (
                    <div className="space-y-4">
                        <FbCompactTable
                            title={`Service Schedules — ${vehicle.registration_number}`}
                            count={assetWorkspace.maintenance.schedules.length}
                            headers={[
                                'Schedule',
                                'Basis',
                                'Due Date',
                                'Due Odometer',
                                'Status',
                            ]}
                            empty="No active service schedules configured."
                        >
                            {assetWorkspace.maintenance.schedules.map((s) => (
                                <tr
                                    key={s.id}
                                    className="border-t border-slate-100"
                                >
                                    <td className="px-3 py-2 font-medium">
                                        {s.schedule_title}
                                    </td>
                                    <td className="px-3 py-2 uppercase">
                                        {s.schedule_basis.replace('_', ' ')}
                                    </td>
                                    <td className="px-3 py-2">
                                        {s.next_due_date
                                            ? formatDisplayDate(s.next_due_date)
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {s.next_due_odometer_km
                                            ? `${s.next_due_odometer_km} km`
                                            : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <Badge variant="outline">
                                            {s.status_label}
                                        </Badge>
                                    </td>
                                </tr>
                            ))}
                        </FbCompactTable>

                        <FbDetailCard
                            title={`Maintenance History — ${vehicle.registration_number}`}
                            actions={
                                assetWorkspace.maintenance.manage_url ? (
                                    <Button asChild size="sm" variant="primary">
                                        <Link
                                            href={
                                                assetWorkspace.maintenance
                                                    .manage_url
                                            }
                                        >
                                            Record / Manage Maintenance
                                        </Link>
                                    </Button>
                                ) : null
                            }
                        >
                            <div className="overflow-x-auto">
                                <table className="w-full border-collapse text-left text-xs">
                                    <thead className="bg-muted/40 text-muted-foreground uppercase">
                                        <tr>
                                            <th className="px-3 py-2">
                                                Record
                                            </th>
                                            <th className="px-3 py-2">Date</th>
                                            <th className="px-3 py-2">
                                                Odometer
                                            </th>
                                            <th className="px-3 py-2">Work</th>
                                            <th className="px-3 py-2">
                                                Status
                                            </th>
                                            {assetWorkspace.may_see_amounts ? (
                                                <th className="px-3 py-2 text-right">
                                                    Cost
                                                </th>
                                            ) : null}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {assetWorkspace.maintenance.records
                                            .length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={6}
                                                    className="px-3 py-6 text-center text-muted-foreground"
                                                >
                                                    No maintenance records yet.
                                                </td>
                                            </tr>
                                        ) : null}
                                        {assetWorkspace.maintenance.records.map(
                                            (r) => (
                                                <tr
                                                    key={r.id}
                                                    className="border-t border-border/60"
                                                >
                                                    <td className="px-3 py-2 font-semibold">
                                                        {r.record_number}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {formatDisplayDate(
                                                            r.date,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.odometer_km} km
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.work_description}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <Badge variant="outline">
                                                            {r.status_label}
                                                        </Badge>
                                                    </td>
                                                    {assetWorkspace.may_see_amounts ? (
                                                        <td className="px-3 py-2 text-right font-semibold">
                                                            {r.total_cost
                                                                ? formatAmount(
                                                                      r.total_cost,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                    ) : null}
                                                </tr>
                                            ),
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </FbDetailCard>
                    </div>
                ) : null}

                {activeTab === 'timeline' && assetWorkspace ? (
                    <FbCompactTable
                        title={`Chronological Asset History — ${vehicle.registration_number}`}
                        count={assetWorkspace.timeline.length}
                        headers={
                            assetWorkspace.may_see_amounts
                                ? [
                                      'Date',
                                      'Category',
                                      'Event',
                                      'Details',
                                      'Odometer',
                                      'Amount',
                                  ]
                                : [
                                      'Date',
                                      'Category',
                                      'Event',
                                      'Details',
                                      'Odometer',
                                  ]
                        }
                        empty="No asset lifecycle activity recorded yet."
                    >
                        {assetWorkspace.timeline.map((row) => (
                            <tr
                                key={row.id}
                                className="border-t border-slate-100"
                            >
                                <td className="px-3 py-2 whitespace-nowrap">
                                    {row.event_date
                                        ? formatDisplayDate(row.event_date)
                                        : '—'}
                                </td>
                                <td className="px-3 py-2">
                                    <Badge variant="outline">
                                        {row.category}
                                    </Badge>
                                </td>
                                <td className="px-3 py-2 font-medium">
                                    {row.title}
                                </td>
                                <td className="px-3 py-2 text-muted-foreground">
                                    {row.description}
                                </td>
                                <td className="px-3 py-2">
                                    {row.odometer_km
                                        ? `${row.odometer_km} km`
                                        : '—'}
                                </td>
                                {assetWorkspace.may_see_amounts ? (
                                    <td className="px-3 py-2">
                                        {row.amount
                                            ? formatAmount(row.amount)
                                            : '—'}
                                    </td>
                                ) : null}
                            </tr>
                        ))}
                    </FbCompactTable>
                ) : null}
            </FbDetailPage>

            {documentDrawer ? (
                <DocumentDrawer
                    open={docsOpen}
                    onOpenChange={setDocsOpen}
                    {...documentDrawer}
                />
            ) : null}

            {/* Update Odometer Modal */}
            <Dialog open={odoOpen} onOpenChange={setOdoOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            Update Vehicle Odometer —{' '}
                            {vehicle.registration_number}
                        </DialogTitle>
                        <DialogDescription>
                            Routine updates enforce forward progression. Select
                            meter correction only for an authorized speedometer
                            replacement or audited adjustment.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitOdometer} className="space-y-3">
                        <div className="space-y-1">
                            <Label>New Odometer Reading (km) *</Label>
                            <NumericInput
                                decimals={1}
                                min={0}
                                value={odoForm.data.odometer_km}
                                onChange={(value) =>
                                    odoForm.setData('odometer_km', value)
                                }
                                required
                            />
                            <InputError message={odoForm.errors.odometer_km} />
                        </div>
                        <div className="flex items-center gap-2">
                            <input
                                id="odo-correction"
                                type="checkbox"
                                checked={odoForm.data.is_meter_correction}
                                onChange={(e) =>
                                    odoForm.setData(
                                        'is_meter_correction',
                                        e.target.checked,
                                    )
                                }
                            />
                            <Label htmlFor="odo-correction" className="text-xs">
                                Audited Odometer Correction / Meter Replacement
                            </Label>
                        </div>
                        <div className="space-y-1">
                            <Label>
                                Remark{' '}
                                {odoForm.data.is_meter_correction ? '*' : ''}
                            </Label>
                            <Input
                                value={odoForm.data.remark}
                                onChange={(e) =>
                                    odoForm.setData('remark', e.target.value)
                                }
                                required={odoForm.data.is_meter_correction}
                                placeholder="Reason for reading or meter replacement..."
                            />
                            <InputError message={odoForm.errors.remark} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setOdoOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={odoForm.processing}
                            >
                                Save Reading
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {driverManagement?.can_manage ? (
                <>
                    <VehicleDriverAssignmentModal
                        open={assignModalOpen}
                        onOpenChange={setAssignModalOpen}
                        fixedVehicle={{
                            id: vehicle.id,
                            registration_number: vehicle.registration_number,
                            current_driver_name:
                                driverManagement.active_assignment
                                    ?.driver_name ??
                                vehicle.primary_driver_name,
                        }}
                        driverOptions={driverManagement.driver_options}
                        partiesOptionsUrl={links.partiesOptionsUrl ?? undefined}
                        partiesStoreUrl={links.partiesStoreUrl ?? undefined}
                        canCreateParty={driverManagement.can_create_party}
                        defaultDate={today}
                        mode={
                            driverManagement.active_assignment
                                ? 'change'
                                : 'assign'
                        }
                    />
                    {driverManagement.active_assignment &&
                    links.driverRemove ? (
                        <VehicleDriverRemoveModal
                            open={removeModalOpen}
                            onOpenChange={setRemoveModalOpen}
                            removeUrl={links.driverRemove}
                            registrationNumber={vehicle.registration_number}
                            driverName={
                                driverManagement.active_assignment
                                    .driver_name ??
                                vehicle.primary_driver_name ??
                                'Primary Driver'
                            }
                            defaultDate={today}
                        />
                    ) : null}
                </>
            ) : null}
        </>
    );
}
