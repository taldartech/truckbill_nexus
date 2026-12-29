import { Head, Link, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import {
    ArrowLeft,
    ArrowRightLeft,
    FileText,
    FolderOpen,
    Pencil,
    Printer,
    Receipt,
    Trash2,
    Truck,
    Wallet,
} from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import { AuditHistoryAction } from '@/components/audit-history-action';
import {
    ArchivedRecordBanner,
    type ArchivedRecordInfo,
} from '@/components/archived-record-banner';
import {
    FbCompactTable,
    FbDetailCard,
    FbDetailLayout,
    FbDetailPage,
    FbLrFinancialSummary,
    FbInfoGrid,
    FbInfoItem,
} from '@/components/fb-detail';
import {
    DocumentDrawer,
    DocumentSectionList,
    type DocumentDrawerProps,
} from '@/components/masters/document-drawer';
import {
    BiltyRemovalDialog,
    BiltyStatusChangeDialog,
    type BiltyActionSubject,
} from '@/components/lorry-receipts/bilty-action-dialogs';
import {
    formatAmount,
    formatKgAsMt,
    formatQuantity,
} from '@/lib/display-format';
import { formatDisplayDate } from '@/lib/dates';
import { workflowContextLabel } from '@/lib/workflow-context-label';
import { Button } from '@/components/ui/button';

type LorryReceipt = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow_context: string;
    trip_id?: string | null;
    trip_sequence_no?: number | null;
    trip_pickup_code?: string | null;
    trip_drop_code?: string | null;
    status: string;
    status_label?: string | null;
    from_text: string | null;
    to_text: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    billing_customer_name?: string | null;
    billing_customer_gstin?: string | null;
    vehicle_registration?: string | null;
    driver_name?: string | null;
    intended_payee_type?: string | null;
    intended_payee_party_name?: string | null;
    goods_value: string | null;
    gst_payable_by?: {
        applicable: boolean;
        display: string;
    } | null;
    external_gr_number?: string | null;
    client_invoice_number?: string | null;
    client_reference_number?: string | null;
    lc_number?: string | null;
    lc_date?: string | null;
    seal_number?: string | null;
    reference_by?: string | null;
    reference_by_party_name?: string | null;
    freight_total: string;
    additional_charges_total: string;
    cancellation_remark: string | null;
    delivered_at?: string | null;
    cancelled_at?: string | null;
    goods: Array<{
        id: string;
        goods_type_name?: string | null;
        goods_description: string | null;
        goods_label?: string | null;
        hsn_code?: string | null;
        package_count: string | null;
        actual_weight: string | null;
        charged_weight: string | null;
        freight_rate_type: string;
        freight_rate: string;
        freight_amount: string;
        goods_value: string | null;
    }>;
    eway_bills: Array<{
        id: string;
        ewb_number: string;
        ewb_date: string | null;
        valid_until: string | null;
    }>;
    additional_charges: Array<{
        id: string;
        description: string;
        amount: string;
    }>;
};

type PrimaryOperation = {
    label: string;
    url: string;
    kind: string;
    expenses_url?: string;
    change_status_url?: string;
    next_status?: string | null;
    default_starting_odometer?: string | null;
    starting_odometer?: string | null;
    start_at?: string | null;
    departure_at?: string | null;
    expected_end_at?: string | null;
    expected_distance?: string | null;
    has_pod?: boolean;
    pod_count?: number;
    invoice_create_url?: string | null;
    invoice_show_url?: string | null;
    invoice_number?: string | null;
};

type Props = {
    is_archived?: boolean;
    archived_info?: ArchivedRecordInfo | null;
    lorryReceipt: LorryReceipt;
    permissions: {
        can_edit: boolean;
        can_cancel: boolean;
        can_delete: boolean;
        can_view_freight?: boolean;
    };
    primaryOperation?: PrimaryOperation | null;
    linkedTrip?: {
        id: string;
        status: string;
        trip_type?: string;
        driver_party_id?: string | null;
        driver_name?: string | null;
        is_substitute_driver?: boolean;
        start_at?: string | null;
        departure_at?: string | null;
        actual_arrival_at?: string | null;
        expected_end_at?: string | null;
        timing_performance?: string | null;
        starting_odometer?: string | null;
        planned_starting_odometer?: string | null;
        ending_odometer?: string | null;
        trip_distance?: string | null;
        expected_distance?: string | null;
        planned_diesel_liters?: string | null;
        diesel_rate_per_liter?: string | null;
        diesel_budget?: string | null;
        planned_mileage_km_per_liter?: string | null;
        planned_driver_advance?: string | null;
        planning_notes?: string | null;
        route_legs?: Array<{
            id: string;
            sequence_no: number;
            from_station_name: string | null;
            to_station_name: string | null;
            consignor_name: string | null;
            consignee_name: string | null;
            lorry_receipt_id: string | null;
            lr_number: string | null;
            billing_customer_name: string | null;
            is_return_leg: boolean;
            is_empty_leg: boolean;
            goods_type_name: string | null;
            goods_description: string | null;
            actual_weight: string | null;
            charged_weight: string | null;
            freight_amount: string | null;
            distance_km: string | null;
        }>;
        sibling_bilties?: Array<{
            id: string;
            lr_number: string;
            lr_date: string | null;
            status: string;
            status_label: string;
            trip_sequence_no: number | null;
            trip_pickup_code: string | null;
            trip_drop_code: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            consignor_name: string | null;
            consignee_name: string | null;
            billing_customer_name: string | null;
            actual_weight: string;
            charged_weight: string;
            freight_total: string | null;
            show_url: string;
            print_url: string;
        }>;
        show_url: string;
        expenses_url?: string;
        multi_point_url?: string;
    } | null;
    linkedLorryHire?: {
        id: string;
        hire_number: string;
        transporter_name?: string | null;
        freight_total?: string | null;
        status?: string | null;
        show_url?: string | null;
        edit_url?: string | null;
    } | null;
    urls: {
        index: string;
        edit: string;
        cancel: string;
        destroy: string;
        print: string;
        documents?: string;
        audit_history?: string | null;
    };
    documentDrawer?: Omit<DocumentDrawerProps, 'open' | 'onOpenChange'> | null;
    communication?: DocumentCommunicationSummary | null;
};

function parseAmount(value: string | null | undefined): number | null {
    if (value == null || value === '' || value === '—') {
        return null;
    }

    const normalized = String(value).replace(/[₹,\s]/g, '');
    const parsed = Number(normalized);

    return Number.isFinite(parsed) ? parsed : null;
}

function formatTotal(freight: string, additional: string): string {
    const freightAmount = parseAmount(freight);
    const additionalAmount = parseAmount(additional);

    if (freightAmount === null && additionalAmount === null) {
        return '—';
    }

    return formatAmount((freightAmount ?? 0) + (additionalAmount ?? 0));
}

export default function LorryReceiptShow({
    is_archived = false,
    archived_info = null,
    lorryReceipt,
    permissions,
    primaryOperation = null,
    linkedTrip = null,
    linkedLorryHire = null,
    urls,
    documentDrawer = null,
    communication = null,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;
    const [removalAction, setRemovalAction] = useState<
        'cancel' | 'delete' | null
    >(null);
    const [docsOpen, setDocsOpen] = useState(false);
    const [statusModalOpen, setStatusModalOpen] = useState(false);
    const isArchived = Boolean(is_archived);
    const isPending = lorryReceipt.status === 'pending';
    const canCancelBilty =
        permissions.can_cancel &&
        lorryReceipt.status !== 'cancelled' &&
        lorryReceipt.status !== 'delivered' &&
        lorryReceipt.status !== 'invoiced';
    const canDeleteBilty = permissions.can_delete && isPending;
    const mayViewFreight = permissions.can_view_freight !== false;

    const fromLabel =
        lorryReceipt.from_station_name || lorryReceipt.from_text || '—';
    const toLabel = lorryReceipt.to_station_name || lorryReceipt.to_text || '—';

    const freightGrandTotal = useMemo(
        () =>
            formatTotal(
                lorryReceipt.freight_total,
                lorryReceipt.additional_charges_total,
            ),
        [lorryReceipt.freight_total, lorryReceipt.additional_charges_total],
    );

    const actionSubject: BiltyActionSubject = {
        lrNumber: lorryReceipt.lr_number,
        lrDate: lorryReceipt.lr_date,
        workflow: workflowContextLabel(lorryReceipt.workflow_context),
        isOwnFleet: lorryReceipt.workflow_context === 'own_fleet',
        customer: lorryReceipt.billing_customer_name ?? null,
        from: fromLabel,
        to: toLabel,
        vehicle: lorryReceipt.vehicle_registration ?? null,
        statusLabel: lorryReceipt.status_label ?? lorryReceipt.status,
        freightTotal: mayViewFreight ? lorryReceipt.freight_total : null,
        linkedGroupNumber: null,
    };

    const tripManageUrl = linkedTrip
        ? (linkedTrip.expenses_url ?? `${linkedTrip.show_url}#expenses`)
        : null;

    return (
        <>
            <Head title={`Bilty ${lorryReceipt.lr_number}`} />
            <FbDetailPage title={`Bilty ${lorryReceipt.lr_number}`}>
                {isArchived ? (
                    <ArchivedRecordBanner
                        info={archived_info}
                        backHref={urls.index}
                        backLabel="Back to Archived Bilties"
                        recordLabel="bilty"
                        className="mb-3"
                    />
                ) : null}

                {lorryReceipt.status === 'cancelled' ? (
                    <div
                        className="mb-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900"
                        role="alert"
                    >
                        <strong>Cancelled bilty</strong>
                        <div className="text-xs">
                            {lorryReceipt.cancellation_remark ??
                                'This consignment note cannot be modified.'}
                        </div>
                    </div>
                ) : null}

                {flash?.success ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                <FbDetailLayout
                    main={
                        <>
                            <FbDetailCard
                                title={`Bilty Information (${lorryReceipt.lr_number})`}
                                actions={
                                    <>
                                        <AppIconAction
                                            icon={ArrowLeft}
                                            label="Back to list"
                                            href={urls.index}
                                            variant="outline"
                                            size="sm"
                                        />
                                        {!isArchived && urls.print ? (
                                            <AppIconAction
                                                icon={Printer}
                                                label="Print bilty"
                                                href={urls.print}
                                                variant="secondary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {!isArchived && urls.audit_history ? (
                                            <AuditHistoryAction
                                                href={urls.audit_history}
                                            />
                                        ) : null}
                                        {!isArchived &&
                                        permissions.can_edit &&
                                        isPending ? (
                                            <AppIconAction
                                                icon={Pencil}
                                                label="Edit bilty"
                                                href={urls.edit}
                                                variant="warning"
                                                size="sm"
                                            />
                                        ) : null}
                                        {primaryOperation?.kind ===
                                            'manage_expenses' &&
                                        primaryOperation.change_status_url &&
                                        primaryOperation.next_status ? (
                                            <AppIconAction
                                                icon={ArrowRightLeft}
                                                label="Change Status"
                                                onClick={() =>
                                                    setStatusModalOpen(true)
                                                }
                                                variant="primary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {(primaryOperation?.expenses_url ||
                                            tripManageUrl) &&
                                        (primaryOperation?.kind ===
                                            'manage_expenses' ||
                                            linkedTrip) ? (
                                            <AppIconAction
                                                icon={Wallet}
                                                label="Manage Expenses"
                                                href={
                                                    primaryOperation?.expenses_url ??
                                                    tripManageUrl!
                                                }
                                                variant="default"
                                                size="sm"
                                            />
                                        ) : null}
                                        {primaryOperation?.invoice_create_url ? (
                                            <AppIconAction
                                                icon={Receipt}
                                                label="Create Invoice"
                                                href={
                                                    primaryOperation.invoice_create_url
                                                }
                                                variant="primary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {primaryOperation?.invoice_show_url ? (
                                            <AppIconAction
                                                icon={Receipt}
                                                label={
                                                    primaryOperation.invoice_number
                                                        ? `View Invoice ${primaryOperation.invoice_number}`
                                                        : 'View Invoice'
                                                }
                                                href={
                                                    primaryOperation.invoice_show_url
                                                }
                                                variant="primary"
                                                size="sm"
                                            />
                                        ) : null}
                                        {primaryOperation?.kind ===
                                            'create_lorry_hire' ||
                                        primaryOperation?.kind ===
                                            'view_lorry_hire' ? (
                                            <AppIconAction
                                                icon={Truck}
                                                label={primaryOperation.label}
                                                href={primaryOperation.url}
                                                variant={
                                                    primaryOperation.kind ===
                                                    'create_lorry_hire'
                                                        ? 'primary'
                                                        : 'default'
                                                }
                                                size="sm"
                                            />
                                        ) : null}
                                        {!isArchived &&
                                        linkedLorryHire?.show_url &&
                                        primaryOperation?.kind !==
                                            'view_lorry_hire' ? (
                                            <AppIconAction
                                                icon={Truck}
                                                label={`View Lorry Hire ${linkedLorryHire.hire_number}`}
                                                href={linkedLorryHire.show_url}
                                                variant="default"
                                                size="sm"
                                            />
                                        ) : null}
                                        {!isArchived &&
                                        linkedLorryHire?.edit_url ? (
                                            <AppIconAction
                                                icon={Pencil}
                                                label={`Edit Lorry Hire ${linkedLorryHire.hire_number}`}
                                                href={linkedLorryHire.edit_url}
                                                variant="outline"
                                                size="sm"
                                            />
                                        ) : null}
                                        {!isArchived &&
                                        permissions.can_delete &&
                                        isPending ? (
                                            <AppIconAction
                                                icon={Trash2}
                                                label="Delete pending bilty"
                                                onClick={() =>
                                                    setRemovalAction('delete')
                                                }
                                                variant="destructive"
                                                size="sm"
                                            />
                                        ) : null}
                                        {!isArchived && documentDrawer ? (
                                            <AppIconAction
                                                icon={FolderOpen}
                                                label="POD & supporting documents"
                                                onClick={() =>
                                                    setDocsOpen(true)
                                                }
                                                variant="info"
                                                size="sm"
                                            />
                                        ) : !isArchived && urls.documents ? (
                                            <AppIconAction
                                                icon={FolderOpen}
                                                label="Documents"
                                                href={urls.documents}
                                                variant="info"
                                                size="sm"
                                            />
                                        ) : null}
                                    </>
                                }
                            >
                                <FbInfoGrid>
                                    <FbInfoItem
                                        label="Bilty No."
                                        value={lorryReceipt.lr_number}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="GR Date"
                                        value={formatDisplayDate(
                                            lorryReceipt.lr_date,
                                        )}
                                    />
                                    <FbInfoItem
                                        label="Service"
                                        value={workflowContextLabel(
                                            lorryReceipt.workflow_context,
                                        )}
                                    />
                                    {lorryReceipt.vehicle_registration ? (
                                        <FbInfoItem
                                            label="Truck No."
                                            value={
                                                lorryReceipt.vehicle_registration
                                            }
                                        />
                                    ) : null}
                                    {lorryReceipt.driver_name ||
                                    linkedTrip?.driver_name ? (
                                        <FbInfoItem
                                            label="Driver"
                                            value={
                                                linkedTrip?.is_substitute_driver &&
                                                linkedTrip?.driver_name
                                                    ? `${linkedTrip.driver_name} (Substitute)`
                                                    : (lorryReceipt.driver_name ??
                                                      linkedTrip?.driver_name ??
                                                      '—')
                                            }
                                        />
                                    ) : null}
                                    {lorryReceipt.workflow_context ===
                                        'broker' &&
                                    lorryReceipt.intended_payee_type ? (
                                        <FbInfoItem
                                            label="Pay To"
                                            value={`${lorryReceipt.intended_payee_type === 'owner' ? 'Truck Owner' : 'Agency'}${lorryReceipt.intended_payee_party_name ? ` — ${lorryReceipt.intended_payee_party_name}` : ''}`}
                                        />
                                    ) : null}
                                    {isArchived && linkedLorryHire ? (
                                        <FbInfoItem
                                            label="Lorry Hire"
                                            value={`${linkedLorryHire.hire_number}${linkedLorryHire.transporter_name ? ` — ${linkedLorryHire.transporter_name}` : ''}`}
                                        />
                                    ) : null}
                                    <FbInfoItem
                                        label="Loading"
                                        value={fromLabel}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="Unloading"
                                        value={toLabel}
                                        accent
                                    />
                                    <FbInfoItem
                                        label="Consignor"
                                        value={lorryReceipt.consignor_name}
                                    />
                                    <FbInfoItem
                                        label="Consignee"
                                        value={lorryReceipt.consignee_name}
                                    />
                                    {lorryReceipt.gst_payable_by?.applicable ? (
                                        <FbInfoItem
                                            label="GST Payable By"
                                            value={
                                                lorryReceipt.gst_payable_by
                                                    .display
                                            }
                                        />
                                    ) : null}
                                    <FbInfoItem
                                        label="Goods value"
                                        value={formatAmount(
                                            lorryReceipt.goods_value,
                                        )}
                                    />
                                    <FbInfoItem
                                        label="GR Number"
                                        value={
                                            lorryReceipt.external_gr_number ??
                                            '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Invoice Number"
                                        value={
                                            lorryReceipt.client_invoice_number ??
                                            '—'
                                        }
                                    />
                                    {lorryReceipt.client_reference_number ? (
                                        <FbInfoItem
                                            label="Client Reference Number"
                                            value={
                                                lorryReceipt.client_reference_number
                                            }
                                        />
                                    ) : null}
                                    {lorryReceipt.lc_number ? (
                                        <FbInfoItem
                                            label="LC Number"
                                            value={lorryReceipt.lc_number}
                                        />
                                    ) : null}
                                    {lorryReceipt.lc_date ? (
                                        <FbInfoItem
                                            label="LC Date"
                                            value={formatDisplayDate(
                                                lorryReceipt.lc_date,
                                            )}
                                        />
                                    ) : null}
                                    {lorryReceipt.seal_number ? (
                                        <FbInfoItem
                                            label="Seal Number"
                                            value={lorryReceipt.seal_number}
                                        />
                                    ) : null}
                                    <FbInfoItem
                                        label="Reference By"
                                        value={
                                            lorryReceipt.reference_by_party_name ??
                                            lorryReceipt.reference_by ??
                                            '—'
                                        }
                                    />
                                    <FbInfoItem
                                        label="Freight total"
                                        value={formatAmount(
                                            lorryReceipt.freight_total,
                                        )}
                                    />
                                    <FbInfoItem
                                        label="Additional charges"
                                        value={formatAmount(
                                            lorryReceipt.additional_charges_total,
                                        )}
                                    />
                                </FbInfoGrid>
                            </FbDetailCard>

                            {linkedTrip ? (
                                <FbDetailCard
                                    title="OwnFleet Trip Planning & Operations"
                                    actions={
                                        <div className="flex flex-wrap gap-2">
                                            {primaryOperation?.kind ===
                                                'manage_expenses' &&
                                            primaryOperation.change_status_url &&
                                            primaryOperation.next_status ? (
                                                <Button
                                                    type="button"
                                                    variant="primary"
                                                    size="sm"
                                                    onClick={() =>
                                                        setStatusModalOpen(true)
                                                    }
                                                >
                                                    {primaryOperation.next_status ===
                                                    'in_progress'
                                                        ? 'Mark In Progress'
                                                        : 'Mark Delivered (POD)'}
                                                </Button>
                                            ) : null}
                                            {linkedTrip.multi_point_url ? (
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <Link
                                                        href={
                                                            linkedTrip.multi_point_url
                                                        }
                                                    >
                                                        Multi-Point
                                                    </Link>
                                                </Button>
                                            ) : null}
                                            {tripManageUrl ? (
                                                <Button asChild size="sm">
                                                    <Link href={tripManageUrl}>
                                                        Manage Expenses
                                                    </Link>
                                                </Button>
                                            ) : null}
                                        </div>
                                    }
                                >
                                    <FbInfoGrid>
                                        <FbInfoItem
                                            label="Trip Type"
                                            value={
                                                linkedTrip.trip_type ===
                                                'round_trip'
                                                    ? 'Round Trip'
                                                    : linkedTrip.trip_type ===
                                                        'multi_point'
                                                      ? 'Multi-Point'
                                                      : 'One Way'
                                            }
                                        />
                                        {lorryReceipt.trip_pickup_code &&
                                        lorryReceipt.trip_drop_code ? (
                                            <FbInfoItem
                                                label="Trip Allocation"
                                                value={`${lorryReceipt.trip_pickup_code} → ${lorryReceipt.trip_drop_code}`}
                                            />
                                        ) : null}
                                        <FbInfoItem
                                            label="Start Date"
                                            value={
                                                linkedTrip.start_at
                                                    ? linkedTrip.start_at.replace(
                                                          'T',
                                                          ' ',
                                                      )
                                                    : '—'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Expected End"
                                            value={
                                                linkedTrip.expected_end_at
                                                    ? linkedTrip.expected_end_at.replace(
                                                          'T',
                                                          ' ',
                                                      )
                                                    : '—'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Starting Odometer"
                                            value={
                                                linkedTrip.starting_odometer
                                                    ? `${linkedTrip.starting_odometer} KM`
                                                    : linkedTrip.planned_starting_odometer
                                                      ? `Planned ${linkedTrip.planned_starting_odometer} KM`
                                                      : '—'
                                            }
                                        />
                                        {linkedTrip.ending_odometer ? (
                                            <FbInfoItem
                                                label="Ending Odometer"
                                                value={`${linkedTrip.ending_odometer} KM`}
                                            />
                                        ) : null}
                                        {linkedTrip.actual_arrival_at ? (
                                            <FbInfoItem
                                                label="Actual Arrival"
                                                value={linkedTrip.actual_arrival_at.replace(
                                                    'T',
                                                    ' ',
                                                )}
                                            />
                                        ) : null}
                                        {linkedTrip.trip_distance ? (
                                            <FbInfoItem
                                                label="Trip Distance"
                                                value={`${linkedTrip.trip_distance} KM`}
                                            />
                                        ) : null}
                                        <FbInfoItem
                                            label="Expected Distance"
                                            value={
                                                linkedTrip.expected_distance
                                                    ? `${linkedTrip.expected_distance} KM`
                                                    : '—'
                                            }
                                        />
                                        <FbInfoItem
                                            label="POD Status"
                                            value={
                                                primaryOperation?.has_pod
                                                    ? `Attached (${primaryOperation.pod_count ?? 1})`
                                                    : 'Not uploaded'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Planned Fuel Qty"
                                            value={
                                                linkedTrip.planned_diesel_liters
                                                    ? `${formatQuantity(linkedTrip.planned_diesel_liters)} LTR`
                                                    : '—'
                                            }
                                        />
                                        <FbInfoItem
                                            label="Expected Efficiency"
                                            value={
                                                linkedTrip.planned_mileage_km_per_liter
                                                    ? `${linkedTrip.planned_mileage_km_per_liter} KM/LTR`
                                                    : '—'
                                            }
                                        />
                                        {mayViewFreight ? (
                                            <>
                                                <FbInfoItem
                                                    label="Diesel Budget"
                                                    value={formatAmount(
                                                        linkedTrip.diesel_budget,
                                                    )}
                                                />
                                                <FbInfoItem
                                                    label="Planned Driver Advance"
                                                    value={formatAmount(
                                                        linkedTrip.planned_driver_advance,
                                                    )}
                                                />
                                            </>
                                        ) : null}
                                        {linkedTrip.planning_notes ? (
                                            <FbInfoItem
                                                label="Planning Notes"
                                                value={
                                                    linkedTrip.planning_notes
                                                }
                                            />
                                        ) : null}
                                    </FbInfoGrid>
                                </FbDetailCard>
                            ) : null}

                            {linkedTrip?.route_legs &&
                            linkedTrip.route_legs.length > 0 ? (
                                <FbCompactTable
                                    title="Round Trip Route Legs"
                                    count={linkedTrip.route_legs.length}
                                    headers={[
                                        'Stop',
                                        'Route',
                                        'Billing Customer',
                                        'Cargo / Status',
                                        'Weight (act. / chg.)',
                                        ...(mayViewFreight ? ['Freight'] : []),
                                    ]}
                                    empty="No route legs recorded."
                                >
                                    {linkedTrip.route_legs.map((leg) => (
                                        <tr
                                            key={leg.id}
                                            className="border-t border-slate-100"
                                        >
                                            <td className="px-2.5 py-2 font-medium whitespace-nowrap">
                                                #{leg.sequence_no}{' '}
                                                {leg.is_empty_leg
                                                    ? 'Empty'
                                                    : leg.is_return_leg
                                                      ? 'Return'
                                                      : 'Outward'}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {leg.from_station_name ?? '—'} →{' '}
                                                {leg.to_station_name ?? '—'}
                                            </td>
                                            <td
                                                className="px-2.5 py-2"
                                                data-testid={`route-leg-${leg.sequence_no}-customer`}
                                            >
                                                {leg.billing_customer_name ??
                                                    '—'}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {leg.is_empty_leg
                                                    ? 'Empty deadhead'
                                                    : leg.goods_description ||
                                                      leg.goods_type_name ||
                                                      'Loaded'}
                                            </td>
                                            <td className="px-2.5 py-2 whitespace-nowrap">
                                                {leg.is_empty_leg
                                                    ? '0.000 MT'
                                                    : `${formatKgAsMt(leg.actual_weight)} / ${formatKgAsMt(leg.charged_weight)}`}
                                            </td>
                                            {mayViewFreight ? (
                                                <td className="px-2.5 py-2 text-right font-medium whitespace-nowrap tabular-nums">
                                                    {formatAmount(
                                                        leg.freight_amount,
                                                    )}
                                                </td>
                                            ) : null}
                                        </tr>
                                    ))}
                                </FbCompactTable>
                            ) : null}

                            {linkedTrip?.sibling_bilties &&
                            linkedTrip.sibling_bilties.length > 1 ? (
                                <FbCompactTable
                                    title="Connected Trip Bilties"
                                    count={linkedTrip.sibling_bilties.length}
                                    headers={[
                                        'Bilty No.',
                                        'Allocation',
                                        'Route',
                                        'Billing Customer',
                                        'Weight (chg.)',
                                        ...(mayViewFreight ? ['Freight'] : []),
                                    ]}
                                    empty="No sibling bilties."
                                >
                                    {linkedTrip.sibling_bilties.map((sib) => (
                                        <tr
                                            key={sib.id}
                                            className="border-t border-slate-100"
                                        >
                                            <td className="px-2.5 py-2 font-medium whitespace-nowrap">
                                                <Link
                                                    href={sib.show_url}
                                                    className="text-[#2D8CFF] hover:underline"
                                                >
                                                    {sib.lr_number}
                                                </Link>
                                                {sib.id === lorryReceipt.id ? (
                                                    <span className="ml-1.5 text-xs text-slate-500">
                                                        (current)
                                                    </span>
                                                ) : null}
                                            </td>
                                            <td className="px-2.5 py-2 whitespace-nowrap">
                                                {sib.trip_pickup_code &&
                                                sib.trip_drop_code
                                                    ? `${sib.trip_pickup_code} → ${sib.trip_drop_code}`
                                                    : linkedTrip.trip_type ===
                                                        'round_trip'
                                                      ? (() => {
                                                            const leg =
                                                                linkedTrip.route_legs?.find(
                                                                    (
                                                                        routeLeg,
                                                                    ) =>
                                                                        routeLeg.lorry_receipt_id ===
                                                                        sib.id,
                                                                );
                                                            if (
                                                                leg?.is_empty_leg
                                                            ) {
                                                                return 'Empty return';
                                                            }
                                                            if (
                                                                leg?.is_return_leg
                                                            ) {
                                                                return 'Return leg';
                                                            }

                                                            return (sib.trip_sequence_no ??
                                                                1) > 1
                                                                ? 'Intermediate'
                                                                : 'Outward';
                                                        })()
                                                      : '—'}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {sib.from_station_name ?? '—'} →{' '}
                                                {sib.to_station_name ?? '—'}
                                            </td>
                                            <td className="px-2.5 py-2">
                                                {sib.billing_customer_name ??
                                                    '—'}
                                            </td>
                                            <td className="px-2.5 py-2 whitespace-nowrap tabular-nums">
                                                {formatKgAsMt(
                                                    sib.charged_weight,
                                                )}
                                            </td>
                                            {mayViewFreight ? (
                                                <td className="px-2.5 py-2 text-right font-medium whitespace-nowrap tabular-nums">
                                                    {formatAmount(
                                                        sib.freight_total,
                                                    )}
                                                </td>
                                            ) : null}
                                        </tr>
                                    ))}
                                </FbCompactTable>
                            ) : null}

                            <FbCompactTable
                                title="Goods"
                                count={lorryReceipt.goods.length}
                                headers={[
                                    'Description',
                                    'Pkgs',
                                    'Weight (act. / chg.)',
                                    'Rate',
                                    'Freight',
                                ]}
                                empty="No goods lines on this bilty."
                            >
                                {lorryReceipt.goods.map((row, index) => (
                                    <tr
                                        key={row.id}
                                        className="border-t border-slate-100"
                                    >
                                        <td className="px-2.5 py-2 break-words">
                                            {[
                                                lorryReceipt.workflow_context ===
                                                'own_fleet'
                                                    ? `Stop ${index + 1}`
                                                    : `#${index + 1}`,
                                                row.goods_type_name,
                                                lorryReceipt.workflow_context ===
                                                    'own_fleet' &&
                                                row.goods_description &&
                                                /^Leg \d+:/.test(
                                                    row.goods_description,
                                                )
                                                    ? null
                                                    : row.goods_description,
                                                row.hsn_code
                                                    ? `HSN ${row.hsn_code}`
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </td>
                                        <td className="px-2.5 py-2 whitespace-nowrap">
                                            {row.package_count ?? '—'}
                                        </td>
                                        <td className="px-2.5 py-2 whitespace-nowrap">
                                            {formatKgAsMt(row.actual_weight)} /{' '}
                                            {formatKgAsMt(row.charged_weight)}
                                        </td>
                                        <td className="px-2.5 py-2">
                                            {row.freight_rate_type.replaceAll(
                                                '_',
                                                ' ',
                                            )}{' '}
                                            @ {formatAmount(row.freight_rate)}
                                        </td>
                                        <td className="px-2.5 py-2 text-right font-medium whitespace-nowrap tabular-nums">
                                            {formatAmount(row.freight_amount)}
                                        </td>
                                    </tr>
                                ))}
                            </FbCompactTable>

                            <div className="grid gap-3 md:grid-cols-2">
                                <FbDetailCard title="E-way bills">
                                    {lorryReceipt.eway_bills.length === 0 ? (
                                        <p className="px-4 py-3 text-sm text-slate-500">
                                            None recorded.
                                        </p>
                                    ) : (
                                        <ul className="divide-y divide-slate-100 text-sm">
                                            {lorryReceipt.eway_bills.map(
                                                (bill) => (
                                                    <li
                                                        key={bill.id}
                                                        className="flex flex-col gap-0.5 px-4 py-2.5"
                                                    >
                                                        <span className="font-medium text-slate-800">
                                                            {bill.ewb_number}
                                                        </span>
                                                        <span className="text-xs text-slate-500">
                                                            Issued{' '}
                                                            {formatDisplayDate(
                                                                bill.ewb_date,
                                                            )}{' '}
                                                            · Valid until{' '}
                                                            {formatDisplayDate(
                                                                bill.valid_until,
                                                            )}
                                                        </span>
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </FbDetailCard>

                                <FbDetailCard title="Additional charges">
                                    {lorryReceipt.additional_charges.length ===
                                    0 ? (
                                        <p className="px-4 py-3 text-sm text-slate-500">
                                            None recorded.
                                        </p>
                                    ) : (
                                        <ul className="divide-y divide-slate-100 text-sm">
                                            {lorryReceipt.additional_charges.map(
                                                (charge) => (
                                                    <li
                                                        key={charge.id}
                                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5"
                                                    >
                                                        <span>
                                                            {charge.description}
                                                        </span>
                                                        <span className="font-medium tabular-nums">
                                                            {formatAmount(
                                                                charge.amount,
                                                            )}
                                                        </span>
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </FbDetailCard>
                            </div>

                            {documentDrawer ? (
                                <FbDetailCard
                                    title={documentDrawer.title}
                                    actions={
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => setDocsOpen(true)}
                                        >
                                            <FileText
                                                className="mr-2 size-4"
                                                aria-hidden
                                            />
                                            Upload POD / documents
                                        </Button>
                                    }
                                >
                                    <div className="space-y-3 px-4 py-3">
                                        <p className="text-sm text-slate-600">
                                            Upload the POD separately from
                                            supporting documents. Supporting
                                            files never count as POD.
                                        </p>
                                        <DocumentSectionList
                                            sections={documentDrawer.sections}
                                            attachments={
                                                documentDrawer.attachments
                                            }
                                            layout="columns"
                                        />
                                    </div>
                                </FbDetailCard>
                            ) : null}

                            {canCancelBilty || canDeleteBilty ? (
                                <div
                                    className={
                                        canCancelBilty && canDeleteBilty
                                            ? 'grid gap-3 md:grid-cols-2'
                                            : undefined
                                    }
                                >
                                    {canCancelBilty ? (
                                        <FbDetailCard title="Cancel bilty">
                                            <div className="space-y-3 px-4 py-3">
                                                <p className="text-sm text-muted-foreground">
                                                    Cancellation requires a
                                                    remark and cannot be undone.
                                                </p>
                                                <Button
                                                    type="button"
                                                    variant="destructive"
                                                    size="sm"
                                                    onClick={() =>
                                                        setRemovalAction(
                                                            'cancel',
                                                        )
                                                    }
                                                >
                                                    Cancel Bilty
                                                </Button>
                                            </div>
                                        </FbDetailCard>
                                    ) : null}
                                    {canDeleteBilty ? (
                                        <FbDetailCard title="Delete bilty">
                                            <div className="space-y-3 px-4 py-3">
                                                <p className="text-sm text-muted-foreground">
                                                    Pending Bilties can be
                                                    deleted with a remark. This
                                                    cannot be undone.
                                                </p>
                                                <Button
                                                    type="button"
                                                    variant="destructive"
                                                    size="sm"
                                                    onClick={() =>
                                                        setRemovalAction(
                                                            'delete',
                                                        )
                                                    }
                                                >
                                                    Delete Pending Bilty
                                                </Button>
                                            </div>
                                        </FbDetailCard>
                                    ) : null}
                                </div>
                            ) : null}
                        </>
                    }
                    side={
                        <>
                            <FbLrFinancialSummary
                                billingCustomerName={
                                    lorryReceipt.billing_customer_name
                                }
                                customerFreight={formatAmount(
                                    lorryReceipt.freight_total,
                                )}
                                additionalCharges={formatAmount(
                                    lorryReceipt.additional_charges_total,
                                )}
                                totalBillable={freightGrandTotal}
                                goodsValue={formatAmount(
                                    lorryReceipt.goods_value,
                                )}
                                hirePending={
                                    lorryReceipt.workflow_context ===
                                        'broker' && linkedLorryHire === null
                                }
                                showTransporterSection={
                                    lorryReceipt.workflow_context === 'broker'
                                }
                                transporterSummary={
                                    linkedLorryHire ? (
                                        linkedLorryHire.show_url ? (
                                            <Link
                                                href={linkedLorryHire.show_url}
                                                className="font-medium text-[#2A6FDB] underline"
                                            >
                                                Lorry Hire{' '}
                                                {linkedLorryHire.hire_number}
                                            </Link>
                                        ) : (
                                            <span className="font-medium text-slate-900">
                                                Lorry Hire{' '}
                                                {linkedLorryHire.hire_number}
                                            </span>
                                        )
                                    ) : undefined
                                }
                            />
                            {linkedTrip ||
                            lorryReceipt.delivered_at ||
                            lorryReceipt.cancelled_at ? (
                                <FbDetailCard title="Operational linkage">
                                    <FbInfoGrid>
                                        {linkedTrip ? (
                                            <>
                                                <FbInfoItem
                                                    label="Linked trip"
                                                    value={
                                                        <Link
                                                            href={
                                                                tripManageUrl!
                                                            }
                                                            className="text-[#2A6FDB] capitalize underline"
                                                        >
                                                            {linkedTrip.status.replaceAll(
                                                                '_',
                                                                ' ',
                                                            )}
                                                        </Link>
                                                    }
                                                />
                                                {linkedTrip.driver_name ? (
                                                    <FbInfoItem
                                                        label="Trip driver"
                                                        value={
                                                            linkedTrip.is_substitute_driver
                                                                ? `${linkedTrip.driver_name} (Substitute)`
                                                                : linkedTrip.driver_name
                                                        }
                                                    />
                                                ) : null}
                                            </>
                                        ) : null}
                                        {lorryReceipt.delivered_at ? (
                                            <FbInfoItem
                                                label="Delivered"
                                                value={formatDisplayDate(
                                                    lorryReceipt.delivered_at,
                                                )}
                                            />
                                        ) : null}
                                        {lorryReceipt.cancelled_at ? (
                                            <FbInfoItem
                                                label="Cancelled"
                                                value={formatDisplayDate(
                                                    lorryReceipt.cancelled_at,
                                                )}
                                            />
                                        ) : null}
                                    </FbInfoGrid>
                                </FbDetailCard>
                            ) : null}
                        </>
                    }
                />
                {!isArchived && communication ? (
                    <div className="mt-4">
                        <DocumentCommunicationPanel
                            communication={communication}
                        />
                    </div>
                ) : null}
            </FbDetailPage>
            {documentDrawer ? (
                <DocumentDrawer
                    open={docsOpen}
                    onOpenChange={setDocsOpen}
                    {...documentDrawer}
                />
            ) : null}

            {removalAction ? (
                <BiltyRemovalDialog
                    action={removalAction}
                    subject={actionSubject}
                    url={
                        removalAction === 'cancel' ? urls.cancel : urls.destroy
                    }
                    onClose={() => setRemovalAction(null)}
                />
            ) : null}
            {statusModalOpen &&
            primaryOperation?.change_status_url &&
            primaryOperation.next_status ? (
                <BiltyStatusChangeDialog
                    subject={actionSubject}
                    nextStatus={primaryOperation.next_status}
                    url={primaryOperation.change_status_url}
                    defaultStartingOdometer={
                        primaryOperation.default_starting_odometer ??
                        linkedTrip?.planned_starting_odometer
                    }
                    tripTypeLabel={
                        linkedTrip?.trip_type === 'round_trip'
                            ? 'Round Trip'
                            : linkedTrip?.trip_type === 'multi_point'
                              ? 'Multi-Point'
                              : 'One Way'
                    }
                    driverName={
                        lorryReceipt.driver_name ??
                        linkedTrip?.driver_name ??
                        null
                    }
                    startingOdometer={
                        primaryOperation.starting_odometer ??
                        linkedTrip?.starting_odometer ??
                        null
                    }
                    returnTo="show"
                    plan={{
                        plannedStartingOdometer:
                            primaryOperation.default_starting_odometer ??
                            linkedTrip?.planned_starting_odometer,
                        expectedDistance:
                            primaryOperation.expected_distance ??
                            linkedTrip?.expected_distance,
                        startAt: lorryReceipt.lr_date
                            ? formatDisplayDate(lorryReceipt.lr_date)
                            : null,
                        startAtInput:
                            primaryOperation.start_at ?? linkedTrip?.start_at,
                        expectedEndAt:
                            linkedTrip?.expected_end_at?.replace('T', ' ') ??
                            primaryOperation.expected_end_at?.replace(
                                'T',
                                ' ',
                            ) ??
                            null,
                        expectedEndAtInput:
                            primaryOperation.expected_end_at ??
                            linkedTrip?.expected_end_at,
                        hasPod: primaryOperation.has_pod,
                        podCount: primaryOperation.pod_count,
                    }}
                    onClose={() => setStatusModalOpen(false)}
                />
            ) : null}
        </>
    );
}
