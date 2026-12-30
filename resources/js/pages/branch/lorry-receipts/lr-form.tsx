import { Form, Head, Link } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { GoodsHsnField } from '@/components/bilty/goods-hsn-field';
import {
    GstPayableByFields,
    gstPayableByLabel,
} from '@/components/bilty/gst-payable-by-fields';
import {
    BiltyConfirmationDialog,
    type BiltyConfirmationReview,
    type BiltyGoodsReview,
} from '@/components/lorry-receipts/bilty-confirmation-dialog';
import {
    BiltySwitchTripTypeDialog,
    BiltySwitchTruckDialog,
} from '@/components/lorry-receipts/bilty-switch-dialogs';
import { PayeeConfirmationDialog } from '@/components/lorry-receipts/payee-confirmation-dialog';
import { usePayeeTdsPreview } from '@/components/lorry-receipts/use-payee-tds-preview';
import { normalizeComparable } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { EwaybillLookup } from '@/components/ewaybill/ewaybill-lookup';
import InputError from '@/components/input-error';
import {
    FREIGHT_RATE_TYPE_OPTIONS,
    freightRateTypeLabel,
} from '@/lib/freight-rate-type-options';
import {
    computeFreightPreview,
    emptyBiltyGoods,
    isUnitsRequired,
    mapGoodsFromReceipt,
    masterHsnCode,
    partyLocationText,
    syncGoodsRow,
    type BiltyGoodsFieldSource,
    type BiltyGoodsRow,
} from '@/lib/bilty-goods';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import {
    fetchSelectedPartyOption,
    fetchSelectedVehicleOption,
    findOptionById,
} from '@/lib/create-form-draft-options';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import {
    QuickCreateCatalogueSheet,
    type QuickCreatedCatalogueItem,
} from '@/components/masters/quick-create-catalogue-sheet';
import {
    QuickCreatePartySheet,
    type QuickCreatePartyRole,
} from '@/components/masters/quick-create-party-sheet';
import {
    QuickCreateStationSheet,
    type QuickCreatedStation,
} from '@/components/masters/quick-create-station-sheet';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    formatFixed,
    formatPackageCount,
    kgToMt,
    mtToKg,
    normalizeEditableDecimal,
    parseNumeric,
} from '@/lib/operational-weight';
import { cn } from '@/lib/utils';
import {
    LrfActions,
    LrfOwnerDeclarationWarning,
    isOwnerDeclarationNotSubmitted,
    LrfInnerPanel,
    LrfPage,
    LrfPartyCard,
    LrfPartyMetaGrid,
    LrfPayPills,
    LrfReceiptCard,
    LrfRouteConnector,
    LrfSection,
    LrfTdsBadge,
    LrfSummaryMetrics,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import {
    OwnFleetConfirmationDialog,
    type OwnFleetConfirmationReview,
    type OwnFleetRoundTripLegReview,
} from '@/components/ownfleet/ownfleet-confirmation-dialog';
import { OwnFleetAdvancedSection } from '@/components/ownfleet/ownfleet-advanced-section';
import {
    OwnFleetDriverField,
    OwnFleetTripTypeBar,
} from '@/components/ownfleet/ownfleet-driver-trip-type-panel';
import { OwnFleetMultiPointSection } from '@/components/ownfleet/ownfleet-multi-point-section';
import { OwnFleetRouteStopsSection } from '@/components/ownfleet/ownfleet-route-stops-section';
import { OwnFleetStep1MetricsBar } from '@/components/ownfleet/ownfleet-step1-metrics-bar';
import { OwnFleetTripSummarySection } from '@/components/ownfleet/ownfleet-trip-summary-section';
import {
    TRIP_TYPE_LABEL,
    calculateDieselBudget,
    calculateExpectedRunningKm,
    calculatePlannedDiesel,
    classifyLegLoad,
    computeMultiPointBalance,
    computeOwnFleetTripSummary,
    createInitialMultiPointDraft,
    createInitialOneWayLegs,
    createInitialRoundTripLegs,
    driverLicenseWarning,
    emptyOwnFleetPlanningState,
    hydrateMultiPointFromServer,
    hydrateRoundTripLegsFromServer,
    roundTripLegBillingCustomerId,
    summarizeRoundTripLegs,
    type BankCashAccountOption,
    type MultiPointDropDraft,
    type MultiPointPickupDraft,
    type OwnFleetTripPlanningState,
    type RoundTripLegDraft,
    type TripType,
} from '@/lib/ownfleet-trip';
import { formatDisplayDate, todayIsoDate } from '@/lib/dates';
import {
    formatAmount,
    formatKgAsMt,
    formatQuantity,
    formatRate,
    formatWeightMt,
} from '@/lib/display-format';

type Option = { value: string; label: string };
type NamedOption = {
    id: string;
    name: string;
    hsn_code?: string | null;
    city?: string | null;
    state?: string | null;
};
type VehicleOption = VehicleSelectOption;

type GoodsRow = BiltyGoodsRow;

type EwbRow = {
    ewb_number: string;
    ewb_date: string;
    valid_until: string;
};

type ChargeRow = {
    description: string;
    amount: string;
};

type LrCreateDraft = {
    lrNumber: string;
    lrDate: string;
    vehicleId: string;
    gstPayableBySelection: string;
    gstPayableByPartyId: string;
    billingCustomerId: string;
    consignorPartyId: string;
    consigneePartyId: string;
    intendedPayeeType: IntendedPayeeType;
    intendedPayeePartyId: string;
    driverPartyId: string;
    useSubstituteDriver: boolean;
    substituteDriverPartyId: string;
    ownFleetPlanning: OwnFleetTripPlanningState;
    roundTripLegs: Array<
        Omit<
            RoundTripLegDraft,
            'billing_customer_name' | 'gst_payable_by_party_name'
        > & {
            billing_customer_name?: string;
            gst_payable_by_party_name?: string;
        }
    >;
    multiPointPickups: MultiPointPickupDraft[];
    multiPointDrops: Array<
        Omit<MultiPointDropDraft, 'allocations'> & {
            allocations: Array<
                Omit<
                    MultiPointDropDraft['allocations'][number],
                    'gst_payable_by_party_name'
                > & {
                    gst_payable_by_party_name?: string;
                }
            >;
        }
    >;
    fromStationId: string;
    toStationId: string;
    goods: GoodsRow[];
    ewbs: EwbRow[];
    externalGrNumber: string;
    clientInvoiceNumber: string;
    clientReferenceNumber: string;
    lcNumber: string;
    lcDate: string;
    sealNumber: string;
    referenceByPartyId: string;
    referenceBy: string;
    declaredGoodsValue: string;
    charges: ChargeRow[];
    fromText: string;
    toText: string;
};

type TripPlanningDetail = {
    id: string;
    status: string;
    trip_type: TripType;
    trip_type_label?: string | null;
    trip_locked_reason?: string | null;
    driver_party_id: string | null;
    driver_name?: string | null;
    primary_driver_party_id?: string | null;
    primary_driver_name?: string | null;
    substitute_driver_party_id?: string | null;
    substitute_driver_name?: string | null;
    use_substitute_driver?: boolean;
    start_at: string | null;
    expected_end_at: string | null;
    planned_starting_odometer: string | null;
    ending_odometer?: string | null;
    expected_distance: string | null;
    planned_diesel_liters: string | null;
    diesel_rate_per_liter: string | null;
    diesel_budget: string | null;
    planned_mileage_km_per_liter: string | null;
    planned_driver_advance: string | null;
    planning_notes: string | null;
    has_recorded_advance?: boolean;
    multi_point_url?: string | null;
    route_legs?: Array<{
        id?: string | null;
        sequence_no: number;
        from_station_id: string | null;
        to_station_id: string | null;
        consignor_party_id?: string | null;
        consignee_party_id?: string | null;
        billing_customer_party_id?: string | null;
        billing_customer_name?: string | null;
        gst_payable_by_selection?: string | null;
        gst_payable_by_party_id?: string | null;
        gst_payable_by_party_name?: string | null;
        is_return_leg?: boolean;
        is_empty_leg?: boolean;
        goods_type_id?: string | null;
        package_type_id?: string | null;
        goods_description?: string | null;
        package_count?: string | null;
        weight_per_unit?: string | null;
        actual_weight?: string | null;
        charged_weight?: string | null;
        freight_rate_type?: string | null;
        freight_rate?: string | null;
        goods_value?: string | null;
        distance_km?: string | null;
        mileage_km_per_liter?: string | null;
        ewb_number?: string | null;
        ewb_date?: string | null;
        valid_until?: string | null;
    }>;
    multi_point_pickups?: Array<{
        id?: string | null;
        pickup_code?: string | null;
        station_id: string;
        station_name?: string | null;
        consignor_party_id?: string | null;
        consignor_name?: string | null;
        goods_type_id?: string | null;
        goods_description?: string | null;
        weight: string;
        pickup_date: string | null;
    }>;
    multi_point_drops?: Array<{
        id?: string | null;
        drop_code?: string | null;
        station_id: string;
        station_name?: string | null;
        consignee_party_id?: string | null;
        consignee_name?: string | null;
        allocations?: Array<{
            id?: string | null;
            pickup_code?: string | null;
            pickup_index?: number;
            goods_type_id?: string | null;
            package_type_id?: string | null;
            goods_description?: string | null;
            package_count?: string | null;
            weight_per_unit?: string | null;
            actual_weight?: string | null;
            charged_weight?: string | null;
            freight_rate_type?: string | null;
            freight_rate?: string | null;
            goods_value?: string | null;
            distance_km?: string | null;
            ewb_number?: string | null;
            ewb_date?: string | null;
            valid_until?: string | null;
            gst_payable_by_selection?: string | null;
            gst_payable_by_party_id?: string | null;
            gst_payable_by_party_name?: string | null;
        }>;
    }>;
    sibling_bilties?: Array<{
        id: string;
        lr_number: string;
        trip_sequence_no?: number | null;
        trip_pickup_code?: string | null;
        trip_drop_code?: string | null;
        from_station_name?: string | null;
        to_station_name?: string | null;
        actual_weight?: string | null;
        charged_weight?: string | null;
        freight_total?: string | null;
    }>;
};

type LorryReceiptDetail = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow_context: string;
    from_text: string | null;
    to_text: string | null;
    from_station_id: string | null;
    to_station_id: string | null;
    consignor_party_id: string | null;
    consignee_party_id: string | null;
    billing_customer_party_id?: string | null;
    vehicle_id?: string | null;
    driver_party_id?: string | null;
    driver_name?: string | null;
    intended_payee_type?: string | null;
    intended_payee_party_id?: string | null;
    intended_payee_party_name?: string | null;
    intended_payee_contact_number?: string | null;
    goods_value: string | null;
    external_gr_number?: string | null;
    client_invoice_number?: string | null;
    client_reference_number?: string | null;
    lc_number?: string | null;
    lc_date?: string | null;
    seal_number?: string | null;
    reference_by?: string | null;
    reference_by_party_id?: string | null;
    reference_by_party_name?: string | null;
    gst_payable_by_selection?: string | null;
    gst_payable_by_party_id?: string | null;
    gst_payable_by_party_name?: string | null;
    trip_planning?: TripPlanningDetail | null;
    goods: Array<{
        id?: string | null;
        goods_type_id: string | null;
        package_type_id: string | null;
        goods_description: string | null;
        hsn_code?: string | null;
        package_count: string | null;
        actual_weight: string | null;
        charged_weight: string | null;
        freight_rate_type: string;
        rate_semantics?: string | null;
        freight_rate: string;
        goods_value: string | null;
    }>;
    eway_bills: Array<{
        ewb_number: string;
        ewb_date: string | null;
        valid_until: string | null;
    }>;
    additional_charges: Array<{
        description: string;
        amount: string;
    }>;
};

type Props = {
    mode: 'create' | 'edit';
    workflowContext: string | null;
    contextLabel: string;
    lorryReceipt: LorryReceiptDetail | null;
    suggestedLrNumber?: string | null;
    formOptions: {
        rateTypeOptions: Option[];
        consignors: PartyOption[];
        consignees: PartyOption[];
        billingCustomers?: PartyOption[];
        stations: NamedOption[];
        goodsTypes: NamedOption[];
        packageTypes: NamedOption[];
        gstPayableBy?: {
            applicable: boolean;
            options: Array<{ value: string; label: string }>;
        };
        vehicles?: VehicleOption[];
        drivers?: PartyOption[];
        bankCashAccounts?: BankCashAccountOption[];
        vehicleQuickCreate?: {
            ownershipOptions?: Option[];
            truckTypesAvailable?: boolean;
            truckTypes: NamedOption[];
            tyreLayouts: NamedOption[];
            drivers: NamedOption[];
            truckTypesStoreUrl?: string | null;
            tyreLayoutsStoreUrl?: string | null;
        };
    };
    urls: {
        index: string;
        store?: string;
        update?: string;
        show?: string;
        parties_options?: string | null;
        parties_tds_for_payee?: string | null;
        parties_create?: string | null;
        parties_store?: string | null;
        vehicles_options?: string | null;
        vehicles_create?: string | null;
        vehicles_store?: string | null;
        goods_types_store?: string | null;
        package_types_store?: string | null;
        stations_store?: string | null;
    };
    permissions?: {
        can_view_freight?: boolean;
        can_create_lorry_hire?: boolean;
        can_manage_expenses?: boolean;
        can_quick_create_catalogues?: boolean;
    };
};

type GoodsFieldSource = BiltyGoodsFieldSource;

const NEW_ROW_RATE_TYPE_VALUES = new Set<string>(
    FREIGHT_RATE_TYPE_OPTIONS.map((option) => option.value),
);

const fieldClass =
    'flex h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm';
const dateFieldClass = `${fieldClass} min-w-[12rem] max-w-full`;

type IntendedPayeeType = 'owner' | 'agency' | '';

function todayIsoLocal(): string {
    return todayIsoDate();
}

function sumNumericStrings(values: string[]): number {
    return values.reduce((total, raw) => {
        const n = parseNumeric(raw);
        return n === null ? total : total + n;
    }, 0);
}

const emptyGoods = emptyBiltyGoods;

function computeLrSummary(goodsRows: GoodsRow[], chargeRows: ChargeRow[]) {
    const totalActual = sumNumericStrings(
        goodsRows.map((row) => row.actual_weight),
    );
    const totalCharged = sumNumericStrings(
        goodsRows.map((row) => row.charged_weight),
    );
    const totalFreight = goodsRows.reduce((total, row) => {
        const preview = computeFreightPreview(row);
        return preview === null ? total : total + preview;
    }, 0);
    const totalAdditional = sumNumericStrings(
        chargeRows.map((row) => row.amount),
    );
    return {
        totalActual: formatFixed(totalActual, 3),
        totalCharged: formatFixed(totalCharged, 3),
        totalFreight: formatFixed(totalFreight, 2),
        totalAdditional: formatFixed(totalAdditional, 2),
        totalAmount: formatFixed(totalFreight + totalAdditional, 2),
    };
}

function formatGoodsRowReview(
    row: GoodsRow,
    index: number,
    goodsTypes: NamedOption[],
    packageTypes: NamedOption[],
    mayViewFreight: boolean,
): string {
    const goodsLabel =
        goodsTypes.find((option) => option.id === row.goods_type_id)?.name ??
        `Goods ${index + 1}`;
    const packageLabel =
        packageTypes.find((option) => option.id === row.package_type_id)
            ?.name ?? '—';
    const freightPreview = computeFreightPreview(row);
    return [
        goodsLabel,
        `Pkg ${packageLabel}`,
        `Units ${row.package_count || '—'}`,
        `Wt/Unit ${formatWeightMt(row.weight_per_unit)}`,
        `Actual ${formatWeightMt(row.actual_weight)}`,
        `Charged ${formatWeightMt(row.charged_weight)}`,
        mayViewFreight
            ? `Rate ${formatRate(row.freight_rate)} (${freightRateTypeLabel(row.freight_rate_type || '')})`
            : null,
        mayViewFreight ? `Freight ${formatAmount(freightPreview)}` : null,
        row.goods_value ? `Value ${formatAmount(row.goods_value)}` : null,
        row.goods_description ? `Desc ${row.goods_description}` : null,
        row.hsn_code?.trim() ? `HSN ${row.hsn_code.trim()}` : null,
    ]
        .filter((part): part is string => part !== null)
        .join(' · ');
}

function formatEwbReview(ewbRows: EwbRow[]): string {
    if (ewbRows.length === 0) {
        return '—';
    }
    return ewbRows.map((row) => row.ewb_number.trim() || '—').join(', ');
}

function formatChargesReview(chargeRows: ChargeRow[]): string {
    if (chargeRows.length === 0) {
        return '—';
    }
    return chargeRows
        .map(
            (row) =>
                `${row.description.trim() || 'Charge'}: ${formatAmount(row.amount)}`,
        )
        .join('; ');
}

function pushScalarChange(
    changes: ChangeReview[],
    label: string,
    previousRaw: string,
    nextRaw: string,
    group?: string,
): void {
    const previous = normalizeComparable(previousRaw);
    const next = normalizeComparable(nextRaw);
    if (previous === next) {
        return;
    }
    if (previous === '' && next !== '') {
        changes.push({
            label,
            previous: '—',
            next,
            changeType: 'added',
            group,
        });
        return;
    }
    if (previous !== '' && next === '') {
        changes.push({
            label,
            previous,
            next: '—',
            changeType: 'removed',
            group,
        });
        return;
    }
    changes.push({
        label,
        previous: previous || '—',
        next: next || '—',
        changeType: 'modified',
        group,
    });
}

function rateTypeOptionsForRow(
    row: GoodsRow,
    allOptions: Option[],
    isNewRow: boolean,
): Option[] {
    if (isNewRow) {
        return allOptions.filter((option) =>
            NEW_ROW_RATE_TYPE_VALUES.has(option.value),
        );
    }
    const filtered = allOptions.filter(
        (option) =>
            NEW_ROW_RATE_TYPE_VALUES.has(option.value) ||
            option.value === row.freight_rate_type,
    );
    if (
        row.freight_rate_type &&
        !filtered.some((option) => option.value === row.freight_rate_type)
    ) {
        return [
            ...filtered,
            {
                value: row.freight_rate_type,
                label: row.freight_rate_type,
            },
        ];
    }
    return filtered.length > 0 ? filtered : allOptions;
}

function resolveLocationDisplay(
    text: string | null | undefined,
    stationId: string | null | undefined,
    stations: NamedOption[],
): string {
    const trimmedText = text?.trim() ?? '';
    if (trimmedText !== '') {
        return trimmedText;
    }
    const stationName = stations.find(
        (station) => station.id === stationId,
    )?.name;
    return stationName ?? '—';
}

function findPartyOption(
    parties: PartyOption[],
    id: string | null | undefined,
): PartyOption | null {
    if (!id) {
        return null;
    }
    return parties.find((party) => party.id === id) ?? null;
}

function FormProcessingBridge({
    processing,
    onChange,
}: {
    processing: boolean;
    onChange: (value: boolean) => void;
}) {
    // Only notify on actual processing transitions — avoid re-firing when the
    // parent passes a new onChange identity while processing is unchanged.
    const previous = useRef<boolean | null>(null);
    useEffect(() => {
        if (previous.current === processing) {
            return;
        }
        previous.current = processing;
        onChange(processing);
    }, [onChange, processing]);
    return null;
}

export default function LrForm({
    mode,
    workflowContext,
    contextLabel: _contextLabel,
    lorryReceipt,
    suggestedLrNumber,
    formOptions,
    urls,
    permissions,
}: Props) {
    const restored = useRestoredCreateFormDraft<LrCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.lorryReceipts,
    );
    const mayViewFreight = permissions?.can_view_freight !== false;
    const canCreateLorryHire = permissions?.can_create_lorry_hire === true;
    const canManageExpenses = permissions?.can_manage_expenses === true;
    const canQuickCreateCatalogues =
        permissions?.can_quick_create_catalogues === true;
    const submitAllowed = useRef(false);
    const redirectToHire = useRef(false);
    const redirectToTrip = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [formProcessing, setFormProcessing] = useState(false);
    const [biltyReview, setBiltyReview] =
        useState<BiltyConfirmationReview | null>(null);
    const [ownFleetConfirmReview, setOwnFleetConfirmReview] =
        useState<OwnFleetConfirmationReview | null>(null);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [tripValidationError, setTripValidationError] = useState<
        string | null
    >(null);
    const [pendingTripTypeSwitch, setPendingTripTypeSwitch] =
        useState<TripType | null>(null);
    const initialGoodsRowCount = useRef(
        lorryReceipt?.goods?.length ? lorryReceipt.goods.length : 1,
    );

    const [lrNumber, setLrNumber] = useState(
        restored?.lrNumber ?? lorryReceipt?.lr_number ?? '',
    );
    const [lrDate, setLrDate] = useState(
        restored?.lrDate ??
            (mode === 'create'
                ? todayIsoLocal()
                : (lorryReceipt?.lr_date ?? '')),
    );
    const [vehicleId, setVehicleId] = useState(
        restored?.vehicleId ?? lorryReceipt?.vehicle_id ?? '',
    );
    const [selectedVehicleMeta, setSelectedVehicleMeta] =
        useState<VehicleSelectOption | null>(() => {
            const initialId =
                restored?.vehicleId ?? lorryReceipt?.vehicle_id ?? '';
            return findOptionById(formOptions.vehicles, initialId);
        });
    const [pendingVehicleSwitch, setPendingVehicleSwitch] = useState<{
        id: string;
        option: VehicleSelectOption | null;
    } | null>(null);
    const gstPayableByApplicable =
        formOptions.gstPayableBy?.applicable ?? false;
    const gstPayableByOptions = formOptions.gstPayableBy?.options ?? [
        { value: 'automatic', label: 'Automatic (Default)' },
        { value: 'consignor', label: 'Consignor' },
        { value: 'consignee', label: 'Consignee' },
        { value: 'transport_agency', label: 'Transport Agency' },
        { value: 'other', label: 'Other' },
    ];
    const [gstPayableBySelection, setGstPayableBySelection] = useState(
        restored?.gstPayableBySelection ??
            (lorryReceipt?.gst_payable_by_selection || 'automatic'),
    );
    const [gstPayableByPartyId, setGstPayableByPartyId] = useState(
        restored?.gstPayableByPartyId ??
            lorryReceipt?.gst_payable_by_party_id ??
            '',
    );
    const [gstPayableByParty, setGstPayableByParty] =
        useState<PartyOption | null>(() => {
            const restoredId =
                restored?.gstPayableByPartyId ??
                lorryReceipt?.gst_payable_by_party_id ??
                '';
            return (
                findPartyOption(
                    formOptions.billingCustomers ?? [],
                    restoredId,
                ) ??
                findPartyOption(formOptions.consignors, restoredId) ??
                findPartyOption(formOptions.consignees, restoredId) ??
                (lorryReceipt?.gst_payable_by_party_id === restoredId &&
                restoredId !== ''
                    ? {
                          id: restoredId,
                          name:
                              lorryReceipt.gst_payable_by_party_name ??
                              'Selected party',
                      }
                    : restoredId !== ''
                      ? { id: restoredId, name: 'Selected party' }
                      : null)
            );
        });
    const [billingCustomerId, setBillingCustomerId] = useState(
        restored?.billingCustomerId ??
            lorryReceipt?.billing_customer_party_id ??
            '',
    );
    const [consignorPartyId, setConsignorPartyId] = useState(
        restored?.consignorPartyId ?? lorryReceipt?.consignor_party_id ?? '',
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        restored?.consigneePartyId ?? lorryReceipt?.consignee_party_id ?? '',
    );
    const [consignorParty, setConsignorParty] = useState<PartyOption | null>(
        () =>
            findPartyOption(
                formOptions.consignors,
                restored?.consignorPartyId ?? lorryReceipt?.consignor_party_id,
            ),
    );
    const [consigneeParty, setConsigneeParty] = useState<PartyOption | null>(
        () =>
            findPartyOption(
                formOptions.consignees,
                restored?.consigneePartyId ?? lorryReceipt?.consignee_party_id,
            ),
    );
    const [intendedPayeeType, setIntendedPayeeType] =
        useState<IntendedPayeeType>(() => {
            if (restored?.intendedPayeeType !== undefined) {
                return restored.intendedPayeeType;
            }
            const stored = lorryReceipt?.intended_payee_type;
            if (stored === 'owner' || stored === 'agency') {
                return stored;
            }
            return '';
        });
    const [intendedPayeePartyId, setIntendedPayeePartyId] = useState(
        restored?.intendedPayeePartyId ??
            lorryReceipt?.intended_payee_party_id ??
            '',
    );
    const [driverPartyId, setDriverPartyId] = useState(
        restored?.driverPartyId ??
            lorryReceipt?.driver_party_id ??
            lorryReceipt?.trip_planning?.driver_party_id ??
            '',
    );
    const [driverParty, setDriverParty] = useState<PartyOption | null>(() => {
        const id =
            restored?.driverPartyId ??
            lorryReceipt?.driver_party_id ??
            lorryReceipt?.trip_planning?.driver_party_id;
        if (!id) {
            return null;
        }
        return (
            findPartyOption(formOptions.drivers ?? [], id) ?? {
                id,
                name:
                    lorryReceipt?.driver_name ??
                    lorryReceipt?.trip_planning?.driver_name ??
                    'Selected driver',
            }
        );
    });
    const [useSubstituteDriver, setUseSubstituteDriver] = useState(
        restored?.useSubstituteDriver ??
            Boolean(lorryReceipt?.trip_planning?.use_substitute_driver),
    );
    const [substituteDriverPartyId, setSubstituteDriverPartyId] = useState(
        restored?.substituteDriverPartyId ??
            lorryReceipt?.trip_planning?.substitute_driver_party_id ??
            '',
    );
    const [substituteDriverParty, setSubstituteDriverParty] =
        useState<PartyOption | null>(() => {
            const id =
                restored?.substituteDriverPartyId ??
                lorryReceipt?.trip_planning?.substitute_driver_party_id;
            if (!id) {
                return null;
            }
            return (
                findPartyOption(formOptions.drivers ?? [], id) ?? {
                    id,
                    name:
                        lorryReceipt?.trip_planning?.substitute_driver_name ??
                        'Selected driver',
                }
            );
        });
    const [agencyPayeeParty, setAgencyPayeeParty] =
        useState<PartyOption | null>(() => {
            const restoredAgencyId =
                restored?.intendedPayeeType === 'agency'
                    ? (restored.intendedPayeePartyId ?? '')
                    : '';
            if (restoredAgencyId !== '') {
                return (
                    findPartyOption(
                        formOptions.billingCustomers ?? [],
                        restoredAgencyId,
                    ) ?? {
                        id: restoredAgencyId,
                        name: 'Selected party',
                    }
                );
            }
            if (
                lorryReceipt?.intended_payee_type === 'agency' &&
                lorryReceipt?.intended_payee_party_id
            ) {
                return {
                    id: lorryReceipt.intended_payee_party_id,
                    name:
                        lorryReceipt.intended_payee_party_name ??
                        lorryReceipt.intended_payee_party_id,
                    contact_number:
                        lorryReceipt.intended_payee_contact_number ?? null,
                };
            }
            return null;
        });
    const [ownFleetPlanning, setOwnFleetPlanning] =
        useState<OwnFleetTripPlanningState>(() => {
            if (restored?.ownFleetPlanning) {
                return mergeCreateFormDraft(
                    emptyOwnFleetPlanningState(todayIsoLocal()),
                    restored.ownFleetPlanning,
                );
            }
            const tp = lorryReceipt?.trip_planning;
            if (!tp) {
                return emptyOwnFleetPlanningState(todayIsoLocal());
            }
            return {
                trip_type: tp.trip_type ?? 'one_way',
                start_at: tp.start_at ?? `${todayIsoLocal()}T00:00`,
                expected_end_at: tp.expected_end_at ?? '',
                planned_starting_odometer: tp.planned_starting_odometer
                    ? normalizeEditableDecimal(tp.planned_starting_odometer, 1)
                    : '',
                ending_odometer: tp.ending_odometer
                    ? normalizeEditableDecimal(tp.ending_odometer, 1)
                    : '',
                expected_distance: tp.expected_distance
                    ? normalizeEditableDecimal(tp.expected_distance, 1)
                    : '',
                planned_diesel_liters: tp.planned_diesel_liters
                    ? normalizeEditableDecimal(tp.planned_diesel_liters, 2)
                    : '',
                diesel_rate_per_liter: tp.diesel_rate_per_liter
                    ? normalizeEditableDecimal(tp.diesel_rate_per_liter, 2)
                    : '',
                diesel_budget: tp.diesel_budget
                    ? normalizeEditableDecimal(tp.diesel_budget, 2)
                    : '',
                planned_mileage_km_per_liter: tp.planned_mileage_km_per_liter
                    ? normalizeEditableDecimal(
                          tp.planned_mileage_km_per_liter,
                          2,
                      )
                    : '',
                planned_diesel_manually_set: Boolean(tp.planned_diesel_liters),
                diesel_budget_manually_set: Boolean(tp.diesel_budget),
                planned_driver_advance: tp.planned_driver_advance
                    ? normalizeEditableDecimal(tp.planned_driver_advance, 2)
                    : '',
                driver_advance_payment_mode: 'cash',
                driver_advance_bank_cash_account_id: '',
                planning_notes: tp.planning_notes ?? '',
            };
        });
    const [roundTripLegs, setRoundTripLegs] = useState<RoundTripLegDraft[]>(
        () => {
            if (restored?.roundTripLegs?.length) {
                const fallbackDate = lorryReceipt?.lr_date ?? todayIsoLocal();
                return mergeCreateFormDraft(
                    createInitialOneWayLegs(fallbackDate),
                    restored.roundTripLegs,
                );
            }
            const serverLegs = lorryReceipt?.trip_planning?.route_legs ?? [];
            const fallbackDate = lorryReceipt?.lr_date ?? todayIsoLocal();
            if (serverLegs.length === 0) {
                const initialType =
                    lorryReceipt?.trip_planning?.trip_type ?? 'one_way';
                return initialType === 'one_way'
                    ? createInitialOneWayLegs(fallbackDate)
                    : createInitialRoundTripLegs(fallbackDate);
            }
            return hydrateRoundTripLegsFromServer(
                serverLegs.map((leg) => ({
                    ...leg,
                    from_station_id: leg.from_station_id ?? '',
                    to_station_id: leg.to_station_id ?? '',
                })),
                fallbackDate,
                lorryReceipt?.billing_customer_party_id ?? '',
            );
        },
    );
    const [initialMultiPoint] = useState(() => {
        const serverPickups =
            lorryReceipt?.trip_planning?.multi_point_pickups ?? [];
        const serverDrops =
            lorryReceipt?.trip_planning?.multi_point_drops ?? [];
        const fallbackDate = lorryReceipt?.lr_date ?? todayIsoLocal();
        if (serverPickups.length === 0 && serverDrops.length === 0) {
            return createInitialMultiPointDraft(fallbackDate);
        }

        // Hydrate once so allocation pickup keys match the pickup rows.
        return hydrateMultiPointFromServer(
            serverPickups.map((pickup) => ({
                ...pickup,
                pickup_code: pickup.pickup_code ?? undefined,
            })),
            serverDrops.map((drop) => ({
                ...drop,
                drop_code: drop.drop_code ?? undefined,
            })),
            fallbackDate,
        );
    });
    const [multiPointPickups, setMultiPointPickups] = useState<
        MultiPointPickupDraft[]
    >(
        mergeCreateFormDraft(
            initialMultiPoint.pickups,
            restored?.multiPointPickups,
        ),
    );
    const [multiPointDrops, setMultiPointDrops] = useState<
        MultiPointDropDraft[]
    >(mergeCreateFormDraft(initialMultiPoint.drops, restored?.multiPointDrops));
    const initialPayeeKey =
        mode === 'edit' &&
        (intendedPayeeType === 'owner' || intendedPayeeType === 'agency') &&
        intendedPayeePartyId !== ''
            ? `${intendedPayeeType}:${intendedPayeePartyId}`
            : null;
    const [confirmedPayeeKey, setConfirmedPayeeKey] = useState<string | null>(
        initialPayeeKey,
    );
    const [payeeConfirmOpen, setPayeeConfirmOpen] = useState(false);
    const suppressAgencyDefaultRef = useRef(false);
    const [payeeGateError, setPayeeGateError] = useState<string | null>(null);
    const [headerQuickCreate, setHeaderQuickCreate] =
        useState<QuickCreatePartyRole | null>(null);
    const [goodsTypes, setGoodsTypes] = useState<NamedOption[]>(
        () => formOptions.goodsTypes,
    );
    const [packageTypes, setPackageTypes] = useState<NamedOption[]>(
        () => formOptions.packageTypes,
    );
    const [catalogueQuickCreate, setCatalogueQuickCreate] = useState<{
        kind: 'goods' | 'package';
        rowIndex: number;
        onCreated?: (itemId: string) => void;
    } | null>(null);
    const [stations, setStations] = useState<NamedOption[]>(
        () => formOptions.stations,
    );
    const [fromStationId, setFromStationId] = useState(
        restored?.fromStationId ?? lorryReceipt?.from_station_id ?? '',
    );
    const [toStationId, setToStationId] = useState(
        restored?.toStationId ?? lorryReceipt?.to_station_id ?? '',
    );
    const [stationQuickCreateTarget, setStationQuickCreateTarget] = useState<{
        onCreated: (stationId: string) => void;
    } | null>(null);
    const goodsTypeComboboxOptions = useMemo(
        (): ComboboxOption[] =>
            goodsTypes.map((item) => ({ id: item.id, label: item.name })),
        [goodsTypes],
    );
    const packageTypeComboboxOptions = useMemo(
        (): ComboboxOption[] =>
            packageTypes.map((item) => ({ id: item.id, label: item.name })),
        [packageTypes],
    );
    const rememberStation = useCallback(
        (option: StationSelectOption | null) => {
            if (!option) {
                return;
            }
            setStations((current) =>
                current.some((row) => row.id === option.id)
                    ? current
                    : [
                          ...current,
                          {
                              id: option.id,
                              name: option.name?.trim() || 'Station',
                              city: option.city ?? null,
                              state: option.state ?? null,
                          },
                      ],
            );
        },
        [],
    );
    const [goods, setGoods] = useState<GoodsRow[]>(() =>
        restored?.goods?.length
            ? mergeCreateFormDraft([emptyGoods()], restored.goods)
            : lorryReceipt?.goods?.length
              ? mapGoodsFromReceipt(lorryReceipt.goods)
              : [emptyGoods()],
    );
    const [ewbs, setEwbs] = useState<EwbRow[]>(() =>
        restored?.ewbs
            ? mergeCreateFormDraft(
                  [
                      {
                          ewb_number: '',
                          ewb_date: '',
                          valid_until: '',
                      },
                  ],
                  restored.ewbs,
              )
            : lorryReceipt?.eway_bills?.length
              ? lorryReceipt.eway_bills.map((row) => ({
                    ewb_number: row.ewb_number,
                    ewb_date: row.ewb_date ?? '',
                    valid_until: row.valid_until ?? '',
                }))
              : [],
    );
    const [externalGrNumber, setExternalGrNumber] = useState(
        restored?.externalGrNumber ?? lorryReceipt?.external_gr_number ?? '',
    );
    const [clientInvoiceNumber, setClientInvoiceNumber] = useState(
        restored?.clientInvoiceNumber ??
            lorryReceipt?.client_invoice_number ??
            '',
    );
    const [clientReferenceNumber, setClientReferenceNumber] = useState(
        restored?.clientReferenceNumber ??
            lorryReceipt?.client_reference_number ??
            '',
    );
    const [lcNumber, setLcNumber] = useState(
        restored?.lcNumber ?? lorryReceipt?.lc_number ?? '',
    );
    const [lcDate, setLcDate] = useState(
        restored?.lcDate ?? lorryReceipt?.lc_date ?? '',
    );
    const [sealNumber, setSealNumber] = useState(
        restored?.sealNumber ?? lorryReceipt?.seal_number ?? '',
    );
    const [referenceByPartyId, setReferenceByPartyId] = useState(
        restored?.referenceByPartyId ??
            lorryReceipt?.reference_by_party_id ??
            '',
    );
    const [referenceByParty, setReferenceByParty] =
        useState<PartyOption | null>(() => {
            const partyId =
                restored?.referenceByPartyId ??
                lorryReceipt?.reference_by_party_id ??
                '';
            if (partyId === '') {
                return null;
            }
            if (
                lorryReceipt?.reference_by_party_id === partyId &&
                lorryReceipt.reference_by_party_name
            ) {
                return {
                    id: partyId,
                    name: lorryReceipt.reference_by_party_name,
                };
            }

            return (
                findPartyOption(
                    formOptions.billingCustomers ?? [],
                    partyId,
                ) ?? {
                    id: partyId,
                    name: 'Selected party',
                }
            );
        });
    const [referenceBy, setReferenceBy] = useState(
        restored?.referenceBy ?? lorryReceipt?.reference_by ?? '',
    );
    const [declaredGoodsValue, setDeclaredGoodsValue] = useState(
        restored?.declaredGoodsValue ??
            (lorryReceipt?.goods_value
                ? normalizeEditableDecimal(lorryReceipt.goods_value, 2)
                : ''),
    );
    const [charges, setCharges] = useState<ChargeRow[]>(() =>
        restored?.charges
            ? mergeCreateFormDraft(
                  [{ description: '', amount: '' }],
                  restored.charges,
              )
            : lorryReceipt?.additional_charges?.length
              ? lorryReceipt.additional_charges.map((row) => ({
                    description: row.description,
                    amount: normalizeEditableDecimal(row.amount, 2),
                }))
              : [],
    );

    const goodsSyncGuard = useRef<Record<number, GoodsFieldSource | null>>({});
    const chargedWeightTouched = useRef<Record<number, boolean>>(
        (() => {
            const initial: Record<number, boolean> = {};
            if (lorryReceipt?.goods?.length) {
                mapGoodsFromReceipt(lorryReceipt.goods).forEach(
                    (row, index) => {
                        if (
                            row.charged_weight !== '' &&
                            row.actual_weight !== '' &&
                            row.charged_weight !== row.actual_weight
                        ) {
                            initial[index] = true;
                        }
                    },
                );
            }
            return initial;
        })(),
    );
    const [fromText, setFromText] = useState(
        restored?.fromText ?? lorryReceipt?.from_text ?? '',
    );
    const [toText, setToText] = useState(
        restored?.toText ?? lorryReceipt?.to_text ?? '',
    );
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.lorryReceipts,
        formId: 'lorry-receipt-form',
        watch: {
            lrNumber,
            lrDate,
            vehicleId,
            selectedVehicleMeta,
            gstPayableBySelection,
            gstPayableByPartyId,
            gstPayableByParty,
            billingCustomerId,
            consignorPartyId,
            consigneePartyId,
            consignorParty,
            consigneeParty,
            intendedPayeeType,
            intendedPayeePartyId,
            driverPartyId,
            driverParty,
            useSubstituteDriver,
            substituteDriverPartyId,
            substituteDriverParty,
            agencyPayeeParty,
            ownFleetPlanning,
            roundTripLegs,
            multiPointPickups,
            multiPointDrops,
            fromStationId,
            toStationId,
            goods,
            ewbs,
            externalGrNumber,
            clientInvoiceNumber,
            clientReferenceNumber,
            lcNumber,
            lcDate,
            sealNumber,
            referenceByPartyId,
            referenceBy,
            declaredGoodsValue,
            charges,
            fromText,
            toText,
        },
        getDefaults: () => {
            const todayDate = todayIsoLocal();
            const multiPoint = createInitialMultiPointDraft(todayDate);

            return {
                lrNumber: '',
                lrDate: todayDate,
                vehicleId: '',
                gstPayableBySelection: 'automatic',
                gstPayableByPartyId: '',
                billingCustomerId: '',
                consignorPartyId: '',
                consigneePartyId: '',
                intendedPayeeType: '',
                intendedPayeePartyId: '',
                driverPartyId: '',
                useSubstituteDriver: false,
                substituteDriverPartyId: '',
                ownFleetPlanning: emptyOwnFleetPlanningState(todayDate),
                roundTripLegs: createInitialOneWayLegs(todayDate),
                multiPointPickups: multiPoint.pickups,
                multiPointDrops: multiPoint.drops,
                fromStationId: '',
                toStationId: '',
                goods: [emptyGoods()],
                ewbs: [],
                externalGrNumber: '',
                clientInvoiceNumber: '',
                clientReferenceNumber: '',
                lcNumber: '',
                lcDate: '',
                sealNumber: '',
                referenceByPartyId: '',
                referenceBy: '',
                declaredGoodsValue: '',
                charges: [],
                fromText: '',
                toText: '',
            } satisfies LrCreateDraft;
        },
        getSnapshot: () =>
            ({
                lrNumber,
                lrDate,
                vehicleId,
                gstPayableBySelection,
                gstPayableByPartyId,
                billingCustomerId,
                consignorPartyId,
                consigneePartyId,
                intendedPayeeType,
                intendedPayeePartyId,
                driverPartyId,
                useSubstituteDriver,
                substituteDriverPartyId,
                ownFleetPlanning,
                roundTripLegs: roundTripLegs.map(
                    ({
                        billing_customer_name: _billingCustomerName,
                        gst_payable_by_party_name: _gstPayableByPartyName,
                        ...leg
                    }) => leg,
                ),
                multiPointPickups,
                multiPointDrops: multiPointDrops.map((drop) => ({
                    ...drop,
                    allocations: drop.allocations.map(
                        ({
                            gst_payable_by_party_name: _gstPayableByPartyName,
                            ...allocation
                        }) => allocation,
                    ),
                })),
                fromStationId,
                toStationId,
                goods,
                ewbs,
                externalGrNumber,
                clientInvoiceNumber,
                clientReferenceNumber,
                lcNumber,
                lcDate,
                sealNumber,
                referenceByPartyId,
                referenceBy,
                declaredGoodsValue,
                charges,
                fromText,
                toText,
            }) satisfies LrCreateDraft,
    });

    const selectedVehicle =
        selectedVehicleMeta ??
        (formOptions.vehicles ?? []).find(
            (vehicle) => vehicle.id === vehicleId,
        );
    const resolvedContext =
        mode === 'edit'
            ? (workflowContext ?? 'broker')
            : selectedVehicle?.ownership === 'own'
              ? 'own_fleet'
              : selectedVehicle?.ownership === 'market'
                ? 'broker'
                : null;
    const isTruckFirstGate =
        mode === 'create' && (!vehicleId || !selectedVehicle);

    const needsStations = resolvedContext === 'own_fleet';
    const needsParties = resolvedContext === 'broker';
    const needsTextLocations = resolvedContext === 'broker';
    const partiesOptional = resolvedContext === 'own_fleet';
    const showVehicle = true;

    const action = mode === 'create' ? urls.store! : urls.update!;
    const method = mode === 'create' ? 'post' : 'patch';
    const title =
        mode === 'create'
            ? 'Add New Good Receipt (Bilty)'
            : `Edit Good Receipt (Bilty) ${lorryReceipt?.lr_number ?? ''}`;
    const isMarketVehicle =
        showVehicle &&
        Boolean(vehicleId) &&
        selectedVehicle?.ownership === 'market';
    const isOwnVehicle =
        showVehicle &&
        Boolean(vehicleId) &&
        selectedVehicle?.ownership === 'own';
    const showPayTo = isMarketVehicle;
    const marketVehicleHasOwner = Boolean(selectedVehicle?.owner_party_id);
    const showPayeeRow =
        showPayTo &&
        (intendedPayeeType === 'owner' || intendedPayeeType === 'agency');
    const tdsPayeePartyId = showPayeeRow
        ? (intendedPayeeType === 'owner'
              ? (selectedVehicle?.owner_party_id ?? intendedPayeePartyId)
              : intendedPayeePartyId) || null
        : null;
    const {
        preview: payeeTdsMeta,
        tdsLabel: tdsPreviewLabel,
        refresh: refreshPayeeTds,
    } = usePayeeTdsPreview(urls.parties_tds_for_payee, tdsPayeePartyId);
    const ownerDeclarationMissing =
        showPayeeRow &&
        isOwnerDeclarationNotSubmitted({
            payeeType: intendedPayeeType,
            ownerPartyId: selectedVehicle?.owner_party_id,
            vehicleFlag: selectedVehicle?.owner_declaration_missing,
            meta: payeeTdsMeta,
        });
    const routeFromLabel =
        partyLocationText(consignorParty) || fromText.trim() || '—';
    const routeToLabel =
        partyLocationText(consigneeParty) || toText.trim() || '—';
    const routeFlowHint =
        routeFromLabel !== '—' && routeToLabel !== '—'
            ? `${routeFromLabel} → ${routeToLabel}`
            : 'Goods move from consignor → consignee';

    const vehicleOptionsWithSelection = useMemo(() => {
        const base = formOptions.vehicles ?? [];
        if (
            selectedVehicleMeta &&
            !base.some((item) => item.id === selectedVehicleMeta.id)
        ) {
            return [selectedVehicleMeta, ...base];
        }
        return base;
    }, [formOptions.vehicles, selectedVehicleMeta]);

    const driverOptionsWithSelection = useMemo(() => {
        const base = formOptions.drivers ?? [];
        const extras = [driverParty, substituteDriverParty].filter(
            (p): p is PartyOption =>
                Boolean(p?.id) && !base.some((item) => item.id === p?.id),
        );
        return [...base, ...extras];
    }, [driverParty, formOptions.drivers, substituteDriverParty]);

    const referenceByOptions = useMemo(() => {
        const base = formOptions.billingCustomers ?? [];
        if (
            referenceByParty &&
            !base.some((item) => item.id === referenceByParty.id)
        ) {
            return [referenceByParty, ...base];
        }

        return base;
    }, [formOptions.billingCustomers, referenceByParty]);

    useEffect(() => {
        if (mode !== 'create' || vehicleId === '') {
            return;
        }
        if (selectedVehicleMeta?.id === vehicleId) {
            return;
        }

        const local = findOptionById(formOptions.vehicles, vehicleId);
        if (local) {
            setSelectedVehicleMeta(local);
            return;
        }

        let cancelled = false;
        void fetchSelectedVehicleOption(urls.vehicles_options, vehicleId).then(
            (vehicle) => {
                if (!cancelled && vehicle) {
                    setSelectedVehicleMeta(vehicle);
                }
            },
        );

        return () => {
            cancelled = true;
        };
    }, [
        formOptions.vehicles,
        mode,
        selectedVehicleMeta?.id,
        urls.vehicles_options,
        vehicleId,
    ]);

    useEffect(() => {
        if (mode !== 'create') {
            return;
        }

        const resolveParty = (
            partyId: string,
            current: PartyOption | null,
            lists: Array<PartyOption[] | undefined>,
            role: string,
            apply: (party: PartyOption | null) => void,
        ): void => {
            if (partyId === '') {
                if (current !== null) {
                    apply(null);
                }
                return;
            }
            if (current?.id === partyId && current.name !== 'Selected party') {
                return;
            }
            for (const list of lists) {
                const found = findPartyOption(list ?? [], partyId);
                if (found) {
                    apply(found);
                    return;
                }
            }
            void fetchSelectedPartyOption(
                urls.parties_options,
                partyId,
                role,
            ).then((party) => {
                if (party) {
                    apply(party);
                }
            });
        };

        resolveParty(
            consignorPartyId,
            consignorParty,
            [formOptions.consignors],
            'customer',
            setConsignorParty,
        );
        resolveParty(
            consigneePartyId,
            consigneeParty,
            [formOptions.consignees],
            'customer',
            setConsigneeParty,
        );
        resolveParty(
            gstPayableByPartyId,
            gstPayableByParty,
            [
                formOptions.billingCustomers,
                formOptions.consignors,
                formOptions.consignees,
            ],
            'customer',
            setGstPayableByParty,
        );
        resolveParty(
            driverPartyId,
            driverParty,
            [formOptions.drivers],
            'driver',
            setDriverParty,
        );
        resolveParty(
            substituteDriverPartyId,
            substituteDriverParty,
            [formOptions.drivers],
            'driver',
            setSubstituteDriverParty,
        );
        resolveParty(
            referenceByPartyId,
            referenceByParty,
            [formOptions.billingCustomers],
            'customer',
            setReferenceByParty,
        );
        if (intendedPayeeType === 'agency') {
            resolveParty(
                intendedPayeePartyId,
                agencyPayeeParty,
                [formOptions.billingCustomers, formOptions.consignors],
                'customer',
                setAgencyPayeeParty,
            );
        }
        // Restore labels from IDs after draft load; later selections set party objects directly.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        consigneePartyId,
        consignorPartyId,
        driverPartyId,
        gstPayableByPartyId,
        intendedPayeePartyId,
        intendedPayeeType,
        mode,
        referenceByPartyId,
        substituteDriverPartyId,
    ]);

    const applyVehicleSelection = useCallback(
        (nextId: string, nextOption: VehicleSelectOption | null) => {
            setVehicleId(nextId);
            setSelectedVehicleMeta(nextOption);
            setConfirmedPayeeKey(null);
            suppressAgencyDefaultRef.current = false;
            setPayeeGateError(null);
            setPayeeConfirmOpen(false);
            setTripValidationError(null);

            if (!nextOption) {
                setIntendedPayeeType('');
                setIntendedPayeePartyId('');
                setAgencyPayeeParty(null);
                setDriverPartyId('');
                setDriverParty(null);
                setUseSubstituteDriver(false);
                setSubstituteDriverPartyId('');
                setSubstituteDriverParty(null);
                setFromStationId('');
                setToStationId('');
                setFromText('');
                setToText('');
                const todayDate = todayIsoLocal();
                const freshMp = createInitialMultiPointDraft(todayDate);
                setOwnFleetPlanning(emptyOwnFleetPlanningState(todayDate));
                setRoundTripLegs(createInitialOneWayLegs(todayDate));
                setMultiPointPickups(freshMp.pickups);
                setMultiPointDrops(freshMp.drops);
                return;
            }

            if (nextOption.ownership === 'market') {
                setFromStationId('');
                setToStationId('');
                setUseSubstituteDriver(false);
                setSubstituteDriverPartyId('');
                setSubstituteDriverParty(null);
                const todayDate = todayIsoLocal();
                const freshMp = createInitialMultiPointDraft(todayDate);
                setOwnFleetPlanning(emptyOwnFleetPlanningState(todayDate));
                setRoundTripLegs(createInitialOneWayLegs(todayDate));
                setMultiPointPickups(freshMp.pickups);
                setMultiPointDrops(freshMp.drops);
                setIntendedPayeePartyId('');
                setAgencyPayeeParty(null);
                setIntendedPayeeType(nextOption.owner_party_id ? '' : 'agency');

                if (
                    nextOption.primary_driver_party_id &&
                    nextOption.primary_driver_type === 'temporary'
                ) {
                    setDriverPartyId(nextOption.primary_driver_party_id);
                    setDriverParty({
                        id: nextOption.primary_driver_party_id,
                        name:
                            nextOption.primary_driver_name ??
                            'Temporary Driver',
                        driver_type: 'temporary',
                    });
                } else {
                    setDriverPartyId('');
                    setDriverParty(null);
                }
                return;
            }

            if (nextOption.ownership === 'own') {
                setIntendedPayeeType('');
                setIntendedPayeePartyId('');
                setAgencyPayeeParty(null);
                setFromText('');
                setToText('');
                setUseSubstituteDriver(false);
                setSubstituteDriverPartyId('');
                setSubstituteDriverParty(null);
                if (nextOption.primary_driver_party_id) {
                    setDriverPartyId(nextOption.primary_driver_party_id);
                    setDriverParty({
                        id: nextOption.primary_driver_party_id,
                        name:
                            nextOption.primary_driver_name ?? 'Primary Driver',
                        driver_type:
                            nextOption.primary_driver_type ?? 'permanent',
                        license_expiry:
                            nextOption.primary_driver_license_expiry ?? null,
                    });
                } else {
                    setDriverPartyId('');
                    setDriverParty(null);
                }
                const todayDate = todayIsoLocal();
                const freshPlanning = emptyOwnFleetPlanningState(todayDate);
                if (nextOption.last_odometer_km) {
                    freshPlanning.planned_starting_odometer =
                        normalizeEditableDecimal(
                            nextOption.last_odometer_km,
                            1,
                        );
                }
                if (nextOption.default_mileage_km_per_liter) {
                    freshPlanning.planned_mileage_km_per_liter =
                        normalizeEditableDecimal(
                            nextOption.default_mileage_km_per_liter,
                            2,
                        );
                }
                const freshMp = createInitialMultiPointDraft(todayDate);
                setOwnFleetPlanning(freshPlanning);
                // Market → Own keeps compatible cargo on the One Way leg.
                setRoundTripLegs(
                    selectedVehicle?.ownership === 'market'
                        ? createInitialOneWayLegs(todayDate, {
                              fromStationId,
                              toStationId,
                              consignorId: consignorPartyId,
                              consigneeId: consigneePartyId,
                              goodsRow: goods[0] ?? null,
                          })
                        : createInitialOneWayLegs(todayDate),
                );
                setMultiPointPickups(freshMp.pickups);
                setMultiPointDrops(freshMp.drops);
            }
        },
        [
            consigneePartyId,
            consignorPartyId,
            fromStationId,
            goods,
            selectedVehicle?.ownership,
            toStationId,
        ],
    );

    const hasIncompatibleVehicleData = useCallback(
        (targetOption: VehicleSelectOption | null): boolean => {
            if (!selectedVehicle || !vehicleId) {
                return false;
            }
            const targetOwnership = targetOption?.ownership ?? null;
            if (selectedVehicle.ownership === 'market') {
                const defaultTempDriver =
                    selectedVehicle.primary_driver_type === 'temporary'
                        ? (selectedVehicle.primary_driver_party_id ?? '')
                        : '';
                const manualDriver =
                    driverPartyId !== '' && driverPartyId !== defaultTempDriver;
                const defaultPayeeType = selectedVehicle.owner_party_id
                    ? ''
                    : 'agency';
                const payeeTypeChanged =
                    targetOwnership !== 'market' &&
                    intendedPayeeType !== defaultPayeeType;
                const manualAgency =
                    intendedPayeeType === 'agency' &&
                    intendedPayeePartyId !== '';
                const payeeConfirmed = confirmedPayeeKey !== null;
                const leavingBrokerLocations =
                    targetOwnership !== 'market' &&
                    (fromText.trim() !== '' || toText.trim() !== '');

                return (
                    manualDriver ||
                    payeeTypeChanged ||
                    manualAgency ||
                    payeeConfirmed ||
                    leavingBrokerLocations
                );
            }
            if (selectedVehicle.ownership === 'own') {
                const leavingOwnStations =
                    targetOwnership !== 'own' &&
                    (fromStationId !== '' ||
                        toStationId !== '' ||
                        roundTripLegs.some(
                            (leg) =>
                                leg.from_station_id !== '' ||
                                leg.to_station_id !== '',
                        ) ||
                        multiPointPickups.some(
                            (pickup) => pickup.station_id !== '',
                        ) ||
                        multiPointDrops.some((drop) => drop.station_id !== ''));
                const defaultDriver =
                    selectedVehicle.primary_driver_party_id ?? '';
                const manualDriverChanged =
                    driverPartyId !== '' && driverPartyId !== defaultDriver;
                const defaultMileage =
                    selectedVehicle.default_mileage_km_per_liter
                        ? normalizeEditableDecimal(
                              selectedVehicle.default_mileage_km_per_liter,
                              2,
                          )
                        : '';
                const hasPlanningEdits =
                    ownFleetPlanning.trip_type !== 'one_way' ||
                    ownFleetPlanning.expected_end_at !== '' ||
                    ownFleetPlanning.expected_distance !== '' ||
                    ownFleetPlanning.planned_diesel_liters !== '' ||
                    ownFleetPlanning.diesel_rate_per_liter !== '' ||
                    ownFleetPlanning.diesel_budget !== '' ||
                    (ownFleetPlanning.planned_mileage_km_per_liter !== '' &&
                        ownFleetPlanning.planned_mileage_km_per_liter !==
                            defaultMileage) ||
                    ownFleetPlanning.planned_driver_advance !== '' ||
                    ownFleetPlanning.planning_notes.trim() !== '';
                const defaultOdo = selectedVehicle.last_odometer_km
                    ? normalizeEditableDecimal(
                          selectedVehicle.last_odometer_km,
                          1,
                      )
                    : '';
                const modifiedOdo =
                    ownFleetPlanning.planned_starting_odometer !== '' &&
                    ownFleetPlanning.planned_starting_odometer !== defaultOdo;

                return (
                    leavingOwnStations ||
                    useSubstituteDriver ||
                    substituteDriverPartyId !== '' ||
                    manualDriverChanged ||
                    hasPlanningEdits ||
                    modifiedOdo
                );
            }
            return false;
        },
        [
            confirmedPayeeKey,
            driverPartyId,
            fromStationId,
            fromText,
            intendedPayeePartyId,
            intendedPayeeType,
            multiPointDrops,
            multiPointPickups,
            ownFleetPlanning,
            roundTripLegs,
            selectedVehicle,
            substituteDriverPartyId,
            toStationId,
            toText,
            useSubstituteDriver,
            vehicleId,
        ],
    );

    const handleVehicleSelectChange = useCallback(
        (nextId: string, nextOption: VehicleSelectOption | null) => {
            if (nextId === vehicleId) {
                setSelectedVehicleMeta(nextOption);
                return;
            }
            if (
                vehicleId &&
                selectedVehicle &&
                hasIncompatibleVehicleData(nextOption)
            ) {
                setPendingVehicleSwitch({ id: nextId, option: nextOption });
                return;
            }
            applyVehicleSelection(nextId, nextOption);
        },
        [
            applyVehicleSelection,
            hasIncompatibleVehicleData,
            selectedVehicle,
            vehicleId,
        ],
    );

    useEffect(() => {
        if (!needsTextLocations) {
            return;
        }
        const next = partyLocationText(consignorParty);
        if (next !== '') {
            setFromText(next);
        }
    }, [consignorParty, needsTextLocations]);

    useEffect(() => {
        if (!needsTextLocations) {
            return;
        }
        const next = partyLocationText(consigneeParty);
        if (next !== '') {
            setToText(next);
        }
    }, [consigneeParty, needsTextLocations]);

    useEffect(() => {
        if (!isMarketVehicle) {
            setIntendedPayeeType('');
            setIntendedPayeePartyId('');
            setAgencyPayeeParty(null);
        }
    }, [isMarketVehicle]);

    useEffect(() => {
        if (
            !isMarketVehicle ||
            suppressAgencyDefaultRef.current ||
            marketVehicleHasOwner ||
            intendedPayeeType === 'agency'
        ) {
            return;
        }
        if (intendedPayeeType === 'owner') {
            setIntendedPayeePartyId('');
        }
        setIntendedPayeeType('agency');
    }, [intendedPayeeType, isMarketVehicle, marketVehicleHasOwner]);

    const payeeCandidateKey = useMemo(() => {
        if (!showPayeeRow) {
            return null;
        }
        if (intendedPayeeType !== 'owner' && intendedPayeeType !== 'agency') {
            return null;
        }
        const partyId =
            intendedPayeeType === 'owner'
                ? (selectedVehicle?.owner_party_id ?? intendedPayeePartyId)
                : intendedPayeePartyId;
        if (!partyId) {
            return null;
        }

        return `${intendedPayeeType}:${partyId}`;
    }, [
        intendedPayeePartyId,
        intendedPayeeType,
        selectedVehicle?.owner_party_id,
        showPayeeRow,
    ]);

    useEffect(() => {
        if (
            !payeeCandidateKey ||
            payeeCandidateKey === confirmedPayeeKey ||
            payeeConfirmOpen
        ) {
            return;
        }
        setPayeeConfirmOpen(true);
    }, [confirmedPayeeKey, payeeCandidateKey, payeeConfirmOpen]);

    useEffect(() => {
        if (!isOwnVehicle) {
            setUseSubstituteDriver(false);
            setSubstituteDriverPartyId('');
        }
    }, [isOwnVehicle]);

    const allowedOwnershipValues = useMemo(
        () =>
            (formOptions.vehicleQuickCreate?.ownershipOptions ?? []).map(
                (item) => item.value,
            ),
        [formOptions.vehicleQuickCreate?.ownershipOptions],
    );
    const allowOwnQuickCreate =
        allowedOwnershipValues.length === 0 ||
        allowedOwnershipValues.includes('own');
    const allowMarketQuickCreate =
        allowedOwnershipValues.length === 0 ||
        allowedOwnershipValues.includes('market');
    const defaultQuickVehicleOwnership: 'market' | 'own' =
        allowMarketQuickCreate ? 'market' : 'own';
    const normalizedVehicleCatalogues = useMemo(
        () =>
            formOptions.vehicleQuickCreate
                ? {
                      truckTypesAvailable:
                          formOptions.vehicleQuickCreate.truckTypesAvailable,
                      truckTypes: formOptions.vehicleQuickCreate.truckTypes,
                      tyreLayouts: formOptions.vehicleQuickCreate.tyreLayouts,
                      drivers: formOptions.vehicleQuickCreate.drivers,
                      truckTypesStoreUrl:
                          formOptions.vehicleQuickCreate.truckTypesStoreUrl ??
                          undefined,
                      tyreLayoutsStoreUrl:
                          formOptions.vehicleQuickCreate.tyreLayoutsStoreUrl ??
                          undefined,
                  }
                : undefined,
        [formOptions.vehicleQuickCreate],
    );

    useEffect(() => {
        if (intendedPayeeType !== 'owner') {
            return;
        }
        if (selectedVehicle?.owner_party_id) {
            setIntendedPayeePartyId(selectedVehicle.owner_party_id);
        } else {
            setIntendedPayeePartyId('');
        }
    }, [intendedPayeeType, selectedVehicle?.owner_party_id]);

    const ownershipBadge = useMemo(() => {
        if (!selectedVehicle?.ownership) {
            return null;
        }
        if (selectedVehicle.ownership === 'own') {
            return (
                <Badge variant="secondary" className="shrink-0">
                    Own
                </Badge>
            );
        }
        return null;
    }, [selectedVehicle?.ownership]);

    const applyGoodsField = useCallback(
        (index: number, patch: Partial<GoodsRow>, source: GoodsFieldSource) => {
            goodsSyncGuard.current[index] = source;
            if (source === 'charged_weight') {
                chargedWeightTouched.current[index] = true;
            } else if (source === 'match_actual') {
                chargedWeightTouched.current[index] = false;
            }
            setGoods((current) =>
                current.map((row, rowIndex) =>
                    rowIndex === index
                        ? syncGoodsRow(
                              row,
                              patch,
                              source,
                              chargedWeightTouched.current[index] === true,
                          )
                        : row,
                ),
            );
            goodsSyncGuard.current[index] = null;
        },
        [],
    );

    const summary = useMemo(() => {
        const totalUnits = sumNumericStrings(
            goods.map((row) => row.package_count),
        );
        const totalGoodsValue = sumNumericStrings(
            goods.map((row) => row.goods_value),
        );
        const freightTotals = computeLrSummary(goods, charges);

        return {
            totalUnits: formatPackageCount(String(totalUnits)),
            totalGoodsValue: formatFixed(totalGoodsValue, 2),
            totalActual: freightTotals.totalActual,
            totalCharged: freightTotals.totalCharged,
            totalFreight: formatFixed(Number(freightTotals.totalFreight), 2),
            totalAdditional: formatFixed(
                Number(freightTotals.totalAdditional),
                2,
            ),
            totalAmount: formatFixed(Number(freightTotals.totalAmount), 2),
        };
    }, [charges, goods]);

    const roundTripSummary = useMemo(
        () =>
            summarizeRoundTripLegs(roundTripLegs, selectedVehicle?.capacity_mt),
        [roundTripLegs, selectedVehicle?.capacity_mt],
    );

    const multiPointBalance = useMemo(
        () =>
            computeMultiPointBalance(
                multiPointPickups,
                multiPointDrops,
                stations,
                formOptions.consignors,
                formOptions.consignees,
            ),
        [
            formOptions.consignees,
            formOptions.consignors,
            multiPointDrops,
            multiPointPickups,
            stations,
        ],
    );

    const activeOwnFleetRouteTotals = useMemo(() => {
        const additionalNum = charges.reduce(
            (sum, row) => sum + (parseNumeric(row.amount) ?? 0),
            0,
        );
        if (
            ownFleetPlanning.trip_type === 'round_trip' ||
            ownFleetPlanning.trip_type === 'one_way'
        ) {
            return {
                totalActualMt: roundTripSummary.totalActualMt,
                totalChargedMt: roundTripSummary.totalChargedMt,
                totalFreight: roundTripSummary.totalFreight,
                totalAdditionalCharges: additionalNum,
            };
        }
        if (ownFleetPlanning.trip_type === 'multi_point') {
            return {
                totalActualMt: multiPointBalance.totalPickupMt,
                totalChargedMt: multiPointBalance.totalChargedMt,
                totalFreight: multiPointBalance.totalFreight,
                totalAdditionalCharges: additionalNum,
            };
        }
        return {
            totalActualMt: parseNumeric(summary.totalActual) ?? 0,
            totalChargedMt: parseNumeric(summary.totalCharged) ?? 0,
            totalFreight: parseNumeric(summary.totalFreight) ?? 0,
            totalAdditionalCharges: additionalNum,
        };
    }, [
        charges,
        multiPointBalance.totalChargedMt,
        multiPointBalance.totalFreight,
        multiPointBalance.totalPickupMt,
        ownFleetPlanning.trip_type,
        roundTripSummary.totalActualMt,
        roundTripSummary.totalChargedMt,
        roundTripSummary.totalFreight,
        summary.totalActual,
        summary.totalCharged,
        summary.totalFreight,
    ]);

    const activeOwnFleetSummary = useMemo(
        () =>
            computeOwnFleetTripSummary({
                ...activeOwnFleetRouteTotals,
                planning: ownFleetPlanning,
            }),
        [activeOwnFleetRouteTotals, ownFleetPlanning],
    );

    const routeDerivedDistanceKm = useMemo<number | null>(() => {
        if (
            ownFleetPlanning.trip_type === 'round_trip' ||
            ownFleetPlanning.trip_type === 'one_way'
        ) {
            return roundTripSummary.totalDistanceKm > 0
                ? roundTripSummary.totalDistanceKm
                : null;
        }
        if (ownFleetPlanning.trip_type === 'multi_point') {
            return multiPointBalance.totalDistanceKm > 0
                ? multiPointBalance.totalDistanceKm
                : null;
        }
        return null;
    }, [
        multiPointBalance.totalDistanceKm,
        ownFleetPlanning.trip_type,
        roundTripSummary.totalDistanceKm,
    ]);

    const ownFleetLoadMix = useMemo(() => {
        const cap = selectedVehicle?.capacity_mt;
        let full = 0;
        let half = 0;
        let empty = 0;

        if (ownFleetPlanning.trip_type === 'multi_point') {
            multiPointBalance.generatedBilties.forEach((b) => {
                const load = classifyLegLoad(b.actualWeightMt, cap, false);
                if (load.status === 'EMPTY') empty += 1;
                else if (load.status === 'HALF') half += 1;
                else full += 1;
            });
        } else {
            roundTripLegs.forEach((leg) => {
                const load = classifyLegLoad(
                    leg.actual_weight,
                    cap,
                    leg.is_empty_leg,
                );
                if (load.status === 'EMPTY') empty += 1;
                else if (load.status === 'HALF') half += 1;
                else full += 1;
            });
        }

        return { full, half, empty };
    }, [
        multiPointBalance.generatedBilties,
        ownFleetPlanning.trip_type,
        roundTripLegs,
        selectedVehicle?.capacity_mt,
    ]);

    const ownFleetLicenseAlert = useMemo(() => {
        if (!isOwnVehicle) {
            return null;
        }
        const effectiveExpiry =
            driverParty?.license_expiry ??
            (driverPartyId === (selectedVehicle?.primary_driver_party_id ?? '')
                ? selectedVehicle?.primary_driver_license_expiry
                : null);
        return driverLicenseWarning(
            effectiveExpiry,
            lrDate || ownFleetPlanning.start_at,
        );
    }, [
        driverParty?.license_expiry,
        driverPartyId,
        isOwnVehicle,
        lrDate,
        ownFleetPlanning.start_at,
        selectedVehicle?.primary_driver_license_expiry,
        selectedVehicle?.primary_driver_party_id,
    ]);

    useEffect(() => {
        if (!isOwnVehicle || ownFleetPlanning.planned_diesel_manually_set) {
            return;
        }
        const runningKm = calculateExpectedRunningKm(
            ownFleetPlanning.planned_starting_odometer,
            ownFleetPlanning.ending_odometer,
        );
        const targetKm =
            runningKm !== null && runningKm > 0
                ? runningKm
                : (routeDerivedDistanceKm ??
                  parseNumeric(ownFleetPlanning.expected_distance) ??
                  0);
        const autoDiesel = calculatePlannedDiesel(
            targetKm > 0 ? targetKm : null,
            ownFleetPlanning.planned_mileage_km_per_liter,
        );
        const nextLiters =
            autoDiesel !== null ? Math.min(autoDiesel, 10000).toFixed(2) : '';
        const autoBudget = calculateDieselBudget(
            nextLiters,
            ownFleetPlanning.diesel_rate_per_liter,
        );
        const nextBudget = autoBudget !== null ? autoBudget.toFixed(2) : '';

        if (
            nextLiters !== ownFleetPlanning.planned_diesel_liters ||
            nextBudget !== ownFleetPlanning.diesel_budget
        ) {
            setOwnFleetPlanning((cur) => ({
                ...cur,
                planned_diesel_liters: nextLiters,
                diesel_budget: nextBudget,
            }));
        }
    }, [
        isOwnVehicle,
        ownFleetPlanning.diesel_budget,
        ownFleetPlanning.diesel_rate_per_liter,
        ownFleetPlanning.ending_odometer,
        ownFleetPlanning.expected_distance,
        ownFleetPlanning.planned_diesel_liters,
        ownFleetPlanning.planned_diesel_manually_set,
        ownFleetPlanning.planned_mileage_km_per_liter,
        ownFleetPlanning.planned_starting_odometer,
        routeDerivedDistanceKm,
    ]);

    const handleOwnFleetDriverChange = useCallback(
        (nextDriverId: string, nextDriverOption: PartyOption | null) => {
            setDriverPartyId(nextDriverId);
            setDriverParty(nextDriverOption);
            const primaryId = selectedVehicle?.primary_driver_party_id ?? '';
            if (
                primaryId !== '' &&
                nextDriverId !== '' &&
                nextDriverId !== primaryId
            ) {
                setUseSubstituteDriver(true);
                setSubstituteDriverPartyId(nextDriverId);
                setSubstituteDriverParty(nextDriverOption);
            } else {
                setUseSubstituteDriver(false);
                setSubstituteDriverPartyId('');
                setSubstituteDriverParty(null);
            }
        },
        [selectedVehicle?.primary_driver_party_id],
    );

    const hasMeaningfulRouteDataForTripSwitch = useCallback(
        (fromType: TripType): boolean => {
            if (fromType === 'one_way') {
                return (
                    fromStationId !== '' ||
                    toStationId !== '' ||
                    consignorPartyId !== '' ||
                    consigneePartyId !== '' ||
                    goods.length > 1 ||
                    goods.some(
                        (row) =>
                            row.actual_weight !== '' ||
                            row.charged_weight !== '' ||
                            (row.freight_rate !== '' &&
                                row.freight_rate !== '0') ||
                            row.goods_description.trim() !== '',
                    ) ||
                    ewbs.length > 0 ||
                    roundTripLegs.length > 1 ||
                    roundTripLegs.some(
                        (leg) =>
                            leg.from_station_id !== '' ||
                            leg.to_station_id !== '' ||
                            leg.actual_weight !== '' ||
                            leg.goods_description.trim() !== '' ||
                            leg.distance_km !== '' ||
                            (leg.freight_rate !== '' &&
                                leg.freight_rate !== '0'),
                    )
                );
            }
            if (fromType === 'round_trip') {
                return (
                    roundTripLegs.length > 2 ||
                    roundTripLegs.some(
                        (leg) =>
                            leg.from_station_id !== '' ||
                            leg.to_station_id !== '' ||
                            leg.actual_weight !== '' ||
                            (leg.freight_rate !== '' &&
                                leg.freight_rate !== '0') ||
                            leg.distance_km !== '',
                    )
                );
            }
            return (
                multiPointPickups.length > 1 ||
                multiPointDrops.length > 1 ||
                multiPointPickups.some(
                    (pickup) =>
                        pickup.station_id !== '' || pickup.weight !== '',
                ) ||
                multiPointDrops.some(
                    (drop) =>
                        drop.station_id !== '' ||
                        drop.allocations.some(
                            (alloc) =>
                                alloc.actual_weight !== '' ||
                                (alloc.freight_rate !== '' &&
                                    alloc.freight_rate !== '0'),
                        ),
                )
            );
        },
        [
            consigneePartyId,
            consignorPartyId,
            ewbs.length,
            fromStationId,
            goods,
            multiPointDrops,
            multiPointPickups,
            roundTripLegs,
            toStationId,
        ],
    );

    const performTripTypeSwitch = useCallback(
        (nextType: TripType) => {
            setTripValidationError(null);
            const currentType = ownFleetPlanning.trip_type;
            if (nextType === currentType) {
                return;
            }

            const todayDate = lrDate || todayIsoLocal();

            if (nextType === 'one_way') {
                const sourceLeg =
                    currentType === 'round_trip'
                        ? (roundTripLegs.find((leg) => !leg.is_empty_leg) ??
                          roundTripLegs[0])
                        : null;
                if (sourceLeg) {
                    const goodsRow = {
                        goods_type_id: sourceLeg.goods_type_id,
                        package_type_id: sourceLeg.package_type_id,
                        goods_description: sourceLeg.goods_description,
                        package_count: sourceLeg.package_count,
                        weight_per_unit: sourceLeg.weight_per_unit,
                        actual_weight: sourceLeg.actual_weight,
                        charged_weight: sourceLeg.charged_weight,
                        freight_rate_type: sourceLeg.freight_rate_type,
                        rate_semantics: sourceLeg.rate_semantics ?? 'weight_mt',
                        freight_rate: sourceLeg.freight_rate,
                        goods_value: sourceLeg.goods_value,
                    };
                    setFromStationId(sourceLeg.from_station_id);
                    setToStationId(sourceLeg.to_station_id);
                    setConsignorPartyId(sourceLeg.consignor_party_id);
                    setConsigneePartyId(sourceLeg.consignee_party_id);
                    setGoods([goodsRow]);
                    setRoundTripLegs(
                        createInitialOneWayLegs(todayDate, {
                            fromStationId: sourceLeg.from_station_id,
                            toStationId: sourceLeg.to_station_id,
                            consignorId: sourceLeg.consignor_party_id,
                            consigneeId: sourceLeg.consignee_party_id,
                            goodsRow,
                            ewbNo: sourceLeg.ewaybill_no,
                            ewbExpiry: sourceLeg.ewaybill_expiry,
                        }),
                    );
                } else {
                    setFromStationId('');
                    setToStationId('');
                    setConsignorPartyId('');
                    setConsigneePartyId('');
                    setConsignorParty(null);
                    setConsigneeParty(null);
                    setGoods([emptyGoods()]);
                    setRoundTripLegs(createInitialOneWayLegs(todayDate));
                }
                const freshMp = createInitialMultiPointDraft(todayDate);
                setEwbs([]);
                setMultiPointPickups(freshMp.pickups);
                setMultiPointDrops(freshMp.drops);
            } else if (nextType === 'round_trip') {
                const seeded = createInitialRoundTripLegs(todayDate);
                const oneWayLeg =
                    currentType === 'one_way'
                        ? (roundTripLegs[0] ?? null)
                        : null;
                const fromId = oneWayLeg?.from_station_id || fromStationId;
                const toId = oneWayLeg?.to_station_id || toStationId;
                const legacyGoods = goods[0] ?? emptyGoods();
                const hasOneWayRoute = Boolean(
                    fromId ||
                    toId ||
                    oneWayLeg?.actual_weight ||
                    oneWayLeg?.goods_description?.trim() ||
                    legacyGoods.actual_weight ||
                    legacyGoods.goods_description.trim(),
                );
                if (currentType === 'one_way' && hasOneWayRoute) {
                    seeded[0] = {
                        ...seeded[0],
                        from_station_id: fromId,
                        to_station_id: toId,
                        consignor_party_id:
                            oneWayLeg?.consignor_party_id || consignorPartyId,
                        consignee_party_id:
                            oneWayLeg?.consignee_party_id || consigneePartyId,
                        goods_type_id:
                            oneWayLeg?.goods_type_id ||
                            legacyGoods.goods_type_id,
                        package_type_id:
                            oneWayLeg?.package_type_id ||
                            legacyGoods.package_type_id,
                        goods_description:
                            oneWayLeg?.goods_description ||
                            legacyGoods.goods_description,
                        package_count:
                            oneWayLeg?.package_count ||
                            legacyGoods.package_count,
                        weight_per_unit:
                            oneWayLeg?.weight_per_unit ||
                            legacyGoods.weight_per_unit,
                        actual_weight:
                            oneWayLeg?.actual_weight ||
                            legacyGoods.actual_weight,
                        charged_weight:
                            oneWayLeg?.charged_weight ||
                            legacyGoods.charged_weight,
                        freight_rate_type:
                            oneWayLeg?.freight_rate_type ||
                            legacyGoods.freight_rate_type,
                        rate_semantics:
                            oneWayLeg?.rate_semantics ||
                            legacyGoods.rate_semantics ||
                            'weight_mt',
                        freight_rate:
                            oneWayLeg?.freight_rate || legacyGoods.freight_rate,
                        goods_value:
                            oneWayLeg?.goods_value || legacyGoods.goods_value,
                        ewaybill_no:
                            oneWayLeg?.ewaybill_no || ewbs[0]?.ewb_number || '',
                        ewaybill_expiry:
                            oneWayLeg?.ewaybill_expiry ||
                            ewbs[0]?.valid_until ||
                            '',
                    };
                    if (toId && fromId) {
                        seeded[1] = {
                            ...seeded[1],
                            from_station_id: toId,
                            to_station_id: fromId,
                        };
                    }
                }
                const freshMp = createInitialMultiPointDraft(todayDate);
                setRoundTripLegs(seeded);
                setFromStationId('');
                setToStationId('');
                setConsignorPartyId('');
                setConsigneePartyId('');
                setConsignorParty(null);
                setConsigneeParty(null);
                setGoods([emptyGoods()]);
                setEwbs([]);
                setMultiPointPickups(freshMp.pickups);
                setMultiPointDrops(freshMp.drops);
            } else if (nextType === 'multi_point') {
                const freshMp = createInitialMultiPointDraft(todayDate);
                setMultiPointPickups(freshMp.pickups);
                setMultiPointDrops(freshMp.drops);
                setFromStationId('');
                setToStationId('');
                setConsignorPartyId('');
                setConsigneePartyId('');
                setConsignorParty(null);
                setConsigneeParty(null);
                setGoods([emptyGoods()]);
                setEwbs([]);
                setRoundTripLegs(createInitialOneWayLegs(todayDate));
            }

            setOwnFleetPlanning((current) => ({
                ...current,
                trip_type: nextType,
            }));
            setPendingTripTypeSwitch(null);
        },
        [
            consigneePartyId,
            consignorPartyId,
            ewbs,
            fromStationId,
            goods,
            lrDate,
            ownFleetPlanning.trip_type,
            roundTripLegs,
            toStationId,
        ],
    );

    const handleRequestTripTypeChange = useCallback(
        (nextType: TripType) => {
            if (lorryReceipt?.trip_planning?.trip_locked_reason) {
                return;
            }
            if (nextType === ownFleetPlanning.trip_type) {
                return;
            }
            if (
                hasMeaningfulRouteDataForTripSwitch(ownFleetPlanning.trip_type)
            ) {
                setPendingTripTypeSwitch(nextType);
                return;
            }
            performTripTypeSwitch(nextType);
        },
        [
            hasMeaningfulRouteDataForTripSwitch,
            lorryReceipt?.trip_planning?.trip_locked_reason,
            ownFleetPlanning.trip_type,
            performTripTypeSwitch,
        ],
    );

    const cancelPayeeConfirmation = () => {
        setIntendedPayeeType('');
        setIntendedPayeePartyId('');
        setAgencyPayeeParty(null);
        setConfirmedPayeeKey(null);
        suppressAgencyDefaultRef.current = true;
        setPayeeConfirmOpen(false);
    };

    const openConfirmation = (form: HTMLFormElement) => {
        if (payeeCandidateKey && payeeCandidateKey !== confirmedPayeeKey) {
            setPayeeGateError('Confirm the Pay To Payee before saving.');
            setPayeeConfirmOpen(true);
            return;
        }
        setPayeeGateError(null);
        setConfirmErrors([]);
        setTripValidationError(null);
        const workflow =
            resolvedContext === 'own_fleet' ? 'own_fleet' : 'broker';

        if (workflow === 'own_fleet') {
            if (!billingCustomerId) {
                setTripValidationError('Please select a Billing Customer.');
                return;
            }
            if (!driverPartyId) {
                setTripValidationError('Please select a Driver.');
                return;
            }
            const endDateOnly = ownFleetPlanning.expected_end_at
                .trim()
                .slice(0, 10);
            const startDateOnly = (lrDate || '').trim().slice(0, 10);
            if (startDateOnly && endDateOnly && endDateOnly < startDateOnly) {
                setTripValidationError(
                    'Expected end date cannot precede the Bilty Date.',
                );
                return;
            }
            if (ownFleetPlanning.trip_type === 'one_way') {
                if (roundTripLegs.length === 0) {
                    setTripValidationError(
                        'Add at least one route stop with Source and Stop 1.',
                    );
                    return;
                }
                for (let idx = 0; idx < roundTripLegs.length; idx += 1) {
                    const leg = roundTripLegs[idx];
                    if (!leg.from_station_id || !leg.to_station_id) {
                        setTripValidationError(
                            `Stop ${idx + 1}: select both From and To stations.`,
                        );
                        return;
                    }
                    if (leg.from_station_id === leg.to_station_id) {
                        setTripValidationError(
                            `Stop ${idx + 1}: Destination station must differ from origin station.`,
                        );
                        return;
                    }
                    if (!leg.is_empty_leg) {
                        if (
                            !leg.goods_type_id ||
                            leg.goods_type_id.trim() === ''
                        ) {
                            setTripValidationError(
                                `Stop ${idx + 1}: select a Goods Type.`,
                            );
                            return;
                        }
                        const wt = parseNumeric(leg.actual_weight) ?? 0;
                        const rateVal = parseNumeric(leg.freight_rate) ?? 0;
                        if (wt <= 0) {
                            setTripValidationError(
                                `Stop ${idx + 1}: enter cargo weight (Ton).`,
                            );
                            return;
                        }
                        if (rateVal <= 0) {
                            setTripValidationError(
                                `Stop ${idx + 1}: enter rate or freight amount.`,
                            );
                            return;
                        }
                    }
                }
            }
            if (
                ownFleetPlanning.trip_type === 'round_trip' &&
                roundTripSummary.validationIssues.length > 0
            ) {
                setTripValidationError(roundTripSummary.validationIssues[0]);
                return;
            }
            if (
                ownFleetPlanning.trip_type === 'multi_point' &&
                multiPointBalance.validationIssues.length > 0
            ) {
                setTripValidationError(multiPointBalance.validationIssues[0]);
                return;
            }
        }

        if (workflow === 'broker') {
            const missingGoodsType = goods.findIndex(
                (row) => !row.goods_type_id || row.goods_type_id.trim() === '',
            );
            if (missingGoodsType >= 0) {
                setTripValidationError(
                    `Goods row ${missingGoodsType + 1}: select a Goods Type.`,
                );
                return;
            }
        }

        const data = new FormData(form);
        const selectedOptionLabel = (fieldId: string): string => {
            const element = form.querySelector(
                `#${fieldId}`,
            ) as HTMLSelectElement | null;
            const text = element?.selectedOptions?.[0]?.text?.trim() ?? '';
            if (text === '' || text.toLowerCase().startsWith('select')) {
                return '—';
            }
            return text;
        };
        const formText = (name: string): string => {
            const value = data.get(name);
            return typeof value === 'string' && value.trim() !== ''
                ? value.trim()
                : '—';
        };

        const lrNumberValueEarly = data.get('lr_number');
        const lrDateValueEarly = data.get('lr_date');
        const resolvedBiltyNo =
            (typeof lrNumberValueEarly === 'string'
                ? lrNumberValueEarly.trim()
                : '') || 'Auto';
        const resolvedBiltyDate =
            typeof lrDateValueEarly === 'string' ? lrDateValueEarly : '';

        const customerName =
            formOptions.billingCustomers?.find(
                (option) => option.id === billingCustomerId,
            )?.name ?? selectedOptionLabel('billing_customer_party_id');
        const vehicleLabel =
            selectedVehicle?.registration_number ??
            selectedOptionLabel('vehicle_id');
        const consignorName =
            consignorParty?.name ?? selectedOptionLabel('consignor_party_id');
        const consigneeName =
            consigneeParty?.name ?? selectedOptionLabel('consignee_party_id');
        const payeeTypeLabel =
            intendedPayeeType === 'owner'
                ? 'Truck Owner'
                : intendedPayeeType === 'agency'
                  ? 'Agency'
                  : '—';
        const payeePartyLabel =
            intendedPayeeType === 'owner'
                ? (selectedVehicle?.owner_name ??
                  lorryReceipt?.intended_payee_party_name ??
                  (intendedPayeePartyId !== '' ? intendedPayeePartyId : '—'))
                : intendedPayeeType === 'agency'
                  ? (agencyPayeeParty?.name ??
                    lorryReceipt?.intended_payee_party_name ??
                    '—')
                  : '—';
        const effectiveDriverName = isOwnVehicle
            ? (driverParty?.name ??
              driverOptionsWithSelection.find(
                  (option) => option.id === driverPartyId,
              )?.name ??
              selectedVehicle?.primary_driver_name ??
              '—')
            : (driverParty?.name ??
              driverOptionsWithSelection.find(
                  (option) => option.id === driverPartyId,
              )?.name ??
              '—');
        const loadingStation =
            formText('from_text') !== '—'
                ? formText('from_text')
                : selectedOptionLabel('from_station_id');
        const unloadingStation =
            formText('to_text') !== '—'
                ? formText('to_text')
                : selectedOptionLabel('to_station_id');
        const oneWayOrigin =
            ownFleetPlanning.trip_type === 'one_way'
                ? (stations.find(
                      (station) =>
                          station.id === roundTripLegs[0]?.from_station_id,
                  )?.name ?? '—')
                : loadingStation;
        const oneWayDestination =
            ownFleetPlanning.trip_type === 'one_way'
                ? (stations.find(
                      (station) =>
                          station.id ===
                          roundTripLegs[roundTripLegs.length - 1]
                              ?.to_station_id,
                  )?.name ?? '—')
                : unloadingStation;

        const buildRoundTripLegReviews = (): OwnFleetRoundTripLegReview[] =>
            roundTripLegs.map((leg, idx) => {
                const fromName =
                    stations.find((s) => s.id === leg.from_station_id)?.name ??
                    '—';
                const toName =
                    stations.find((s) => s.id === leg.to_station_id)?.name ??
                    '—';
                const legConsignor =
                    formOptions.consignors.find(
                        (c) => c.id === leg.consignor_party_id,
                    )?.name ?? '—';
                const legConsignee =
                    formOptions.consignees.find(
                        (c) => c.id === leg.consignee_party_id,
                    )?.name ?? '—';
                const goodsName =
                    goodsTypes.find((g) => g.id === leg.goods_type_id)?.name ??
                    leg.goods_description.trim();
                const isReturnLeg =
                    ownFleetPlanning.trip_type === 'round_trip' &&
                    idx === roundTripLegs.length - 1;
                const legCustomerId = roundTripLegBillingCustomerId(
                    leg,
                    isReturnLeg,
                    billingCustomerId,
                );
                const legCustomer =
                    legCustomerId === ''
                        ? '—'
                        : legCustomerId === billingCustomerId
                          ? customerName
                          : leg.billing_customer_name ||
                            (formOptions.billingCustomers?.find(
                                (option) => option.id === legCustomerId,
                            )?.name ??
                                '—');
                const freight = leg.is_empty_leg
                    ? 0
                    : computeFreightPreview({
                          goods_type_id: leg.goods_type_id,
                          package_type_id: leg.package_type_id,
                          goods_description: leg.goods_description,
                          package_count: leg.package_count,
                          weight_per_unit: leg.weight_per_unit,
                          actual_weight: leg.actual_weight,
                          charged_weight: leg.charged_weight,
                          freight_rate_type: leg.freight_rate_type,
                          rate_semantics: leg.rate_semantics,
                          freight_rate: leg.freight_rate,
                          goods_value: leg.goods_value,
                      });
                return {
                    seq: idx + 1,
                    fromStation: fromName,
                    toStation: toName,
                    consignor: legConsignor,
                    consignee: legConsignee,
                    billingCustomer: legCustomer,
                    gstPayableBy: gstPayableByLabel(
                        leg.gst_payable_by_selection || 'automatic',
                        leg.gst_payable_by_party_name,
                        gstPayableByOptions,
                    ),
                    pickupDate: leg.pickup_date,
                    isReturnLeg,
                    isEmptyLeg: leg.is_empty_leg,
                    goodsLabel: goodsName,
                    units: leg.package_count,
                    actualWeightMt: leg.actual_weight || '0',
                    chargedWeightMt: leg.charged_weight || '0',
                    rateType: freightRateTypeLabel(leg.freight_rate_type),
                    rate: mayViewFreight ? leg.freight_rate : null,
                    freight: mayViewFreight ? freight : null,
                    mileageKmPerLtr:
                        leg.expected_mileage_km_per_liter ||
                        ownFleetPlanning.planned_mileage_km_per_liter,
                    distanceKm: leg.distance_km,
                };
            });

        const generatedBiltiesWithGst = () => {
            const allocations = multiPointDrops.flatMap(
                (drop) => drop.allocations,
            );

            return multiPointBalance.generatedBilties.map((bilty, index) => {
                const allocation = allocations[index];

                return {
                    ...bilty,
                    gstPayableBy: gstPayableByLabel(
                        allocation?.gst_payable_by_selection || 'automatic',
                        allocation?.gst_payable_by_party_name,
                        gstPayableByOptions,
                    ),
                };
            });
        };

        if (mode === 'edit' && lorryReceipt) {
            const changes: ChangeReview[] = [];
            const originalDriverLabel =
                lorryReceipt.driver_name ??
                lorryReceipt.trip_planning?.driver_name ??
                '—';
            pushScalarChange(
                changes,
                'Driver',
                originalDriverLabel,
                effectiveDriverName,
                'Bilty Information',
            );
            const originalPayeeType = lorryReceipt.intended_payee_type ?? '';
            const originalPayeeTypeLabel =
                originalPayeeType === 'owner'
                    ? 'Truck Owner'
                    : originalPayeeType === 'agency'
                      ? 'Agency'
                      : '—';
            if (workflow === 'broker') {
                pushScalarChange(
                    changes,
                    'Pay To',
                    originalPayeeTypeLabel,
                    payeeTypeLabel,
                    'Market Vehicle Information',
                );
                pushScalarChange(
                    changes,
                    'Intended Payee',
                    lorryReceipt.intended_payee_party_name ?? '—',
                    payeePartyLabel,
                    'Market Vehicle Information',
                );
            }
            const originalBillingId =
                lorryReceipt.billing_customer_party_id ?? '';
            const originalBillingName =
                formOptions.billingCustomers?.find(
                    (option) => option.id === originalBillingId,
                )?.name ?? '—';
            if (isOwnVehicle || gstPayableByApplicable) {
                const ownFleetGst = isOwnVehicle
                    ? ownFleetPlanning.trip_type === 'multi_point'
                        ? multiPointDrops[0]?.allocations[0]
                        : roundTripLegs.find((leg) => !leg.is_empty_leg)
                    : null;
                pushScalarChange(
                    changes,
                    'GST Payable By',
                    gstPayableByLabel(
                        lorryReceipt.gst_payable_by_selection || 'automatic',
                        lorryReceipt.gst_payable_by_party_name,
                        gstPayableByOptions,
                    ),
                    gstPayableByLabel(
                        ownFleetGst?.gst_payable_by_selection ||
                            gstPayableBySelection,
                        ownFleetGst?.gst_payable_by_party_name ||
                            gstPayableByParty?.name,
                        gstPayableByOptions,
                    ),
                    'GST',
                );
            }
            pushScalarChange(
                changes,
                'Billing Customer',
                originalBillingName,
                customerName,
                'Bilty Information',
            );

            if (
                workflow === 'broker' ||
                ownFleetPlanning.trip_type === 'one_way'
            ) {
                pushScalarChange(
                    changes,
                    'Consignor',
                    formOptions.consignors.find(
                        (option) =>
                            option.id === lorryReceipt.consignor_party_id,
                    )?.name ?? '—',
                    consignorName,
                    'Route Information',
                );
                pushScalarChange(
                    changes,
                    'Consignee',
                    formOptions.consignees.find(
                        (option) =>
                            option.id === lorryReceipt.consignee_party_id,
                    )?.name ?? '—',
                    consigneeName,
                    'Route Information',
                );
                pushScalarChange(
                    changes,
                    'Loading Station',
                    resolveLocationDisplay(
                        lorryReceipt.from_text,
                        lorryReceipt.from_station_id,
                        stations,
                    ),
                    ownFleetPlanning.trip_type === 'one_way'
                        ? oneWayOrigin
                        : loadingStation,
                    'Route Information',
                );
                pushScalarChange(
                    changes,
                    'Unloading Station',
                    resolveLocationDisplay(
                        lorryReceipt.to_text,
                        lorryReceipt.to_station_id,
                        stations,
                    ),
                    ownFleetPlanning.trip_type === 'one_way'
                        ? oneWayDestination
                        : unloadingStation,
                    'Route Information',
                );
            }

            if (isOwnVehicle && lorryReceipt.trip_planning) {
                const origTrip = lorryReceipt.trip_planning;
                pushScalarChange(
                    changes,
                    'Trip Type',
                    TRIP_TYPE_LABEL[origTrip.trip_type ?? 'one_way'],
                    TRIP_TYPE_LABEL[ownFleetPlanning.trip_type],
                    'Trip Planning',
                );
                pushScalarChange(
                    changes,
                    'Trip Start Date',
                    formatDisplayDate(
                        (origTrip.start_at ?? resolvedBiltyDate).slice(0, 10),
                    ),
                    formatDisplayDate(resolvedBiltyDate),
                    'Trip Planning',
                );
                pushScalarChange(
                    changes,
                    'Expected End Date',
                    formatDisplayDate(
                        (origTrip.expected_end_at ?? '').slice(0, 10),
                    ),
                    formatDisplayDate(
                        ownFleetPlanning.expected_end_at.slice(0, 10),
                    ),
                    'Trip Planning',
                );
                pushScalarChange(
                    changes,
                    'Starting Odometer',
                    origTrip.planned_starting_odometer
                        ? `${formatQuantity(origTrip.planned_starting_odometer)} KM`
                        : '—',
                    ownFleetPlanning.planned_starting_odometer
                        ? `${formatQuantity(ownFleetPlanning.planned_starting_odometer)} KM`
                        : '—',
                    'Trip Planning',
                );
                pushScalarChange(
                    changes,
                    'Expected Distance',
                    origTrip.expected_distance
                        ? `${formatQuantity(origTrip.expected_distance)} KM`
                        : '—',
                    ownFleetPlanning.expected_distance
                        ? `${formatQuantity(ownFleetPlanning.expected_distance)} KM`
                        : '—',
                    'Trip Planning',
                );
                if (mayViewFreight) {
                    pushScalarChange(
                        changes,
                        'Diesel Budget',
                        formatAmount(origTrip.diesel_budget),
                        formatAmount(ownFleetPlanning.diesel_budget),
                        'Trip Planning',
                    );
                    pushScalarChange(
                        changes,
                        'Driver Advance',
                        formatAmount(origTrip.planned_driver_advance),
                        formatAmount(ownFleetPlanning.planned_driver_advance),
                        'Trip Planning',
                    );
                }
                pushScalarChange(
                    changes,
                    'Planning Notes',
                    origTrip.planning_notes?.trim() || '—',
                    ownFleetPlanning.planning_notes.trim() || '—',
                    'Trip Planning',
                );
            }

            const originalGoods = mapGoodsFromReceipt(lorryReceipt.goods);
            const originalLeadSummary = computeLrSummary(
                originalGoods,
                lorryReceipt.additional_charges.map((row) => ({
                    description: row.description,
                    amount: row.amount,
                })),
            );
            const originalServerLegs =
                lorryReceipt.trip_planning?.route_legs ?? [];
            const origLegReviews = hydrateRoundTripLegsFromServer(
                originalServerLegs.map((leg) => ({
                    ...leg,
                    from_station_id: leg.from_station_id ?? '',
                    to_station_id: leg.to_station_id ?? '',
                })),
                lorryReceipt.lr_date ?? todayIsoLocal(),
            );
            // A split Round Trip bills its loaded return leg on a sibling Bilty, so compare Trip-level totals.
            const originalRoundTripTotals =
                workflow === 'own_fleet' &&
                ownFleetPlanning.trip_type === 'round_trip' &&
                origLegReviews.length > 0
                    ? summarizeRoundTripLegs(origLegReviews)
                    : null;
            const siblingBilties =
                lorryReceipt.trip_planning?.sibling_bilties ?? [];
            const originalMultiPointTotals =
                workflow === 'own_fleet' &&
                ownFleetPlanning.trip_type === 'multi_point' &&
                siblingBilties.length > 0
                    ? (() => {
                          const totalActual = siblingBilties.reduce(
                              (sum, bilty) =>
                                  sum +
                                  (parseNumeric(kgToMt(bilty.actual_weight)) ??
                                      0),
                              0,
                          );
                          const totalCharged = siblingBilties.reduce(
                              (sum, bilty) =>
                                  sum +
                                  (parseNumeric(kgToMt(bilty.charged_weight)) ??
                                      0),
                              0,
                          );
                          const totalFreight = siblingBilties.reduce(
                              (sum, bilty) =>
                                  sum +
                                  (parseNumeric(bilty.freight_total) ?? 0),
                              0,
                          );
                          const totalAdditional =
                              parseNumeric(
                                  originalLeadSummary.totalAdditional,
                              ) ?? 0;

                          return {
                              totalActual: formatFixed(totalActual, 3),
                              totalCharged: formatFixed(totalCharged, 3),
                              totalFreight: formatFixed(totalFreight, 2),
                              totalAdditional:
                                  originalLeadSummary.totalAdditional,
                              totalAmount: formatFixed(
                                  totalFreight + totalAdditional,
                                  2,
                              ),
                          };
                      })()
                    : null;
            const originalSummary = originalRoundTripTotals
                ? {
                      totalActual: originalRoundTripTotals.totalActualMt,
                      totalCharged: originalRoundTripTotals.totalChargedMt,
                      totalFreight: originalRoundTripTotals.totalFreight,
                      totalAdditional: originalLeadSummary.totalAdditional,
                      totalAmount:
                          originalRoundTripTotals.totalFreight +
                          (parseNumeric(originalLeadSummary.totalAdditional) ??
                              0),
                  }
                : (originalMultiPointTotals ?? originalLeadSummary);

            if (
                workflow === 'own_fleet' &&
                ownFleetPlanning.trip_type === 'round_trip'
            ) {
                const nextLegs = buildRoundTripLegReviews();
                const maxLegs = Math.max(
                    origLegReviews.length,
                    nextLegs.length,
                );
                for (let i = 0; i < maxLegs; i += 1) {
                    const prev = origLegReviews[i];
                    const next = nextLegs[i];
                    const prevText = prev
                        ? `${stations.find((s) => s.id === prev.from_station_id)?.name ?? '—'} → ${stations.find((s) => s.id === prev.to_station_id)?.name ?? '—'} (${prev.is_empty_leg ? 'Empty' : formatWeightMt(prev.charged_weight)})`
                        : '—';
                    const nextText = next
                        ? `${next.fromStation} → ${next.toStation} (${next.isEmptyLeg ? 'Empty' : `${formatWeightMt(next.chargedWeightMt)} MT`}${mayViewFreight && !next.isEmptyLeg ? `, ${formatAmount(next.freight)}` : ''})`
                        : '—';
                    pushScalarChange(
                        changes,
                        `Leg ${i + 1}`,
                        prevText,
                        nextText,
                        'Round Trip Route',
                    );
                }
                for (let i = 0; i < maxLegs; i += 1) {
                    const prev = origLegReviews[i];
                    const next = nextLegs[i];
                    const prevCustomer =
                        prev && !prev.is_empty_leg
                            ? (prev.billing_customer_name ??
                              customerName ??
                              '—')
                            : 'Empty segment';
                    const nextCustomer =
                        next && !next.isEmptyLeg
                            ? next.billingCustomer
                            : 'Empty segment';
                    pushScalarChange(
                        changes,
                        `Segment ${i + 1} Billing Customer`,
                        prevCustomer,
                        nextCustomer,
                        'Round Trip Route',
                    );
                }
            } else if (
                workflow === 'own_fleet' &&
                ownFleetPlanning.trip_type === 'multi_point'
            ) {
                const origPickupCount =
                    lorryReceipt.trip_planning?.multi_point_pickups?.length ??
                    0;
                const origDropCount =
                    lorryReceipt.trip_planning?.multi_point_drops?.length ?? 0;
                const origBiltyCount =
                    lorryReceipt.trip_planning?.sibling_bilties?.length ??
                    multiPointBalance.generatedBilties.length;
                pushScalarChange(
                    changes,
                    'Pickups / Deliveries',
                    `${origPickupCount} pickups · ${origDropCount} drops`,
                    `${multiPointPickups.length} pickups · ${multiPointDrops.length} drops`,
                    'Multi-Point Allocation',
                );
                pushScalarChange(
                    changes,
                    'Generated Bilties',
                    `${origBiltyCount} Bilties`,
                    `${multiPointBalance.generatedBilties.length} Bilties`,
                    'Multi-Point Allocation',
                );
                pushScalarChange(
                    changes,
                    'Route Summary',
                    lorryReceipt.trip_planning?.sibling_bilties
                        ?.map((bilty) => {
                            const codes = [
                                bilty.trip_pickup_code,
                                bilty.trip_drop_code,
                            ]
                                .filter((code) => Boolean(code))
                                .join('→');
                            const stations = [
                                bilty.from_station_name,
                                bilty.to_station_name,
                            ]
                                .filter((name) => Boolean(name))
                                .join(' → ');
                            const route = [codes, stations]
                                .filter((part) => part !== '')
                                .join(': ');
                            const weight = formatKgAsMt(bilty.charged_weight);

                            if (route === '') {
                                return bilty.lr_number;
                            }

                            return weight === '—'
                                ? route
                                : `${route} (${weight})`;
                        })
                        .join('; ') || '—',
                    multiPointBalance.generatedBilties
                        .map(
                            (b) =>
                                `${b.pickupCode}→${b.dropCode}: ${b.fromStationName} → ${b.toStationName} (${formatWeightMt(b.chargedWeightMt)})`,
                        )
                        .join('; '),
                    'Multi-Point Allocation',
                );
            } else {
                const goodsTypeOptions = goodsTypes;
                const packageTypeOptions = packageTypes;
                const maxGoodsRows = Math.max(
                    originalGoods.length,
                    goods.length,
                );
                for (let index = 0; index < maxGoodsRows; index += 1) {
                    const originalRow = originalGoods[index];
                    const proposedRow = goods[index];
                    const label = `Goods ${index + 1}`;
                    if (originalRow && !proposedRow) {
                        changes.push({
                            label,
                            previous: formatGoodsRowReview(
                                originalRow,
                                index,
                                goodsTypeOptions,
                                packageTypeOptions,
                                mayViewFreight,
                            ),
                            next: '—',
                            changeType: 'removed',
                            group: 'Goods and Freight',
                        });
                        continue;
                    }
                    if (!originalRow && proposedRow) {
                        changes.push({
                            label,
                            previous: '—',
                            next: formatGoodsRowReview(
                                proposedRow,
                                index,
                                goodsTypeOptions,
                                packageTypeOptions,
                                mayViewFreight,
                            ),
                            changeType: 'added',
                            group: 'Goods and Freight',
                        });
                        continue;
                    }
                    if (originalRow && proposedRow) {
                        const previous = formatGoodsRowReview(
                            originalRow,
                            index,
                            goodsTypeOptions,
                            packageTypeOptions,
                            mayViewFreight,
                        );
                        const next = formatGoodsRowReview(
                            proposedRow,
                            index,
                            goodsTypeOptions,
                            packageTypeOptions,
                            mayViewFreight,
                        );
                        if (previous !== next) {
                            changes.push({
                                label,
                                previous,
                                next,
                                changeType: 'modified',
                                group: 'Goods and Freight',
                            });
                        }
                    }
                }
            }

            const originalEwbs: EwbRow[] = lorryReceipt.eway_bills.map(
                (row) => ({
                    ewb_number: row.ewb_number,
                    ewb_date: row.ewb_date ?? '',
                    valid_until: row.valid_until ?? '',
                }),
            );
            if (
                workflow === 'broker' ||
                ownFleetPlanning.trip_type === 'one_way'
            ) {
                pushScalarChange(
                    changes,
                    'E-Way Bills',
                    formatEwbReview(originalEwbs),
                    formatEwbReview(ewbs),
                    'Additional Information',
                );
            }

            const originalCharges: ChargeRow[] =
                lorryReceipt.additional_charges.map((row) => ({
                    description: row.description,
                    amount: row.amount,
                }));
            pushScalarChange(
                changes,
                'Additional Charges',
                formatChargesReview(originalCharges),
                formatChargesReview(charges),
                'Additional Information',
            );

            const targetActual =
                workflow === 'own_fleet'
                    ? activeOwnFleetSummary.totalActualMt
                    : summary.totalActual;
            const targetCharged =
                workflow === 'own_fleet'
                    ? activeOwnFleetSummary.totalChargedMt
                    : summary.totalCharged;
            const targetFreight =
                workflow === 'own_fleet'
                    ? activeOwnFleetSummary.totalCustomerFreight
                    : summary.totalFreight;
            const targetAdditional =
                workflow === 'own_fleet'
                    ? activeOwnFleetSummary.totalAdditionalCharges
                    : summary.totalAdditional;
            const targetTotal =
                workflow === 'own_fleet'
                    ? activeOwnFleetSummary.totalCustomerRevenue
                    : summary.totalAmount;

            pushScalarChange(
                changes,
                'Total Actual Weight',
                formatWeightMt(originalSummary.totalActual),
                formatWeightMt(targetActual),
                'Goods and Freight',
            );
            pushScalarChange(
                changes,
                'Total Charged Weight',
                formatWeightMt(originalSummary.totalCharged),
                formatWeightMt(targetCharged),
                'Goods and Freight',
            );
            if (mayViewFreight) {
                pushScalarChange(
                    changes,
                    'Freight',
                    formatAmount(originalSummary.totalFreight),
                    formatAmount(targetFreight),
                    'Goods and Freight',
                );
                pushScalarChange(
                    changes,
                    'Additional Charges',
                    formatAmount(originalSummary.totalAdditional),
                    formatAmount(targetAdditional),
                    'Goods and Freight',
                );
                pushScalarChange(
                    changes,
                    'Final Amount',
                    formatAmount(originalSummary.totalAmount),
                    formatAmount(targetTotal),
                    'Goods and Freight',
                );
            }

            if (workflow === 'own_fleet') {
                const routeSummaryLabel =
                    ownFleetPlanning.trip_type === 'round_trip'
                        ? roundTripLegs
                              .map(
                                  (leg) =>
                                      stations.find(
                                          (s) => s.id === leg.from_station_id,
                                      )?.name ?? '?',
                              )
                              .concat(
                                  stations.find(
                                      (s) =>
                                          s.id ===
                                          roundTripLegs[
                                              roundTripLegs.length - 1
                                          ]?.to_station_id,
                                  )?.name ?? '?',
                              )
                              .join(' → ')
                        : ownFleetPlanning.trip_type === 'multi_point'
                          ? `${multiPointPickups.length} Pickups → ${multiPointDrops.length} Drops`
                          : `${oneWayOrigin} → ${oneWayDestination}`;
                setOwnFleetConfirmReview({
                    mode: 'edit',
                    tripType: ownFleetPlanning.trip_type,
                    tripTypeLabel: TRIP_TYPE_LABEL[ownFleetPlanning.trip_type],
                    biltyNumber: lorryReceipt.lr_number ?? '—',
                    biltyDate: lrDate,
                    customer: customerName,
                    vehicle: vehicleLabel,
                    vehicleCapacityMt: selectedVehicle?.capacity_mt
                        ? formatFixed(
                              parseNumeric(selectedVehicle.capacity_mt) ?? 0,
                              2,
                          )
                        : '',
                    driver: effectiveDriverName,
                    routeLabel: routeSummaryLabel,
                    generatedBiltiesCount:
                        multiPointBalance.generatedBilties.length,
                    roundTripLegsCount: roundTripLegs.length,
                    roundTripLegs: buildRoundTripLegReviews(),
                    generatedBilties: generatedBiltiesWithGst(),
                    planning: {
                        tripType: ownFleetPlanning.trip_type,
                        tripTypeLabel:
                            TRIP_TYPE_LABEL[ownFleetPlanning.trip_type],
                        assignedDriver:
                            selectedVehicle?.primary_driver_name?.trim() ||
                            effectiveDriverName,
                        substituteDriver:
                            useSubstituteDriver &&
                            substituteDriverPartyId !== ''
                                ? effectiveDriverName
                                : null,
                        startAt: formatDisplayDate(resolvedBiltyDate),
                        expectedEndAt: formatDisplayDate(
                            ownFleetPlanning.expected_end_at.slice(0, 10),
                        ),
                        startingOdometerKm:
                            ownFleetPlanning.planned_starting_odometer,
                        endingOdometerKm: ownFleetPlanning.ending_odometer,
                        referenceBy:
                            referenceByParty?.name ||
                            referenceBy.trim() ||
                            (referenceByPartyId !== '' &&
                            referenceByPartyId ===
                                (lorryReceipt.reference_by_party_id ?? '')
                                ? (lorryReceipt.reference_by_party_name ?? '')
                                : ''),
                        expectedDistanceKm: String(
                            routeDerivedDistanceKm ??
                                (ownFleetPlanning.expected_distance || '0'),
                        ),
                        fuelLitres: ownFleetPlanning.planned_diesel_liters,
                        mileageKmPerLtr:
                            ownFleetPlanning.planned_mileage_km_per_liter,
                        dieselBudget: mayViewFreight
                            ? ownFleetPlanning.diesel_budget || null
                            : null,
                        driverAdvance: mayViewFreight
                            ? ownFleetPlanning.planned_driver_advance || null
                            : null,
                        notes: ownFleetPlanning.planning_notes,
                    },
                    totals: {
                        actualWeightMt: targetActual,
                        chargedWeightMt: targetCharged,
                        freight: mayViewFreight ? targetFreight : null,
                        dieselBudget: mayViewFreight
                            ? ownFleetPlanning.diesel_budget || '0'
                            : null,
                        driverAdvance: mayViewFreight
                            ? ownFleetPlanning.planned_driver_advance || '0'
                            : null,
                    },
                    changes,
                });
                setConfirmOpen(true);
                return;
            }

            setBiltyReview({
                mode: 'edit',
                workflow: workflow,
                biltyNumber: lorryReceipt.lr_number ?? '—',
                biltyDate: lrDate,
                customer: customerName,
                vehicle: vehicleLabel,
                changes,
            });
            setConfirmOpen(true);
            return;
        }

        const substituteDriverLabel =
            useSubstituteDriver && substituteDriverPartyId !== ''
                ? effectiveDriverName
                : null;

        const goodsReview: BiltyGoodsReview[] = goods.map((row, index) => ({
            goodsType:
                goodsTypes.find((option) => option.id === row.goods_type_id)
                    ?.name ?? `Row ${index + 1}`,
            description: row.goods_description.trim(),
            units: row.package_count,
            actualWeightMt: row.actual_weight,
            chargedWeightMt: row.charged_weight,
            rateType: freightRateTypeLabel(row.freight_rate_type || ''),
            rate: mayViewFreight ? row.freight_rate : null,
            freight: mayViewFreight ? computeFreightPreview(row) : null,
        }));

        const additional: { label: string; value: string }[] = [];
        if (externalGrNumber.trim() !== '') {
            additional.push({
                label: 'GR Number',
                value: externalGrNumber.trim(),
            });
        }
        if (clientInvoiceNumber.trim() !== '') {
            additional.push({
                label: 'Material Invoice Number',
                value: clientInvoiceNumber.trim(),
            });
        }
        if (clientReferenceNumber.trim() !== '') {
            additional.push({
                label: 'Client Reference Number',
                value: clientReferenceNumber.trim(),
            });
        }
        if (lcNumber.trim() !== '') {
            additional.push({
                label: 'LC Number',
                value: lcNumber.trim(),
            });
        }
        if (lcDate.trim() !== '') {
            additional.push({
                label: 'LC Date',
                value: formatDisplayDate(lcDate.trim()),
            });
        }
        if (sealNumber.trim() !== '') {
            additional.push({
                label: 'Seal Number',
                value: sealNumber.trim(),
            });
        }
        if (ewbs.length > 0 && ownFleetPlanning.trip_type === 'one_way') {
            additional.push({
                label: 'E-Way Bill',
                value: formatEwbReview(ewbs),
            });
        }
        if (isOwnVehicle || gstPayableByApplicable) {
            const ownFleetGst = isOwnVehicle
                ? ownFleetPlanning.trip_type === 'multi_point'
                    ? multiPointDrops[0]?.allocations[0]
                    : roundTripLegs.find((leg) => !leg.is_empty_leg)
                : null;
            additional.push({
                label: 'GST Payable By',
                value: gstPayableByLabel(
                    ownFleetGst?.gst_payable_by_selection ||
                        gstPayableBySelection,
                    ownFleetGst?.gst_payable_by_party_name ||
                        gstPayableByParty?.name,
                    gstPayableByOptions,
                ),
            });
        }
        if (mayViewFreight && charges.length > 0) {
            additional.push({
                label: 'Additional Charge Lines',
                value: formatChargesReview(charges),
            });
        }
        const goodsValue = declaredGoodsValue.trim() || summary.totalGoodsValue;
        if (goodsValue !== '' && goodsValue !== '0' && goodsValue !== '0.00') {
            additional.push({
                label: 'Goods Value',
                value: formatAmount(goodsValue),
            });
        }
        const notes = data.get('remarks');
        if (typeof notes === 'string' && notes.trim() !== '') {
            additional.push({ label: 'Notes', value: notes.trim() });
        }

        if (workflow === 'own_fleet') {
            const roundTripLegReviews = buildRoundTripLegReviews();
            setOwnFleetConfirmReview({
                mode: 'create',
                tripType: ownFleetPlanning.trip_type,
                biltyNumber: resolvedBiltyNo,
                biltyDate: resolvedBiltyDate,
                customer: customerName,
                vehicle: vehicleLabel,
                vehicleCapacityMt: selectedVehicle?.capacity_mt
                    ? formatFixed(
                          parseNumeric(selectedVehicle.capacity_mt) ?? 0,
                          2,
                      )
                    : '',
                driver: effectiveDriverName,
                from:
                    ownFleetPlanning.trip_type === 'one_way'
                        ? oneWayOrigin
                        : loadingStation,
                to:
                    ownFleetPlanning.trip_type === 'one_way'
                        ? oneWayDestination
                        : unloadingStation,
                consignor: consignorName,
                consignee: consigneeName,
                goods:
                    ownFleetPlanning.trip_type === 'one_way'
                        ? roundTripLegReviews
                              .filter((leg) => !leg.isEmptyLeg)
                              .map((leg) => ({
                                  goodsType: leg.goodsLabel || 'Goods',
                                  description:
                                      roundTripLegs[
                                          leg.seq - 1
                                      ]?.goods_description.trim() ?? '',
                                  units:
                                      roundTripLegs[leg.seq - 1]
                                          ?.package_count ?? '',
                                  actualWeightMt: leg.actualWeightMt,
                                  chargedWeightMt: leg.chargedWeightMt,
                                  rateType: leg.rateType,
                                  rate: leg.rate,
                                  freight: leg.freight,
                              }))
                        : goodsReview,
                roundTripLegs: roundTripLegReviews,
                roundTripClosedLoop: roundTripSummary.isClosedLoop,
                multiPointPickupsSummary: multiPointPickups.map((p, idx) => ({
                    code: `P${String(idx + 1).padStart(3, '0')}`,
                    station:
                        stations.find((s) => s.id === p.station_id)?.name ??
                        '—',
                    weightMt: p.weight || '0',
                    pickupDate: p.pickup_date,
                })),
                multiPointDropsSummary: multiPointDrops.map((d, idx) => ({
                    code: `D${String(idx + 1).padStart(3, '0')}`,
                    station:
                        stations.find((s) => s.id === d.station_id)?.name ??
                        '—',
                    weightMt: formatFixed(
                        d.allocations.reduce(
                            (sum, a) =>
                                sum + (parseNumeric(a.actual_weight) ?? 0),
                            0,
                        ),
                        3,
                    ),
                })),
                generatedBilties: generatedBiltiesWithGst(),
                totals: {
                    actualWeightMt: activeOwnFleetSummary.totalActualMt,
                    chargedWeightMt: activeOwnFleetSummary.totalChargedMt,
                    units: summary.totalUnits,
                    freight: mayViewFreight
                        ? activeOwnFleetSummary.totalCustomerFreight
                        : null,
                    additional: mayViewFreight
                        ? activeOwnFleetSummary.totalAdditionalCharges
                        : null,
                    total: mayViewFreight
                        ? activeOwnFleetSummary.totalCustomerRevenue
                        : null,
                },
                planning: {
                    tripType: ownFleetPlanning.trip_type,
                    tripTypeLabel: TRIP_TYPE_LABEL[ownFleetPlanning.trip_type],
                    assignedDriver:
                        selectedVehicle?.primary_driver_name?.trim() ||
                        effectiveDriverName,
                    substituteDriver: substituteDriverLabel,
                    startAt: formatDisplayDate(resolvedBiltyDate),
                    expectedEndAt: formatDisplayDate(
                        ownFleetPlanning.expected_end_at.slice(0, 10),
                    ),
                    startingOdometerKm:
                        ownFleetPlanning.planned_starting_odometer,
                    endingOdometerKm: ownFleetPlanning.ending_odometer,
                    referenceBy: referenceByParty?.name || referenceBy.trim(),
                    expectedDistanceKm: String(
                        routeDerivedDistanceKm ??
                            (ownFleetPlanning.expected_distance || '0'),
                    ),
                    fuelLitres: ownFleetPlanning.planned_diesel_liters,
                    mileageKmPerLtr:
                        ownFleetPlanning.planned_mileage_km_per_liter,
                    dieselBudget: mayViewFreight
                        ? ownFleetPlanning.diesel_budget || null
                        : null,
                    driverAdvance: mayViewFreight
                        ? ownFleetPlanning.planned_driver_advance || null
                        : null,
                    notes: ownFleetPlanning.planning_notes,
                },
                additional,
            });
            setConfirmOpen(true);
            return;
        }

        setBiltyReview({
            mode: 'create',
            workflow: workflow,
            biltyNumber: resolvedBiltyNo,
            biltyDate: resolvedBiltyDate,
            customer: customerName,
            referenceBy: referenceByParty?.name || referenceBy.trim(),
            vehicle: vehicleLabel,
            driver: effectiveDriverName,
            consignor: consignorName,
            consignee: consigneeName,
            from: loadingStation,
            to: unloadingStation,
            goods: goodsReview,
            totals: {
                actualWeightMt: summary.totalActual,
                chargedWeightMt: summary.totalCharged,
                units: summary.totalUnits,
                freight: mayViewFreight ? summary.totalFreight : null,
                additional: mayViewFreight ? summary.totalAdditional : null,
                total: mayViewFreight ? summary.totalAmount : null,
            },
            additional,
            payee:
                selectedVehicle?.ownership === 'market' && showPayTo
                    ? {
                          truckOwner: selectedVehicle.owner_name ?? '—',
                          payTo: payeeTypeLabel,
                          payee: payeePartyLabel,
                      }
                    : null,
            tripPlanning: null,
        });
        setConfirmOpen(true);
    };

    const handleBeforeSubmit = (): boolean => {
        if (!submitAllowed.current) {
            const form = document.getElementById('lorry-receipt-form');
            if (form instanceof HTMLFormElement) {
                openConfirmation(form);
            }
            return false;
        }
        submitAllowed.current = false;
        return true;
    };

    const submitAfterConfirm = (continuation: 'none' | 'hire' | 'trip') => {
        redirectToHire.current = continuation === 'hire';
        redirectToTrip.current = continuation === 'trip';
        submitAllowed.current = true;
        setConfirmErrors([]);
        window.setTimeout(() => {
            const form = document.getElementById(
                'lorry-receipt-form',
            ) as HTMLFormElement | null;
            const hireInput = form?.querySelector(
                '#redirect_to_hire',
            ) as HTMLInputElement | null;
            if (hireInput) {
                hireInput.value = continuation === 'hire' ? '1' : '0';
            }
            const tripInput = form?.querySelector(
                '#redirect_to_trip',
            ) as HTMLInputElement | null;
            if (tripInput) {
                tripInput.value = continuation === 'trip' ? '1' : '0';
            }
            form?.requestSubmit();
        }, 0);
    };

    const handleConfirm = () => {
        submitAfterConfirm('none');
    };

    const handleConfirmAndCreateHire = () => {
        submitAfterConfirm('hire');
    };

    const handleConfirmAndCreateTrip = () => {
        submitAfterConfirm('trip');
    };

    const handleSaveClick = (
        event: React.MouseEvent<HTMLButtonElement>,
    ): void => {
        if (submitAllowed.current) {
            return;
        }
        event.preventDefault();
        const form = document.getElementById(
            'lorry-receipt-form',
        ) as HTMLFormElement | null;
        if (
            form !== null &&
            resolvedContext !== 'own_fleet' &&
            !form.reportValidity()
        ) {
            return;
        }
        if (form !== null) {
            openConfirmation(form);
        }
    };

    const goodsStep = isOwnVehicle ? 4 : 3;
    const optionalStep = isOwnVehicle
        ? ownFleetPlanning.trip_type === 'one_way'
            ? 5
            : 4
        : 4;

    return (
        <>
            <Head title={title} />
            <LrfPage
                className={isOwnVehicle ? 'lrf-page--ownfleet' : undefined}
                title={title}
                backHref={urls.show ?? urls.index}
                actions={
                    urls.parties_store || urls.parties_create ? (
                        <button
                            type="button"
                            className="text-xs font-medium text-[#2D8CFF] hover:underline"
                            onClick={() => {
                                if (urls.parties_store) {
                                    setHeaderQuickCreate('customer');
                                    return;
                                }
                                if (urls.parties_create) {
                                    window.open(
                                        urls.parties_create,
                                        '_blank',
                                        'noopener,noreferrer',
                                    );
                                }
                            }}
                        >
                            + Add Customer
                        </button>
                    ) : undefined
                }
            >
                <datalist id="stations-list">
                    {stations.map((station) => (
                        <option key={station.id} value={station.name} />
                    ))}
                </datalist>

                <Form
                    id="lorry-receipt-form"
                    action={action}
                    method={method}
                    className={
                        isOwnVehicle ? 'w-full space-y-2.5' : 'w-full space-y-3'
                    }
                    onBefore={handleBeforeSubmit}
                    onSuccess={() => {
                        draft.markSubmittedSuccessfully();
                        setConfirmOpen(false);
                    }}
                    onError={(errors) =>
                        setConfirmErrors([
                            ...new Set(
                                Object.entries(errors)
                                    .filter(
                                        ([key]) =>
                                            key !==
                                                'vehicle_conflict_bilty_url' &&
                                            key !== 'vehicle_conflict_trip_url',
                                    )
                                    .map(([, message]) => message),
                            ),
                        ])
                    }
                >
                    {({ errors, processing }) => (
                        <>
                            <FormProcessingBridge
                                processing={processing}
                                onChange={setFormProcessing}
                            />
                            <input
                                type="hidden"
                                name="form_mode"
                                value="truck"
                            />
                            <input
                                type="hidden"
                                id="redirect_to_hire"
                                name="redirect_to_hire"
                                value={redirectToHire.current ? '1' : '0'}
                            />
                            <input
                                type="hidden"
                                id="redirect_to_trip"
                                name="redirect_to_trip"
                                value={redirectToTrip.current ? '1' : '0'}
                            />
                            {resolvedContext ? (
                                <input
                                    type="hidden"
                                    name="workflow_context"
                                    value={resolvedContext}
                                />
                            ) : null}

                            <LrfSection
                                step={1}
                                title="Receipt Details"
                                tone="receipt"
                            >
                                <div className="lrf-receipt-grid">
                                    <LrfReceiptCard title="Document">
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            {mode === 'create' ? (
                                                <div className="space-y-1.5">
                                                    <Label htmlFor="lr_number">
                                                        Bilty Number
                                                    </Label>
                                                    <Input
                                                        id="lr_number"
                                                        name="lr_number"
                                                        className="h-9"
                                                        value={lrNumber}
                                                        onChange={(e) =>
                                                            setLrNumber(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder={
                                                            suggestedLrNumber
                                                                ? `Suggested ${suggestedLrNumber}`
                                                                : 'Auto-generated if left blank'
                                                        }
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.lr_number
                                                        }
                                                    />
                                                </div>
                                            ) : (
                                                <div className="space-y-1.5">
                                                    <Label htmlFor="lr_number_display">
                                                        Bilty Number
                                                    </Label>
                                                    <Input
                                                        id="lr_number_display"
                                                        className="h-9"
                                                        value={
                                                            lorryReceipt?.lr_number ??
                                                            ''
                                                        }
                                                        disabled
                                                        readOnly
                                                    />
                                                </div>
                                            )}
                                            <div className="space-y-1.5">
                                                <Label htmlFor="lr_date">
                                                    Bilty Date
                                                </Label>
                                                <Input
                                                    id="lr_date"
                                                    name="lr_date"
                                                    type="date"
                                                    className={dateFieldClass}
                                                    value={lrDate}
                                                    onChange={(e) => {
                                                        const next =
                                                            e.target.value;
                                                        setLrDate(next);
                                                        if (
                                                            isOwnVehicle &&
                                                            mode === 'create' &&
                                                            next !== ''
                                                        ) {
                                                            setOwnFleetPlanning(
                                                                (current) => ({
                                                                    ...current,
                                                                    start_at: `${next}T00:00`,
                                                                }),
                                                            );
                                                        }
                                                    }}
                                                />
                                                <InputError
                                                    message={errors.lr_date}
                                                />
                                            </div>
                                        </div>
                                        {/* One child: the card's subgrid has exactly three rows. */}
                                        <div
                                            className={cn(
                                                'grid min-w-0 items-start gap-3',
                                                !isOwnVehicle &&
                                                    gstPayableByApplicable &&
                                                    'sm:grid-cols-2',
                                            )}
                                        >
                                            <SearchablePartySelect
                                                id="billing_customer_party_id"
                                                name="billing_customer_party_id"
                                                label="Billing Customer"
                                                required
                                                options={
                                                    formOptions.billingCustomers ??
                                                    []
                                                }
                                                searchUrl={urls.parties_options}
                                                role="customer"
                                                createStoreUrl={
                                                    urls.parties_store
                                                }
                                                createHref={urls.parties_create}
                                                createLabel="Add"
                                                createRole="customer"
                                                value={billingCustomerId}
                                                onValueChange={
                                                    setBillingCustomerId
                                                }
                                                emptyMessage="No eligible Customers in this branch."
                                                error={
                                                    errors.billing_customer_party_id
                                                }
                                            />
                                            {isOwnVehicle ? null : (
                                                <GstPayableByFields
                                                    alignWithCombobox
                                                    applicable={
                                                        gstPayableByApplicable
                                                    }
                                                    options={
                                                        gstPayableByOptions
                                                    }
                                                    selection={
                                                        gstPayableBySelection
                                                    }
                                                    partyId={
                                                        gstPayableByPartyId
                                                    }
                                                    searchUrl={
                                                        urls.parties_options
                                                    }
                                                    errors={errors}
                                                    onSelectionChange={(
                                                        next,
                                                    ) => {
                                                        setGstPayableBySelection(
                                                            next,
                                                        );
                                                        if (next !== 'other') {
                                                            setGstPayableByPartyId(
                                                                '',
                                                            );
                                                            setGstPayableByParty(
                                                                null,
                                                            );
                                                        }
                                                    }}
                                                    onPartyChange={
                                                        setGstPayableByPartyId
                                                    }
                                                    onPartySelected={
                                                        setGstPayableByParty
                                                    }
                                                />
                                            )}
                                        </div>
                                    </LrfReceiptCard>

                                    {showVehicle ? (
                                        <LrfReceiptCard
                                            title={
                                                isOwnVehicle
                                                    ? 'Vehicle & Driver'
                                                    : 'Vehicle & Payee'
                                            }
                                            vehicle
                                        >
                                            <div className="lrf-receipt-card__row grid items-start gap-3 sm:grid-cols-2">
                                                <div className="space-y-1.5">
                                                    <SearchableVehicleSelect
                                                        id="vehicle_id"
                                                        name="vehicle_id"
                                                        label="Truck"
                                                        options={
                                                            vehicleOptionsWithSelection
                                                        }
                                                        searchUrl={
                                                            urls.vehicles_options
                                                        }
                                                        ownership={
                                                            allowedOwnershipValues.length >
                                                            0
                                                                ? allowedOwnershipValues
                                                                : undefined
                                                        }
                                                        value={vehicleId}
                                                        onValueChange={
                                                            handleVehicleSelectChange
                                                        }
                                                        required={
                                                            mode === 'create'
                                                        }
                                                        disabled={
                                                            mode === 'edit'
                                                        }
                                                        createStoreUrl={
                                                            urls.vehicles_store
                                                        }
                                                        createHref={
                                                            urls.vehicles_create
                                                        }
                                                        createLabel="Add"
                                                        partiesOptionsUrl={
                                                            urls.parties_options
                                                        }
                                                        partiesStoreUrl={
                                                            urls.parties_store
                                                        }
                                                        vehicleCatalogues={
                                                            normalizedVehicleCatalogues
                                                        }
                                                        defaultOwnership={
                                                            defaultQuickVehicleOwnership
                                                        }
                                                        allowOwnQuickCreate={
                                                            allowOwnQuickCreate
                                                        }
                                                        allowMarketQuickCreate={
                                                            allowMarketQuickCreate
                                                        }
                                                        emptyMessage="No eligible vehicles in this branch."
                                                        error={
                                                            errors.vehicle_id
                                                        }
                                                    />
                                                    {errors.vehicle_conflict_bilty_url ||
                                                    errors.vehicle_conflict_trip_url ? (
                                                        <div className="flex flex-wrap gap-2">
                                                            {errors.vehicle_conflict_bilty_url ? (
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    asChild
                                                                >
                                                                    <Link
                                                                        href={
                                                                            errors.vehicle_conflict_bilty_url
                                                                        }
                                                                    >
                                                                        View
                                                                        Bilty
                                                                    </Link>
                                                                </Button>
                                                            ) : null}
                                                            {errors.vehicle_conflict_trip_url ? (
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    asChild
                                                                >
                                                                    <Link
                                                                        href={
                                                                            errors.vehicle_conflict_trip_url
                                                                        }
                                                                    >
                                                                        View
                                                                        Trip
                                                                    </Link>
                                                                </Button>
                                                            ) : null}
                                                        </div>
                                                    ) : null}
                                                    {ownershipBadge ? (
                                                        <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                                                            <span>
                                                                {selectedVehicle?.capacity_mt
                                                                    ? `Capacity: ${selectedVehicle.capacity_mt} MT`
                                                                    : ''}
                                                            </span>
                                                            {ownershipBadge}
                                                        </div>
                                                    ) : null}
                                                </div>

                                                {isOwnVehicle ? (
                                                    <OwnFleetDriverField
                                                        selectedVehicle={
                                                            selectedVehicle
                                                        }
                                                        driverOptions={
                                                            driverOptionsWithSelection
                                                        }
                                                        driverPartyId={
                                                            driverPartyId
                                                        }
                                                        driverParty={
                                                            driverParty
                                                        }
                                                        onDriverChange={
                                                            handleOwnFleetDriverChange
                                                        }
                                                        tripStartDate={
                                                            ownFleetPlanning.start_at
                                                        }
                                                        partiesOptionsUrl={
                                                            urls.parties_options
                                                        }
                                                        partiesStoreUrl={
                                                            urls.parties_store
                                                        }
                                                        errors={errors}
                                                    />
                                                ) : showPayTo ? (
                                                    <div className="space-y-2">
                                                        <div className="flex min-h-5 items-center">
                                                            <Label>
                                                                Pay To
                                                            </Label>
                                                        </div>
                                                        <LrfPayPills
                                                            className="lrf-pay-pills--compact"
                                                            value={
                                                                intendedPayeeType
                                                            }
                                                            ownerUnavailable={
                                                                !marketVehicleHasOwner
                                                            }
                                                            onChange={(
                                                                next,
                                                            ) => {
                                                                suppressAgencyDefaultRef.current = false;
                                                                setConfirmedPayeeKey(
                                                                    null,
                                                                );
                                                                setIntendedPayeeType(
                                                                    next,
                                                                );
                                                                if (
                                                                    next ===
                                                                    'agency'
                                                                ) {
                                                                    setIntendedPayeePartyId(
                                                                        '',
                                                                    );
                                                                    setAgencyPayeeParty(
                                                                        null,
                                                                    );
                                                                }
                                                            }}
                                                        />
                                                        <input
                                                            type="hidden"
                                                            name="intended_payee_type"
                                                            value={
                                                                intendedPayeeType
                                                            }
                                                        />
                                                        {!marketVehicleHasOwner ? (
                                                            <p className="text-xs text-muted-foreground">
                                                                This truck has
                                                                no owner on
                                                                record, so
                                                                payment goes to
                                                                an Agency.
                                                            </p>
                                                        ) : null}
                                                        <InputError
                                                            message={
                                                                errors.intended_payee_type
                                                            }
                                                        />
                                                        {payeeGateError ? (
                                                            <InputError
                                                                message={
                                                                    payeeGateError
                                                                }
                                                            />
                                                        ) : null}
                                                    </div>
                                                ) : null}
                                            </div>

                                            {isOwnVehicle ? (
                                                <div className="lrf-receipt-card__row">
                                                    <OwnFleetTripTypeBar
                                                        tripType={
                                                            ownFleetPlanning.trip_type
                                                        }
                                                        onRequestTripTypeChange={
                                                            handleRequestTripTypeChange
                                                        }
                                                        tripLockedReason={
                                                            mode === 'edit'
                                                                ? (lorryReceipt
                                                                      ?.trip_planning
                                                                      ?.trip_locked_reason ??
                                                                  null)
                                                                : null
                                                        }
                                                        errors={errors}
                                                    />
                                                </div>
                                            ) : null}

                                            {isMarketVehicle ||
                                            errors.workflow_context ? (
                                                <div className="lrf-receipt-card__row space-y-3">
                                                    {isMarketVehicle ? (
                                                        <div className="grid items-start gap-3 sm:grid-cols-2">
                                                            <div className="min-w-0 space-y-2">
                                                                {showPayeeRow ? (
                                                                    <>
                                                                        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-2">
                                                                            <div className="min-w-0">
                                                                                {intendedPayeeType ===
                                                                                'owner' ? (
                                                                                    <div className="space-y-2">
                                                                                        <div className="flex min-h-5 items-center">
                                                                                            <Label
                                                                                                required
                                                                                            >
                                                                                                Truck
                                                                                                Owner
                                                                                            </Label>
                                                                                        </div>
                                                                                        <input
                                                                                            type="hidden"
                                                                                            name="intended_payee_party_id"
                                                                                            value={
                                                                                                intendedPayeePartyId
                                                                                            }
                                                                                        />
                                                                                        <div className="flex min-h-9 items-center rounded-md border border-input bg-muted/20 px-3 text-sm font-medium">
                                                                                            <span className="truncate">
                                                                                                {selectedVehicle?.owner_name ??
                                                                                                    '—'}
                                                                                            </span>
                                                                                        </div>
                                                                                    </div>
                                                                                ) : (
                                                                                    <SearchablePartySelect
                                                                                        id="intended_payee_party_id"
                                                                                        name="intended_payee_party_id"
                                                                                        label="Agency"
                                                                                        options={
                                                                                            agencyPayeeParty
                                                                                                ? [
                                                                                                      agencyPayeeParty,
                                                                                                  ]
                                                                                                : []
                                                                                        }
                                                                                        searchUrl={
                                                                                            urls.parties_options
                                                                                        }
                                                                                        role="transporter"
                                                                                        createStoreUrl={
                                                                                            urls.parties_store
                                                                                        }
                                                                                        createHref={
                                                                                            urls.parties_create
                                                                                        }
                                                                                        createLabel="Add"
                                                                                        createRole="transporter"
                                                                                        value={
                                                                                            intendedPayeePartyId
                                                                                        }
                                                                                        onValueChange={(
                                                                                            next,
                                                                                        ) => {
                                                                                            setConfirmedPayeeKey(
                                                                                                null,
                                                                                            );
                                                                                            setIntendedPayeePartyId(
                                                                                                next,
                                                                                            );
                                                                                        }}
                                                                                        onPartyChange={
                                                                                            setAgencyPayeeParty
                                                                                        }
                                                                                        required
                                                                                        emptyMessage="Search transporter agency…"
                                                                                    />
                                                                                )}
                                                                            </div>
                                                                            <LrfTdsBadge
                                                                                className="mt-7"
                                                                                label={
                                                                                    tdsPreviewLabel
                                                                                }
                                                                            />
                                                                        </div>
                                                                        {intendedPayeeType ===
                                                                            'owner' &&
                                                                        !selectedVehicle?.owner_party_id ? (
                                                                            <p
                                                                                className="rounded-md border border-amber-500/40 bg-amber-500/10 px-2 py-1.5 text-xs text-amber-950"
                                                                                role="status"
                                                                            >
                                                                                Truck
                                                                                owner
                                                                                is
                                                                                missing
                                                                                on
                                                                                this
                                                                                vehicle.
                                                                                Link
                                                                                an
                                                                                owner
                                                                                party
                                                                                before
                                                                                hire
                                                                                /
                                                                                TDS.
                                                                            </p>
                                                                        ) : null}
                                                                        <LrfOwnerDeclarationWarning
                                                                            visible={
                                                                                ownerDeclarationMissing
                                                                            }
                                                                        />
                                                                    </>
                                                                ) : (
                                                                    <>
                                                                        <div className="flex min-h-5 items-center">
                                                                            <Label>
                                                                                Agency
                                                                                /
                                                                                Truck
                                                                                Owner
                                                                            </Label>
                                                                        </div>
                                                                        <div className="flex min-h-9 items-center rounded-md border border-dashed border-input bg-muted/20 px-3 text-sm text-muted-foreground">
                                                                            Select
                                                                            Pay
                                                                            To
                                                                            first
                                                                        </div>
                                                                    </>
                                                                )}
                                                            </div>

                                                            <SearchablePartySelect
                                                                id="driver_party_id"
                                                                name="driver_party_id"
                                                                label="Driver"
                                                                options={driverOptionsWithSelection.filter(
                                                                    (d) =>
                                                                        d.driver_type !==
                                                                        'permanent',
                                                                )}
                                                                searchUrl={
                                                                    urls.parties_options
                                                                }
                                                                role="driver"
                                                                createStoreUrl={
                                                                    urls.parties_store
                                                                }
                                                                createLabel="Add"
                                                                createRole="driver"
                                                                driverModule="broker"
                                                                value={
                                                                    driverPartyId
                                                                }
                                                                onValueChange={
                                                                    setDriverPartyId
                                                                }
                                                                onPartyChange={
                                                                    setDriverParty
                                                                }
                                                                emptyMessage="Select temporary driver (optional)…"
                                                                error={
                                                                    errors.driver_party_id
                                                                }
                                                            />
                                                        </div>
                                                    ) : null}

                                                    <InputError
                                                        message={
                                                            errors.workflow_context
                                                        }
                                                    />
                                                </div>
                                            ) : null}
                                        </LrfReceiptCard>
                                    ) : null}
                                </div>

                                {!isTruckFirstGate && isOwnVehicle ? (
                                    <OwnFleetStep1MetricsBar
                                        state={ownFleetPlanning}
                                        onChange={(patch) =>
                                            setOwnFleetPlanning((cur) => ({
                                                ...cur,
                                                ...patch,
                                            }))
                                        }
                                        biltyDate={lrDate || todayIsoLocal()}
                                        vehicleLastOdometer={
                                            selectedVehicle?.last_odometer_km
                                        }
                                        vehicleTankCapacity={
                                            selectedVehicle?.fuel_tank_capacity_ltr
                                        }
                                        routeDistanceKm={
                                            routeDerivedDistanceKm ?? 0
                                        }
                                        mayViewFreight={mayViewFreight}
                                        licenseAlert={ownFleetLicenseAlert}
                                        errors={errors}
                                    />
                                ) : null}
                            </LrfSection>

                            {!isTruckFirstGate ? (
                                <>
                                    {isOwnVehicle &&
                                    (ownFleetPlanning.trip_type ===
                                        'round_trip' ||
                                        ownFleetPlanning.trip_type ===
                                            'one_way') ? (
                                        <OwnFleetRouteStopsSection
                                            legs={roundTripLegs}
                                            onChangeLegs={setRoundTripLegs}
                                            stations={stations}
                                            consignors={formOptions.consignors}
                                            consignees={formOptions.consignees}
                                            billingCustomers={
                                                formOptions.billingCustomers ??
                                                []
                                            }
                                            outwardBillingCustomerId={
                                                billingCustomerId
                                            }
                                            tripType={
                                                ownFleetPlanning.trip_type ===
                                                'one_way'
                                                    ? 'one_way'
                                                    : 'round_trip'
                                            }
                                            onRequestReturnToSource={() =>
                                                handleRequestTripTypeChange(
                                                    'round_trip',
                                                )
                                            }
                                            goodsTypes={goodsTypes}
                                            truckCapacityMt={
                                                selectedVehicle?.capacity_mt ??
                                                null
                                            }
                                            defaultPickupDate={
                                                lrDate || todayIsoLocal()
                                            }
                                            mayViewFreight={mayViewFreight}
                                            canQuickCreateStations={
                                                canQuickCreateCatalogues &&
                                                Boolean(urls.stations_store)
                                            }
                                            canQuickCreateCatalogues={
                                                canQuickCreateCatalogues &&
                                                Boolean(
                                                    urls.goods_types_store ||
                                                    urls.package_types_store,
                                                )
                                            }
                                            onQuickCreateStation={(onCreated) =>
                                                setStationQuickCreateTarget({
                                                    onCreated,
                                                })
                                            }
                                            onQuickCreateCatalogue={(
                                                kind,
                                                onCreated,
                                            ) =>
                                                setCatalogueQuickCreate({
                                                    kind,
                                                    rowIndex: -1,
                                                    onCreated,
                                                })
                                            }
                                            partiesOptionsUrl={
                                                urls.parties_options
                                            }
                                            partiesStoreUrl={urls.parties_store}
                                            partiesCreateUrl={
                                                urls.parties_create
                                            }
                                            gstPayableByOptions={
                                                gstPayableByOptions
                                            }
                                            errors={errors}
                                        />
                                    ) : isOwnVehicle &&
                                      ownFleetPlanning.trip_type ===
                                          'multi_point' ? (
                                        <OwnFleetMultiPointSection
                                            pickups={multiPointPickups}
                                            drops={multiPointDrops}
                                            onChangePickupsAndDrops={(
                                                nextPickups,
                                                nextDrops,
                                            ) => {
                                                setMultiPointPickups(
                                                    nextPickups,
                                                );
                                                setMultiPointDrops(nextDrops);
                                            }}
                                            stations={stations}
                                            consignors={formOptions.consignors}
                                            consignees={formOptions.consignees}
                                            goodsTypes={goodsTypes}
                                            defaultPickupDate={
                                                lrDate || todayIsoLocal()
                                            }
                                            mayViewFreight={mayViewFreight}
                                            canQuickCreateStations={
                                                canQuickCreateCatalogues &&
                                                Boolean(urls.stations_store)
                                            }
                                            canQuickCreateCatalogues={
                                                canQuickCreateCatalogues &&
                                                Boolean(
                                                    urls.goods_types_store ||
                                                    urls.package_types_store,
                                                )
                                            }
                                            onQuickCreateStation={(onCreated) =>
                                                setStationQuickCreateTarget({
                                                    onCreated,
                                                })
                                            }
                                            onQuickCreateCatalogue={(
                                                kind,
                                                onCreated,
                                            ) =>
                                                setCatalogueQuickCreate({
                                                    kind,
                                                    rowIndex: -1,
                                                    onCreated,
                                                })
                                            }
                                            partiesOptionsUrl={
                                                urls.parties_options
                                            }
                                            partiesStoreUrl={urls.parties_store}
                                            partiesCreateUrl={
                                                urls.parties_create
                                            }
                                            gstPayableByOptions={
                                                gstPayableByOptions
                                            }
                                            errors={errors}
                                        />
                                    ) : needsTextLocations ||
                                      needsStations ||
                                      needsParties ||
                                      partiesOptional ? (
                                        <LrfSection
                                            step={2}
                                            title="Parties & Route"
                                            tone="route"
                                        >
                                            <div
                                                className="lrf-party-flow"
                                                id="lrPartyFlow"
                                            >
                                                <LrfPartyCard
                                                    badge="FROM"
                                                    badgeTone="from"
                                                    footer={
                                                        needsTextLocations ? (
                                                            <div className="space-y-1.5">
                                                                <Label htmlFor="from_text">
                                                                    Loading
                                                                    Station
                                                                </Label>
                                                                <Input
                                                                    id="from_text"
                                                                    name="from_text"
                                                                    className="h-9"
                                                                    list="stations-list"
                                                                    placeholder="Optional"
                                                                    value={
                                                                        fromText
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setFromText(
                                                                            event
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                />
                                                                <InputError
                                                                    message={
                                                                        errors.from_text
                                                                    }
                                                                />
                                                            </div>
                                                        ) : needsStations ? (
                                                            <SearchableStationSelect
                                                                id="from_station_id"
                                                                name="from_station_id"
                                                                label="Loading Station"
                                                                options={
                                                                    stations
                                                                }
                                                                value={
                                                                    fromStationId
                                                                }
                                                                onValueChange={(
                                                                    next,
                                                                    option,
                                                                ) => {
                                                                    rememberStation(
                                                                        option,
                                                                    );
                                                                    setFromStationId(
                                                                        next,
                                                                    );
                                                                }}
                                                                required
                                                                createStoreUrl={
                                                                    canQuickCreateCatalogues &&
                                                                    urls.stations_store
                                                                        ? urls.stations_store
                                                                        : undefined
                                                                }
                                                                error={
                                                                    errors.from_station_id
                                                                }
                                                                placeholder="Search and select loading station..."
                                                            />
                                                        ) : null
                                                    }
                                                >
                                                    {needsParties ||
                                                    partiesOptional ? (
                                                        <SearchablePartySelect
                                                            id="consignor_party_id"
                                                            name="consignor_party_id"
                                                            label="Consignor"
                                                            options={
                                                                formOptions.consignors
                                                            }
                                                            searchUrl={
                                                                urls.parties_options
                                                            }
                                                            role="customer"
                                                            createStoreUrl={
                                                                urls.parties_store
                                                            }
                                                            createHref={
                                                                urls.parties_create
                                                            }
                                                            createLabel="Add"
                                                            createRole="customer"
                                                            required={
                                                                needsParties
                                                            }
                                                            value={
                                                                consignorPartyId
                                                            }
                                                            defaultValue={
                                                                lorryReceipt?.consignor_party_id ??
                                                                ''
                                                            }
                                                            onValueChange={
                                                                setConsignorPartyId
                                                            }
                                                            onPartyChange={
                                                                setConsignorParty
                                                            }
                                                            emptyMessage="No eligible Consignors in this branch."
                                                            error={
                                                                errors.consignor_party_id
                                                            }
                                                        />
                                                    ) : null}
                                                    <LrfPartyMetaGrid
                                                        items={[
                                                            {
                                                                label: 'Contact',
                                                                value:
                                                                    consignorParty?.contact_number ??
                                                                    '—',
                                                            },
                                                            {
                                                                label: 'City',
                                                                value:
                                                                    consignorParty?.city ??
                                                                    '—',
                                                            },
                                                            {
                                                                label: 'State',
                                                                value:
                                                                    consignorParty?.state ??
                                                                    '—',
                                                            },
                                                        ]}
                                                    />
                                                </LrfPartyCard>

                                                <LrfRouteConnector
                                                    routeHint={routeFlowHint}
                                                    ready={Boolean(
                                                        (consignorPartyId ||
                                                            consignorParty) &&
                                                        (consigneePartyId ||
                                                            consigneeParty),
                                                    )}
                                                />

                                                <LrfPartyCard
                                                    badge="TO"
                                                    badgeTone="to"
                                                    footer={
                                                        needsTextLocations ? (
                                                            <div className="space-y-1.5">
                                                                <Label htmlFor="to_text">
                                                                    Unloading
                                                                    Station
                                                                </Label>
                                                                <Input
                                                                    id="to_text"
                                                                    name="to_text"
                                                                    className="h-9"
                                                                    list="stations-list"
                                                                    placeholder="Optional"
                                                                    value={
                                                                        toText
                                                                    }
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setToText(
                                                                            event
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                />
                                                                <InputError
                                                                    message={
                                                                        errors.to_text
                                                                    }
                                                                />
                                                            </div>
                                                        ) : needsStations ? (
                                                            <SearchableStationSelect
                                                                id="to_station_id"
                                                                name="to_station_id"
                                                                label="Unloading Station"
                                                                options={
                                                                    stations
                                                                }
                                                                value={
                                                                    toStationId
                                                                }
                                                                onValueChange={(
                                                                    next,
                                                                    option,
                                                                ) => {
                                                                    rememberStation(
                                                                        option,
                                                                    );
                                                                    setToStationId(
                                                                        next,
                                                                    );
                                                                }}
                                                                required
                                                                createStoreUrl={
                                                                    canQuickCreateCatalogues &&
                                                                    urls.stations_store
                                                                        ? urls.stations_store
                                                                        : undefined
                                                                }
                                                                error={
                                                                    errors.to_station_id
                                                                }
                                                                placeholder="Search and select unloading station..."
                                                            />
                                                        ) : null
                                                    }
                                                >
                                                    {needsParties ||
                                                    partiesOptional ? (
                                                        <SearchablePartySelect
                                                            id="consignee_party_id"
                                                            name="consignee_party_id"
                                                            label="Consignee"
                                                            options={
                                                                formOptions.consignees
                                                            }
                                                            searchUrl={
                                                                urls.parties_options
                                                            }
                                                            role="customer"
                                                            createStoreUrl={
                                                                urls.parties_store
                                                            }
                                                            createHref={
                                                                urls.parties_create
                                                            }
                                                            createLabel="Add"
                                                            createRole="customer"
                                                            required={
                                                                needsParties
                                                            }
                                                            value={
                                                                consigneePartyId
                                                            }
                                                            defaultValue={
                                                                lorryReceipt?.consignee_party_id ??
                                                                ''
                                                            }
                                                            onValueChange={
                                                                setConsigneePartyId
                                                            }
                                                            onPartyChange={
                                                                setConsigneeParty
                                                            }
                                                            emptyMessage="No eligible Consignees in this branch."
                                                            error={
                                                                errors.consignee_party_id
                                                            }
                                                        />
                                                    ) : null}
                                                    <LrfPartyMetaGrid
                                                        items={[
                                                            {
                                                                label: 'Contact',
                                                                value:
                                                                    consigneeParty?.contact_number ??
                                                                    '—',
                                                            },
                                                            {
                                                                label: 'City',
                                                                value:
                                                                    consigneeParty?.city ??
                                                                    '—',
                                                            },
                                                            {
                                                                label: 'State',
                                                                value:
                                                                    consigneeParty?.state ??
                                                                    '—',
                                                            },
                                                        ]}
                                                    />
                                                </LrfPartyCard>
                                            </div>
                                        </LrfSection>
                                    ) : null}

                                    {isOwnVehicle ? (
                                        <OwnFleetTripSummarySection
                                            planning={ownFleetPlanning}
                                            totalDistanceKm={
                                                routeDerivedDistanceKm ?? 0
                                            }
                                            totalFreight={
                                                activeOwnFleetRouteTotals.totalFreight
                                            }
                                            loadMix={ownFleetLoadMix}
                                            mayViewFreight={mayViewFreight}
                                        />
                                    ) : null}

                                    {!isOwnVehicle ? (
                                        <LrfSection
                                            step={goodsStep}
                                            title="Goods & Charges"
                                            tone="goods"
                                        >
                                            <div className="space-y-3">
                                                <LrfInnerPanel
                                                    title="Goods"
                                                    action={
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            size="sm"
                                                            onClick={() =>
                                                                setGoods(
                                                                    (
                                                                        current,
                                                                    ) => [
                                                                        ...current,
                                                                        emptyGoods(),
                                                                    ],
                                                                )
                                                            }
                                                        >
                                                            Add row
                                                        </Button>
                                                    }
                                                >
                                                    <InputError
                                                        message={errors.goods}
                                                    />

                                                    <div className="space-y-3">
                                                        {goods.map(
                                                            (row, index) => (
                                                                <div
                                                                    key={index}
                                                                    className="space-y-3 rounded-lg border border-border/70 p-3"
                                                                >
                                                                    <div className="grid gap-3 md:grid-cols-3 xl:grid-cols-6">
                                                                        <SearchableCombobox
                                                                            id={`goods_${index}_goods_type`}
                                                                            name={`goods[${index}][goods_type_id]`}
                                                                            label="Goods Type"
                                                                            options={
                                                                                goodsTypeComboboxOptions
                                                                            }
                                                                            value={
                                                                                row.goods_type_id
                                                                            }
                                                                            onValueChange={(
                                                                                next,
                                                                            ) =>
                                                                                applyGoodsField(
                                                                                    index,
                                                                                    {
                                                                                        goods_type_id:
                                                                                            next,
                                                                                        hsn_code:
                                                                                            masterHsnCode(
                                                                                                goodsTypes,
                                                                                                next,
                                                                                            ),
                                                                                    },
                                                                                    'other',
                                                                                )
                                                                            }
                                                                            required={
                                                                                isMarketVehicle
                                                                            }
                                                                            addAction={
                                                                                canQuickCreateCatalogues &&
                                                                                urls.goods_types_store
                                                                                    ? {
                                                                                          label: 'Add',
                                                                                          onClick:
                                                                                              () =>
                                                                                                  setCatalogueQuickCreate(
                                                                                                      {
                                                                                                          kind: 'goods',
                                                                                                          rowIndex:
                                                                                                              index,
                                                                                                      },
                                                                                                  ),
                                                                                      }
                                                                                    : undefined
                                                                            }
                                                                            error={
                                                                                errors[
                                                                                    `goods.${index}.goods_type_id`
                                                                                ]
                                                                            }
                                                                            placeholder="Search and select goods type..."
                                                                        />
                                                                        <GoodsHsnField
                                                                            id={`goods_${index}_hsn`}
                                                                            hsnCode={
                                                                                row.hsn_code
                                                                            }
                                                                        />
                                                                        <SearchableCombobox
                                                                            id={`goods_${index}_package_type`}
                                                                            name={`goods[${index}][package_type_id]`}
                                                                            label="Package Type"
                                                                            options={
                                                                                packageTypeComboboxOptions
                                                                            }
                                                                            value={
                                                                                row.package_type_id
                                                                            }
                                                                            onValueChange={(
                                                                                next,
                                                                            ) =>
                                                                                applyGoodsField(
                                                                                    index,
                                                                                    {
                                                                                        package_type_id:
                                                                                            next,
                                                                                    },
                                                                                    'other',
                                                                                )
                                                                            }
                                                                            addAction={
                                                                                canQuickCreateCatalogues &&
                                                                                urls.package_types_store
                                                                                    ? {
                                                                                          label: 'Add',
                                                                                          onClick:
                                                                                              () =>
                                                                                                  setCatalogueQuickCreate(
                                                                                                      {
                                                                                                          kind: 'package',
                                                                                                          rowIndex:
                                                                                                              index,
                                                                                                      },
                                                                                                  ),
                                                                                      }
                                                                                    : undefined
                                                                            }
                                                                            error={
                                                                                errors[
                                                                                    `goods.${index}.package_type_id`
                                                                                ]
                                                                            }
                                                                            placeholder="Search and select package type..."
                                                                        />
                                                                        <div className="space-y-1">
                                                                            <Label
                                                                                htmlFor={`goods_${index}_package_count`}
                                                                                className="text-xs"
                                                                                required={isUnitsRequired(
                                                                                    row,
                                                                                )}
                                                                            >
                                                                                No.
                                                                                of
                                                                                Units
                                                                            </Label>
                                                                            <NumericInput
                                                                                integer
                                                                                min={
                                                                                    1
                                                                                }
                                                                                id={`goods_${index}_package_count`}
                                                                                name={`goods[${index}][package_count]`}
                                                                                required={isUnitsRequired(
                                                                                    row,
                                                                                )}
                                                                                aria-invalid={
                                                                                    errors[
                                                                                        `goods.${index}.package_count`
                                                                                    ]
                                                                                        ? true
                                                                                        : undefined
                                                                                }
                                                                                className="h-9"
                                                                                value={
                                                                                    row.package_count
                                                                                }
                                                                                onChange={(
                                                                                    value,
                                                                                ) =>
                                                                                    applyGoodsField(
                                                                                        index,
                                                                                        {
                                                                                            package_count:
                                                                                                value,
                                                                                        },
                                                                                        'package_count',
                                                                                    )
                                                                                }
                                                                            />
                                                                            <InputError
                                                                                message={
                                                                                    errors[
                                                                                        `goods.${index}.package_count`
                                                                                    ]
                                                                                }
                                                                            />
                                                                        </div>
                                                                        <div className="space-y-1">
                                                                            <Label className="text-xs">
                                                                                Wt./Unit
                                                                                (MT)
                                                                            </Label>
                                                                            <NumericInput
                                                                                decimals={
                                                                                    3
                                                                                }
                                                                                min={
                                                                                    0
                                                                                }
                                                                                className="h-9"
                                                                                value={
                                                                                    row.weight_per_unit
                                                                                }
                                                                                onChange={(
                                                                                    value,
                                                                                ) =>
                                                                                    applyGoodsField(
                                                                                        index,
                                                                                        {
                                                                                            weight_per_unit:
                                                                                                value,
                                                                                        },
                                                                                        'weight_per_unit',
                                                                                    )
                                                                                }
                                                                                aria-label={`Weight per unit MT row ${index + 1}`}
                                                                            />
                                                                        </div>
                                                                        <div className="space-y-1">
                                                                            <Label
                                                                                htmlFor={`goods_${index}_actual_weight`}
                                                                                className="text-xs"
                                                                                required
                                                                            >
                                                                                Actual
                                                                                Weight
                                                                                (MT)
                                                                            </Label>
                                                                            <input
                                                                                type="hidden"
                                                                                name={`goods[${index}][actual_weight]`}
                                                                                value={mtToKg(
                                                                                    row.actual_weight,
                                                                                )}
                                                                            />
                                                                            <NumericInput
                                                                                decimals={
                                                                                    3
                                                                                }
                                                                                min={
                                                                                    0
                                                                                }
                                                                                id={`goods_${index}_actual_weight`}
                                                                                required
                                                                                className="h-9"
                                                                                value={
                                                                                    row.actual_weight
                                                                                }
                                                                                onChange={(
                                                                                    value,
                                                                                ) =>
                                                                                    applyGoodsField(
                                                                                        index,
                                                                                        {
                                                                                            actual_weight:
                                                                                                value,
                                                                                        },
                                                                                        'actual_weight',
                                                                                    )
                                                                                }
                                                                                aria-label={`Actual weight MT row ${index + 1}`}
                                                                            />
                                                                            <InputError
                                                                                message={
                                                                                    errors[
                                                                                        `goods.${index}.actual_weight`
                                                                                    ]
                                                                                }
                                                                            />
                                                                        </div>
                                                                        <div className="space-y-1">
                                                                            <div className="flex items-center justify-between gap-2">
                                                                                <Label
                                                                                    htmlFor={`goods_${index}_charged_weight`}
                                                                                    className="text-xs whitespace-nowrap"
                                                                                    required
                                                                                >
                                                                                    Charged
                                                                                    Weight
                                                                                    (MT)
                                                                                </Label>
                                                                                {row.charged_weight !==
                                                                                    row.actual_weight &&
                                                                                row.actual_weight !==
                                                                                    '' ? (
                                                                                    <TooltipProvider>
                                                                                        <Tooltip>
                                                                                            <TooltipTrigger
                                                                                                asChild
                                                                                            >
                                                                                                <button
                                                                                                    type="button"
                                                                                                    className="shrink-0 text-[11px] font-medium text-[#2A6FDB] underline"
                                                                                                    onClick={() =>
                                                                                                        applyGoodsField(
                                                                                                            index,
                                                                                                            {},
                                                                                                            'match_actual',
                                                                                                        )
                                                                                                    }
                                                                                                >
                                                                                                    Actual
                                                                                                </button>
                                                                                            </TooltipTrigger>
                                                                                            <TooltipContent>
                                                                                                Match
                                                                                                actual
                                                                                                value
                                                                                            </TooltipContent>
                                                                                        </Tooltip>
                                                                                    </TooltipProvider>
                                                                                ) : null}
                                                                            </div>
                                                                            {row.id ? (
                                                                                <input
                                                                                    type="hidden"
                                                                                    name={`goods[${index}][id]`}
                                                                                    value={
                                                                                        row.id
                                                                                    }
                                                                                />
                                                                            ) : null}
                                                                            <input
                                                                                type="hidden"
                                                                                name={`goods[${index}][charged_weight]`}
                                                                                value={mtToKg(
                                                                                    row.charged_weight,
                                                                                )}
                                                                            />
                                                                            <NumericInput
                                                                                decimals={
                                                                                    3
                                                                                }
                                                                                min={
                                                                                    0
                                                                                }
                                                                                id={`goods_${index}_charged_weight`}
                                                                                required
                                                                                className="h-9"
                                                                                value={
                                                                                    row.charged_weight
                                                                                }
                                                                                onChange={(
                                                                                    value,
                                                                                ) =>
                                                                                    applyGoodsField(
                                                                                        index,
                                                                                        {
                                                                                            charged_weight:
                                                                                                value,
                                                                                        },
                                                                                        'charged_weight',
                                                                                    )
                                                                                }
                                                                                aria-label={`Charged weight MT row ${index + 1}`}
                                                                            />
                                                                            <InputError
                                                                                message={
                                                                                    errors[
                                                                                        `goods.${index}.charged_weight`
                                                                                    ]
                                                                                }
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                    <div className="grid gap-3 md:grid-cols-3 xl:grid-cols-12">
                                                                        {mayViewFreight ? (
                                                                            <>
                                                                                <div className="space-y-1 xl:col-span-3">
                                                                                    <Label
                                                                                        htmlFor={`goods_${index}_rate_type`}
                                                                                        className="text-xs"
                                                                                        required
                                                                                    >
                                                                                        Rate
                                                                                        Type
                                                                                    </Label>
                                                                                    <input
                                                                                        type="hidden"
                                                                                        name={`goods[${index}][rate_semantics]`}
                                                                                        value={
                                                                                            row.rate_semantics
                                                                                        }
                                                                                    />
                                                                                    <select
                                                                                        id={`goods_${index}_rate_type`}
                                                                                        name={`goods[${index}][freight_rate_type]`}
                                                                                        className={
                                                                                            fieldClass
                                                                                        }
                                                                                        value={
                                                                                            row.freight_rate_type
                                                                                        }
                                                                                        onChange={(
                                                                                            e,
                                                                                        ) =>
                                                                                            applyGoodsField(
                                                                                                index,
                                                                                                {
                                                                                                    freight_rate_type:
                                                                                                        e
                                                                                                            .target
                                                                                                            .value,
                                                                                                },
                                                                                                'other',
                                                                                            )
                                                                                        }
                                                                                        required
                                                                                    >
                                                                                        {rateTypeOptionsForRow(
                                                                                            row,
                                                                                            formOptions.rateTypeOptions,
                                                                                            mode ===
                                                                                                'create' ||
                                                                                                index >=
                                                                                                    initialGoodsRowCount.current,
                                                                                        ).map(
                                                                                            (
                                                                                                option,
                                                                                            ) => (
                                                                                                <option
                                                                                                    key={
                                                                                                        option.value
                                                                                                    }
                                                                                                    value={
                                                                                                        option.value
                                                                                                    }
                                                                                                >
                                                                                                    {
                                                                                                        option.label
                                                                                                    }
                                                                                                </option>
                                                                                            ),
                                                                                        )}
                                                                                    </select>
                                                                                    <InputError
                                                                                        message={
                                                                                            errors[
                                                                                                `goods.${index}.freight_rate_type`
                                                                                            ]
                                                                                        }
                                                                                    />
                                                                                </div>
                                                                                <div className="space-y-1 xl:col-span-2">
                                                                                    <Label
                                                                                        htmlFor={`goods_${index}_freight_rate`}
                                                                                        className="text-xs"
                                                                                        required
                                                                                    >
                                                                                        Rate
                                                                                    </Label>
                                                                                    <NumericInput
                                                                                        decimals={
                                                                                            2
                                                                                        }
                                                                                        min={
                                                                                            0
                                                                                        }
                                                                                        id={`goods_${index}_freight_rate`}
                                                                                        name={`goods[${index}][freight_rate]`}
                                                                                        className="h-9"
                                                                                        value={
                                                                                            row.freight_rate
                                                                                        }
                                                                                        onChange={(
                                                                                            value,
                                                                                        ) =>
                                                                                            applyGoodsField(
                                                                                                index,
                                                                                                {
                                                                                                    freight_rate:
                                                                                                        value,
                                                                                                },
                                                                                                'other',
                                                                                            )
                                                                                        }
                                                                                        required
                                                                                    />
                                                                                    <InputError
                                                                                        message={
                                                                                            errors[
                                                                                                `goods.${index}.freight_rate`
                                                                                            ]
                                                                                        }
                                                                                    />
                                                                                </div>
                                                                                <div className="space-y-1 xl:col-span-2">
                                                                                    <Label className="text-xs">
                                                                                        Freight
                                                                                        Amount
                                                                                    </Label>
                                                                                    <span className="flex h-9 items-center text-muted-foreground tabular-nums">
                                                                                        {formatAmount(
                                                                                            computeFreightPreview(
                                                                                                row,
                                                                                            ),
                                                                                        )}
                                                                                    </span>
                                                                                </div>
                                                                            </>
                                                                        ) : null}
                                                                        <div className="space-y-1 xl:col-span-2">
                                                                            <Label className="text-xs">
                                                                                Goods
                                                                                Value
                                                                            </Label>
                                                                            <NumericInput
                                                                                decimals={
                                                                                    2
                                                                                }
                                                                                min={
                                                                                    0
                                                                                }
                                                                                name={`goods[${index}][goods_value]`}
                                                                                className="h-9"
                                                                                value={
                                                                                    row.goods_value
                                                                                }
                                                                                onChange={(
                                                                                    value,
                                                                                ) =>
                                                                                    applyGoodsField(
                                                                                        index,
                                                                                        {
                                                                                            goods_value:
                                                                                                value,
                                                                                        },
                                                                                        'other',
                                                                                    )
                                                                                }
                                                                            />
                                                                            <InputError
                                                                                message={
                                                                                    errors[
                                                                                        `goods.${index}.goods_value`
                                                                                    ]
                                                                                }
                                                                            />
                                                                        </div>
                                                                        <div className="space-y-1 md:col-span-2 xl:col-span-3">
                                                                            <Label className="text-xs">
                                                                                Goods
                                                                                Description
                                                                            </Label>
                                                                            <Input
                                                                                name={`goods[${index}][goods_description]`}
                                                                                className="h-9"
                                                                                value={
                                                                                    row.goods_description
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    applyGoodsField(
                                                                                        index,
                                                                                        {
                                                                                            goods_description:
                                                                                                e
                                                                                                    .target
                                                                                                    .value,
                                                                                        },
                                                                                        'other',
                                                                                    )
                                                                                }
                                                                            />
                                                                            <InputError
                                                                                message={
                                                                                    errors[
                                                                                        `goods.${index}.goods_description`
                                                                                    ]
                                                                                }
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                    <div className="flex justify-end">
                                                                        {goods.length >
                                                                        1 ? (
                                                                            <Button
                                                                                type="button"
                                                                                variant="destructive"
                                                                                size="sm"
                                                                                className="gap-1.5"
                                                                                onClick={() =>
                                                                                    setGoods(
                                                                                        (
                                                                                            current,
                                                                                        ) =>
                                                                                            current.filter(
                                                                                                (
                                                                                                    _,
                                                                                                    i,
                                                                                                ) =>
                                                                                                    i !==
                                                                                                    index,
                                                                                            ),
                                                                                    )
                                                                                }
                                                                            >
                                                                                <Trash2
                                                                                    className="size-3.5"
                                                                                    aria-hidden
                                                                                />
                                                                                Remove
                                                                            </Button>
                                                                        ) : null}
                                                                    </div>
                                                                </div>
                                                            ),
                                                        )}
                                                    </div>
                                                </LrfInnerPanel>

                                                <LrfInnerPanel
                                                    title="E-way bills"
                                                    action={
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            size="sm"
                                                            onClick={() =>
                                                                setEwbs(
                                                                    (
                                                                        current,
                                                                    ) => [
                                                                        ...current,
                                                                        {
                                                                            ewb_number:
                                                                                '',
                                                                            ewb_date:
                                                                                '',
                                                                            valid_until:
                                                                                '',
                                                                        },
                                                                    ],
                                                                )
                                                            }
                                                        >
                                                            Add EWB
                                                        </Button>
                                                    }
                                                >
                                                    {ewbs.length === 0 ? (
                                                        <p className="text-sm text-muted-foreground">
                                                            No e-way bills added
                                                            yet.
                                                        </p>
                                                    ) : (
                                                        <div className="overflow-x-auto">
                                                            <table className="w-full min-w-[520px] text-left text-sm">
                                                                <thead className="text-muted-foreground">
                                                                    <tr className="border-b border-border">
                                                                        <th className="px-2 py-2 font-medium">
                                                                            <Label
                                                                                required
                                                                            >
                                                                                Number
                                                                            </Label>
                                                                        </th>
                                                                        <th className="px-2 py-2 font-medium">
                                                                            Date
                                                                        </th>
                                                                        <th className="px-2 py-2 font-medium">
                                                                            <Label
                                                                                required
                                                                            >
                                                                                Valid
                                                                                until
                                                                            </Label>
                                                                        </th>
                                                                        <th className="px-2 py-2 font-medium">
                                                                            Remove
                                                                        </th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    {ewbs.map(
                                                                        (
                                                                            row,
                                                                            index,
                                                                        ) => (
                                                                            <EwaybillLookup
                                                                                key={
                                                                                    index
                                                                                }
                                                                                ewbNumber={
                                                                                    row.ewb_number
                                                                                }
                                                                                ewbDate={
                                                                                    row.ewb_date
                                                                                }
                                                                                validUntil={
                                                                                    row.valid_until
                                                                                }
                                                                                onApply={(
                                                                                    dates,
                                                                                ) =>
                                                                                    setEwbs(
                                                                                        (
                                                                                            current,
                                                                                        ) =>
                                                                                            current.map(
                                                                                                (
                                                                                                    item,
                                                                                                    i,
                                                                                                ) =>
                                                                                                    i ===
                                                                                                    index
                                                                                                        ? {
                                                                                                              ...item,
                                                                                                              ...dates,
                                                                                                          }
                                                                                                        : item,
                                                                                            ),
                                                                                    )
                                                                                }
                                                                            >
                                                                                {({
                                                                                    fetchButton,
                                                                                    panel,
                                                                                }) => (
                                                                                    <>
                                                                                        <tr className="border-b border-border/70">
                                                                                            <td className="px-2 py-2">
                                                                                                <div className="flex items-center gap-2">
                                                                                                    <Input
                                                                                                        name={`eway_bills[${index}][ewb_number]`}
                                                                                                        className="h-9"
                                                                                                        value={
                                                                                                            row.ewb_number
                                                                                                        }
                                                                                                        onChange={(
                                                                                                            e,
                                                                                                        ) =>
                                                                                                            setEwbs(
                                                                                                                (
                                                                                                                    current,
                                                                                                                ) =>
                                                                                                                    current.map(
                                                                                                                        (
                                                                                                                            item,
                                                                                                                            i,
                                                                                                                        ) =>
                                                                                                                            i ===
                                                                                                                            index
                                                                                                                                ? {
                                                                                                                                      ...item,
                                                                                                                                      ewb_number:
                                                                                                                                          e
                                                                                                                                              .target
                                                                                                                                              .value,
                                                                                                                                  }
                                                                                                                                : item,
                                                                                                                    ),
                                                                                                            )
                                                                                                        }
                                                                                                        required
                                                                                                    />
                                                                                                    {
                                                                                                        fetchButton
                                                                                                    }
                                                                                                </div>
                                                                                            </td>
                                                                                            <td className="px-2 py-2">
                                                                                                <Input
                                                                                                    name={`eway_bills[${index}][ewb_date]`}
                                                                                                    type="date"
                                                                                                    className={
                                                                                                        dateFieldClass
                                                                                                    }
                                                                                                    value={
                                                                                                        row.ewb_date
                                                                                                    }
                                                                                                    onChange={(
                                                                                                        e,
                                                                                                    ) =>
                                                                                                        setEwbs(
                                                                                                            (
                                                                                                                current,
                                                                                                            ) =>
                                                                                                                current.map(
                                                                                                                    (
                                                                                                                        item,
                                                                                                                        i,
                                                                                                                    ) =>
                                                                                                                        i ===
                                                                                                                        index
                                                                                                                            ? {
                                                                                                                                  ...item,
                                                                                                                                  ewb_date:
                                                                                                                                      e
                                                                                                                                          .target
                                                                                                                                          .value,
                                                                                                                              }
                                                                                                                            : item,
                                                                                                                ),
                                                                                                        )
                                                                                                    }
                                                                                                />
                                                                                            </td>
                                                                                            <td className="px-2 py-2">
                                                                                                <Input
                                                                                                    name={`eway_bills[${index}][valid_until]`}
                                                                                                    type="date"
                                                                                                    className={
                                                                                                        dateFieldClass
                                                                                                    }
                                                                                                    value={
                                                                                                        row.valid_until
                                                                                                    }
                                                                                                    onChange={(
                                                                                                        e,
                                                                                                    ) =>
                                                                                                        setEwbs(
                                                                                                            (
                                                                                                                current,
                                                                                                            ) =>
                                                                                                                current.map(
                                                                                                                    (
                                                                                                                        item,
                                                                                                                        i,
                                                                                                                    ) =>
                                                                                                                        i ===
                                                                                                                        index
                                                                                                                            ? {
                                                                                                                                  ...item,
                                                                                                                                  valid_until:
                                                                                                                                      e
                                                                                                                                          .target
                                                                                                                                          .value,
                                                                                                                              }
                                                                                                                            : item,
                                                                                                                ),
                                                                                                        )
                                                                                                    }
                                                                                                    required
                                                                                                />
                                                                                            </td>
                                                                                            <td className="px-2 py-2">
                                                                                                <Button
                                                                                                    type="button"
                                                                                                    variant="destructive"
                                                                                                    size="sm"
                                                                                                    className="gap-1.5"
                                                                                                    onClick={() =>
                                                                                                        setEwbs(
                                                                                                            (
                                                                                                                current,
                                                                                                            ) =>
                                                                                                                current.filter(
                                                                                                                    (
                                                                                                                        _,
                                                                                                                        i,
                                                                                                                    ) =>
                                                                                                                        i !==
                                                                                                                        index,
                                                                                                                ),
                                                                                                        )
                                                                                                    }
                                                                                                >
                                                                                                    <Trash2
                                                                                                        className="size-3.5"
                                                                                                        aria-hidden
                                                                                                    />
                                                                                                    Remove
                                                                                                </Button>
                                                                                            </td>
                                                                                        </tr>
                                                                                        {panel ? (
                                                                                            <tr className="border-b border-border/70">
                                                                                                <td
                                                                                                    colSpan={
                                                                                                        4
                                                                                                    }
                                                                                                    className="px-2 py-2"
                                                                                                >
                                                                                                    {
                                                                                                        panel
                                                                                                    }
                                                                                                </td>
                                                                                            </tr>
                                                                                        ) : null}
                                                                                    </>
                                                                                )}
                                                                            </EwaybillLookup>
                                                                        ),
                                                                    )}
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    )}
                                                </LrfInnerPanel>

                                                <LrfInnerPanel
                                                    title="Additional charges"
                                                    action={
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            size="sm"
                                                            onClick={() =>
                                                                setCharges(
                                                                    (
                                                                        current,
                                                                    ) => [
                                                                        ...current,
                                                                        {
                                                                            description:
                                                                                '',
                                                                            amount: '',
                                                                        },
                                                                    ],
                                                                )
                                                            }
                                                        >
                                                            Add charge
                                                        </Button>
                                                    }
                                                >
                                                    {charges.length === 0 ? (
                                                        <p className="text-sm text-muted-foreground">
                                                            No additional
                                                            charges added yet.
                                                        </p>
                                                    ) : (
                                                        <div className="overflow-x-auto">
                                                            <table className="w-full min-w-[420px] text-left text-sm">
                                                                <thead className="text-muted-foreground">
                                                                    <tr className="border-b border-border">
                                                                        <th className="px-2 py-2 font-medium">
                                                                            <Label
                                                                                required
                                                                            >
                                                                                Description
                                                                            </Label>
                                                                        </th>
                                                                        <th className="px-2 py-2 font-medium">
                                                                            <Label
                                                                                required
                                                                            >
                                                                                Amount
                                                                            </Label>
                                                                        </th>
                                                                        <th className="px-2 py-2 font-medium">
                                                                            Remove
                                                                        </th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    {charges.map(
                                                                        (
                                                                            row,
                                                                            index,
                                                                        ) => (
                                                                            <tr
                                                                                key={
                                                                                    index
                                                                                }
                                                                                className="border-b border-border/70"
                                                                            >
                                                                                <td className="px-2 py-2">
                                                                                    <Input
                                                                                        name={`additional_charges[${index}][description]`}
                                                                                        className="h-9"
                                                                                        value={
                                                                                            row.description
                                                                                        }
                                                                                        onChange={(
                                                                                            e,
                                                                                        ) =>
                                                                                            setCharges(
                                                                                                (
                                                                                                    current,
                                                                                                ) =>
                                                                                                    current.map(
                                                                                                        (
                                                                                                            item,
                                                                                                            i,
                                                                                                        ) =>
                                                                                                            i ===
                                                                                                            index
                                                                                                                ? {
                                                                                                                      ...item,
                                                                                                                      description:
                                                                                                                          e
                                                                                                                              .target
                                                                                                                              .value,
                                                                                                                  }
                                                                                                                : item,
                                                                                                    ),
                                                                                            )
                                                                                        }
                                                                                        required
                                                                                    />
                                                                                </td>
                                                                                <td className="px-2 py-2">
                                                                                    <NumericInput
                                                                                        decimals={
                                                                                            2
                                                                                        }
                                                                                        min={
                                                                                            0.01
                                                                                        }
                                                                                        name={`additional_charges[${index}][amount]`}
                                                                                        className="h-9"
                                                                                        value={
                                                                                            row.amount
                                                                                        }
                                                                                        onChange={(
                                                                                            value,
                                                                                        ) =>
                                                                                            setCharges(
                                                                                                (
                                                                                                    current,
                                                                                                ) =>
                                                                                                    current.map(
                                                                                                        (
                                                                                                            item,
                                                                                                            i,
                                                                                                        ) =>
                                                                                                            i ===
                                                                                                            index
                                                                                                                ? {
                                                                                                                      ...item,
                                                                                                                      amount: value,
                                                                                                                  }
                                                                                                                : item,
                                                                                                    ),
                                                                                            )
                                                                                        }
                                                                                        required
                                                                                    />
                                                                                </td>
                                                                                <td className="px-2 py-2">
                                                                                    <Button
                                                                                        type="button"
                                                                                        variant="destructive"
                                                                                        size="sm"
                                                                                        className="gap-1.5"
                                                                                        onClick={() =>
                                                                                            setCharges(
                                                                                                (
                                                                                                    current,
                                                                                                ) =>
                                                                                                    current.filter(
                                                                                                        (
                                                                                                            _,
                                                                                                            i,
                                                                                                        ) =>
                                                                                                            i !==
                                                                                                            index,
                                                                                                    ),
                                                                                            )
                                                                                        }
                                                                                    >
                                                                                        <Trash2
                                                                                            className="size-3.5"
                                                                                            aria-hidden
                                                                                        />
                                                                                        Remove
                                                                                    </Button>
                                                                                </td>
                                                                            </tr>
                                                                        ),
                                                                    )}
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    )}
                                                </LrfInnerPanel>

                                                <LrfSummaryMetrics
                                                    className={
                                                        mayViewFreight
                                                            ? 'lrf-summary-metrics--4'
                                                            : undefined
                                                    }
                                                    items={[
                                                        {
                                                            name: 'Weight',
                                                            value: formatWeightMt(
                                                                summary.totalCharged,
                                                            ),
                                                        },
                                                        {
                                                            name: 'Units',
                                                            value: formatQuantity(
                                                                summary.totalUnits,
                                                            ),
                                                        },
                                                        ...(mayViewFreight
                                                            ? [
                                                                  {
                                                                      name: 'Charges',
                                                                      value: formatAmount(
                                                                          summary.totalAdditional,
                                                                      ),
                                                                  },
                                                                  {
                                                                      name: 'Freight',
                                                                      value: formatAmount(
                                                                          summary.totalFreight,
                                                                      ),
                                                                  },
                                                                  {
                                                                      name: 'Total Amount',
                                                                      value: formatAmount(
                                                                          summary.totalAmount,
                                                                      ),
                                                                      hero: true,
                                                                  },
                                                              ]
                                                            : [
                                                                  {
                                                                      name: 'Goods Value',
                                                                      value: formatAmount(
                                                                          summary.totalGoodsValue,
                                                                      ),
                                                                      hero: true,
                                                                  },
                                                              ]),
                                                    ]}
                                                />
                                            </div>
                                        </LrfSection>
                                    ) : null}

                                    {isOwnVehicle ? (
                                        <OwnFleetAdvancedSection
                                            planning={ownFleetPlanning}
                                            onChangePlanning={(patch) =>
                                                setOwnFleetPlanning((cur) => ({
                                                    ...cur,
                                                    ...patch,
                                                }))
                                            }
                                            clientInvoiceNumber={
                                                clientInvoiceNumber
                                            }
                                            onClientInvoiceNumberChange={
                                                setClientInvoiceNumber
                                            }
                                            clientReferenceNumber={
                                                clientReferenceNumber
                                            }
                                            onClientReferenceNumberChange={
                                                setClientReferenceNumber
                                            }
                                            lcNumber={lcNumber}
                                            onLcNumberChange={setLcNumber}
                                            lcDate={lcDate}
                                            onLcDateChange={setLcDate}
                                            sealNumber={sealNumber}
                                            onSealNumberChange={setSealNumber}
                                            referenceByPartyId={
                                                referenceByPartyId
                                            }
                                            referenceByPartyName={
                                                referenceByParty?.name ??
                                                lorryReceipt?.reference_by_party_name
                                            }
                                            referenceByText={referenceBy}
                                            onReferencePartyChange={(
                                                nextId,
                                                nextText,
                                            ) => {
                                                setReferenceByPartyId(nextId);
                                                if (nextId === '') {
                                                    setReferenceByParty(null);
                                                } else if (
                                                    nextText !== undefined &&
                                                    nextText !== ''
                                                ) {
                                                    setReferenceByParty({
                                                        id: nextId,
                                                        name: nextText,
                                                    });
                                                }
                                                if (nextText !== undefined) {
                                                    setReferenceBy(nextText);
                                                }
                                            }}
                                            partiesOptionsUrl={
                                                urls.parties_options
                                            }
                                            partyOptions={referenceByOptions}
                                            partiesStoreUrl={urls.parties_store}
                                            partiesCreateUrl={
                                                urls.parties_create
                                            }
                                            errors={errors}
                                        />
                                    ) : (
                                        <LrfSection
                                            step={optionalStep}
                                            title="Optional Details"
                                            description="External GR, client invoice, declared cargo value, and reference. These do not change freight."
                                            tone="receipt"
                                        >
                                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                                <div className="space-y-1">
                                                    <Label htmlFor="external_gr_number">
                                                        GR Number
                                                    </Label>
                                                    <Input
                                                        id="external_gr_number"
                                                        name="external_gr_number"
                                                        value={externalGrNumber}
                                                        onChange={(e) =>
                                                            setExternalGrNumber(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="External / reference GR"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="client_invoice_number">
                                                        Invoice Number
                                                    </Label>
                                                    <Input
                                                        id="client_invoice_number"
                                                        name="client_invoice_number"
                                                        value={
                                                            clientInvoiceNumber
                                                        }
                                                        onChange={(e) =>
                                                            setClientInvoiceNumber(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Client material / E-Way invoice"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="client_reference_number">
                                                        Client Reference Number
                                                    </Label>
                                                    <Input
                                                        id="client_reference_number"
                                                        name="client_reference_number"
                                                        value={
                                                            clientReferenceNumber
                                                        }
                                                        onChange={(e) =>
                                                            setClientReferenceNumber(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Optional"
                                                        maxLength={100}
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="lc_number">
                                                        LC Number
                                                    </Label>
                                                    <Input
                                                        id="lc_number"
                                                        name="lc_number"
                                                        value={lcNumber}
                                                        onChange={(e) =>
                                                            setLcNumber(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Optional"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="lc_date">
                                                        LC Date
                                                    </Label>
                                                    <Input
                                                        id="lc_date"
                                                        name="lc_date"
                                                        type="date"
                                                        value={lcDate}
                                                        onChange={(e) =>
                                                            setLcDate(
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="seal_number">
                                                        Seal Number
                                                    </Label>
                                                    <Input
                                                        id="seal_number"
                                                        name="seal_number"
                                                        value={sealNumber}
                                                        onChange={(e) =>
                                                            setSealNumber(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Optional"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="goods_value">
                                                        Goods Value
                                                    </Label>
                                                    <Input
                                                        id="goods_value"
                                                        name="goods_value"
                                                        value={
                                                            declaredGoodsValue
                                                        }
                                                        onChange={(e) =>
                                                            setDeclaredGoodsValue(
                                                                e.target.value,
                                                            )
                                                        }
                                                        inputMode="decimal"
                                                        placeholder={
                                                            summary.totalGoodsValue !==
                                                            '0.00'
                                                                ? `Sum of rows ${formatAmount(summary.totalGoodsValue)}`
                                                                : 'Declared cargo value'
                                                        }
                                                    />
                                                    <p className="text-[11px] text-slate-500">
                                                        Leave blank to use the
                                                        sum of goods-row values.
                                                        Not freight revenue.
                                                    </p>
                                                </div>
                                                <div className="space-y-1">
                                                    <SearchablePartySelect
                                                        id="reference_by_party_id"
                                                        name="reference_by_party_id"
                                                        label="Reference By"
                                                        options={
                                                            referenceByOptions
                                                        }
                                                        value={
                                                            referenceByPartyId
                                                        }
                                                        onValueChange={(
                                                            next,
                                                        ) => {
                                                            setReferenceByPartyId(
                                                                next,
                                                            );
                                                            if (next === '') {
                                                                setReferenceByParty(
                                                                    null,
                                                                );
                                                                setReferenceBy(
                                                                    '',
                                                                );
                                                            }
                                                        }}
                                                        onPartyChange={(
                                                            party,
                                                        ) => {
                                                            setReferenceByParty(
                                                                party,
                                                            );
                                                        }}
                                                        searchUrl={
                                                            urls.parties_options
                                                        }
                                                        role="general_vendor"
                                                        roles={[
                                                            'general_vendor',
                                                            'customer',
                                                            'transporter',
                                                        ]}
                                                        createStoreUrl={
                                                            urls.parties_store
                                                        }
                                                        createHref={
                                                            urls.parties_create
                                                        }
                                                        createLabel="Add"
                                                        createRole="customer"
                                                        emptyMessage="No eligible reference parties in this branch."
                                                    />
                                                    {referenceBy &&
                                                    !referenceByPartyId ? (
                                                        <p className="text-[11px] text-muted-foreground">
                                                            Historical text
                                                            reference:{' '}
                                                            {referenceBy}
                                                        </p>
                                                    ) : null}
                                                    <input
                                                        type="hidden"
                                                        name="reference_by"
                                                        value={referenceBy}
                                                    />
                                                </div>
                                            </div>
                                        </LrfSection>
                                    )}
                                </>
                            ) : null}

                            {tripValidationError ? (
                                <div
                                    role="alert"
                                    className="rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-2.5 text-sm text-destructive"
                                    data-testid="ownfleet-trip-validation-error"
                                >
                                    {tripValidationError}
                                </div>
                            ) : null}

                            <LrfActions>
                                <CreateFormDraftClearButton
                                    enabled={mode === 'create'}
                                    onClear={draft.clearDraftAndReload}
                                />
                                <Button
                                    variant="outline"
                                    asChild
                                    className="lrf-btn lrf-btn--outline"
                                >
                                    <Link href={urls.show ?? urls.index}>
                                        Cancel
                                    </Link>
                                </Button>
                                {!isTruckFirstGate &&
                                isOwnVehicle &&
                                mode === 'create' ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="lrf-btn lrf-btn--outline"
                                        onClick={() => {
                                            const todayDate =
                                                lrDate || todayIsoLocal();
                                            const fresh =
                                                emptyOwnFleetPlanningState(
                                                    todayDate,
                                                );
                                            fresh.trip_type =
                                                ownFleetPlanning.trip_type;
                                            if (
                                                selectedVehicle?.last_odometer_km
                                            ) {
                                                fresh.planned_starting_odometer =
                                                    normalizeEditableDecimal(
                                                        selectedVehicle.last_odometer_km,
                                                        1,
                                                    );
                                            }
                                            if (
                                                selectedVehicle?.default_mileage_km_per_liter
                                            ) {
                                                fresh.planned_mileage_km_per_liter =
                                                    normalizeEditableDecimal(
                                                        selectedVehicle.default_mileage_km_per_liter,
                                                        2,
                                                    );
                                            }
                                            setOwnFleetPlanning(fresh);
                                            setRoundTripLegs(
                                                fresh.trip_type === 'round_trip'
                                                    ? createInitialRoundTripLegs(
                                                          todayDate,
                                                      )
                                                    : createInitialOneWayLegs(
                                                          todayDate,
                                                      ),
                                            );
                                            const freshMp =
                                                createInitialMultiPointDraft(
                                                    todayDate,
                                                );
                                            setMultiPointPickups(
                                                freshMp.pickups,
                                            );
                                            setMultiPointDrops(freshMp.drops);
                                            setReferenceByPartyId('');
                                            setReferenceBy('');
                                            setTripValidationError(null);
                                        }}
                                    >
                                        Clear trip
                                    </Button>
                                ) : null}
                                {!isTruckFirstGate ? (
                                    <Button
                                        type="submit"
                                        className={
                                            isOwnVehicle
                                                ? 'trf-head-btn trf-head-btn--solid h-9 px-5'
                                                : 'lrf-btn lrf-btn--brand'
                                        }
                                        disabled={processing}
                                        onClick={handleSaveClick}
                                    >
                                        {isOwnVehicle
                                            ? mode === 'edit'
                                                ? 'Update'
                                                : 'Save'
                                            : 'Save Bilty'}
                                    </Button>
                                ) : null}
                            </LrfActions>
                        </>
                    )}
                </Form>

                <BiltySwitchTripTypeDialog
                    open={pendingTripTypeSwitch !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setPendingTripTypeSwitch(null);
                        }
                    }}
                    current={ownFleetPlanning.trip_type}
                    next={pendingTripTypeSwitch}
                    onConfirm={() => {
                        if (pendingTripTypeSwitch) {
                            performTripTypeSwitch(pendingTripTypeSwitch);
                        }
                    }}
                />

                <BiltySwitchTruckDialog
                    open={pendingVehicleSwitch !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setPendingVehicleSwitch(null);
                        }
                    }}
                    current={selectedVehicle ?? null}
                    next={pendingVehicleSwitch?.option ?? null}
                    onConfirm={() => {
                        if (pendingVehicleSwitch) {
                            applyVehicleSelection(
                                pendingVehicleSwitch.id,
                                pendingVehicleSwitch.option,
                            );
                        }
                        setPendingVehicleSwitch(null);
                    }}
                />

                {payeeCandidateKey &&
                (intendedPayeeType === 'owner' ||
                    intendedPayeeType === 'agency') ? (
                    <PayeeConfirmationDialog
                        open={payeeConfirmOpen}
                        onOpenChange={(next) => {
                            if (!next) {
                                cancelPayeeConfirmation();
                            } else {
                                setPayeeConfirmOpen(true);
                            }
                        }}
                        truckNumber={
                            selectedVehicle?.registration_number ?? '—'
                        }
                        payToType={intendedPayeeType}
                        payeeName={
                            intendedPayeeType === 'owner'
                                ? (selectedVehicle?.owner_name ?? '—')
                                : (agencyPayeeParty?.name ?? '—')
                        }
                        payeeContact={
                            intendedPayeeType === 'agency'
                                ? (agencyPayeeParty?.contact_number ?? null)
                                : null
                        }
                        payee={payeeTdsMeta?.payee ?? null}
                        tdsRateLabel={tdsPreviewLabel}
                        declarationReceived={
                            payeeTdsMeta?.declaration_received ?? null
                        }
                        partyEditUrl={payeeTdsMeta?.party_edit_url ?? null}
                        onRefreshPayee={refreshPayeeTds}
                        onConfirm={() => {
                            if (payeeCandidateKey) {
                                setConfirmedPayeeKey(payeeCandidateKey);
                            }
                            setPayeeConfirmOpen(false);
                            setPayeeGateError(null);
                        }}
                        onCancel={cancelPayeeConfirmation}
                    />
                ) : null}

                {resolvedContext === 'own_fleet' ? (
                    <OwnFleetConfirmationDialog
                        open={confirmOpen}
                        onOpenChange={setConfirmOpen}
                        review={ownFleetConfirmReview}
                        processing={formProcessing}
                        errors={confirmErrors}
                        onConfirm={handleConfirm}
                        secondaryAction={
                            canManageExpenses
                                ? {
                                      label:
                                          mode === 'edit'
                                              ? 'Update & Add Expenses'
                                              : 'Save & Add Expenses',
                                      onClick: handleConfirmAndCreateTrip,
                                  }
                                : undefined
                        }
                    />
                ) : (
                    <BiltyConfirmationDialog
                        open={confirmOpen}
                        onOpenChange={setConfirmOpen}
                        review={biltyReview}
                        payeeCompliance={
                            payeeTdsMeta
                                ? {
                                      tdsPercent:
                                          payeeTdsMeta.applicable_percent ??
                                          null,
                                      declarationReceived:
                                          intendedPayeeType === 'owner'
                                              ? (payeeTdsMeta.declaration_received ??
                                                null)
                                              : null,
                                      panStatus:
                                          payeeTdsMeta.payee?.pan_status ??
                                          null,
                                  }
                                : null
                        }
                        processing={formProcessing}
                        errors={confirmErrors}
                        onConfirm={handleConfirm}
                        secondaryAction={
                            mode === 'create' &&
                            resolvedContext === 'broker' &&
                            canCreateLorryHire
                                ? {
                                      label: 'Save & Create Lorry Hire',
                                      onClick: handleConfirmAndCreateHire,
                                  }
                                : undefined
                        }
                    />
                )}

                {urls.parties_store && headerQuickCreate ? (
                    <QuickCreatePartySheet
                        open={headerQuickCreate !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setHeaderQuickCreate(null);
                            }
                        }}
                        storeUrl={urls.parties_store}
                        role={headerQuickCreate}
                        onCreated={(party) => {
                            setBillingCustomerId(party.id);
                            setHeaderQuickCreate(null);
                        }}
                    />
                ) : null}

                {catalogueQuickCreate ? (
                    <QuickCreateCatalogueSheet
                        open={catalogueQuickCreate !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setCatalogueQuickCreate(null);
                            }
                        }}
                        title={
                            catalogueQuickCreate.kind === 'goods'
                                ? 'Goods Type'
                                : 'Package Type'
                        }
                        usesHsn={catalogueQuickCreate.kind === 'goods'}
                        storeUrl={
                            catalogueQuickCreate.kind === 'goods'
                                ? (urls.goods_types_store ?? '')
                                : (urls.package_types_store ?? '')
                        }
                        onCreated={(item: QuickCreatedCatalogueItem) => {
                            const option = {
                                id: item.id,
                                name: item.name,
                                hsn_code: item.hsn_code ?? null,
                            };
                            if (catalogueQuickCreate.kind === 'goods') {
                                setGoodsTypes((current) => {
                                    if (
                                        current.some(
                                            (entry) => entry.id === item.id,
                                        )
                                    ) {
                                        return current;
                                    }
                                    return [...current, option];
                                });
                                if (catalogueQuickCreate.onCreated) {
                                    catalogueQuickCreate.onCreated(item.id);
                                } else if (catalogueQuickCreate.rowIndex >= 0) {
                                    applyGoodsField(
                                        catalogueQuickCreate.rowIndex,
                                        {
                                            goods_type_id: item.id,
                                            hsn_code: item.hsn_code ?? '',
                                        },
                                        'other',
                                    );
                                }
                            } else {
                                setPackageTypes((current) => {
                                    if (
                                        current.some(
                                            (entry) => entry.id === item.id,
                                        )
                                    ) {
                                        return current;
                                    }
                                    return [...current, option];
                                });
                                if (catalogueQuickCreate.onCreated) {
                                    catalogueQuickCreate.onCreated(item.id);
                                } else if (catalogueQuickCreate.rowIndex >= 0) {
                                    applyGoodsField(
                                        catalogueQuickCreate.rowIndex,
                                        { package_type_id: item.id },
                                        'other',
                                    );
                                }
                            }
                            setCatalogueQuickCreate(null);
                        }}
                    />
                ) : null}

                {stationQuickCreateTarget && urls.stations_store ? (
                    <QuickCreateStationSheet
                        open={stationQuickCreateTarget !== null}
                        onOpenChange={(open) => {
                            if (!open) {
                                setStationQuickCreateTarget(null);
                            }
                        }}
                        storeUrl={urls.stations_store}
                        onCreated={(station: QuickCreatedStation) => {
                            setStations((current) => {
                                if (
                                    current.some(
                                        (entry) => entry.id === station.id,
                                    )
                                ) {
                                    return current;
                                }
                                return [
                                    ...current,
                                    {
                                        id: station.id,
                                        name: station.name,
                                    },
                                ];
                            });
                            stationQuickCreateTarget.onCreated(station.id);
                            setStationQuickCreateTarget(null);
                        }}
                    />
                ) : null}
            </LrfPage>
        </>
    );
}
