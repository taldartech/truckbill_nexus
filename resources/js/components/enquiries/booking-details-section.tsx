import { router } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    Loader2,
    Plus,
    Save,
    Send,
    Truck,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { QuickCreateCatalogueSheet } from '@/components/masters/quick-create-catalogue-sheet';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    computeFreightPreview,
    emptyBiltyGoods,
    goodsRowsToPayload,
    mapGoodsFromReceipt,
    syncGoodsRow,
    type BiltyGoodsFieldSource,
    type BiltyGoodsRow,
} from '@/lib/bilty-goods';
import { FREIGHT_RATE_TYPE_OPTIONS } from '@/lib/freight-rate-type-options';
import { formatInr } from '@/lib/money';
import { parseNumeric } from '@/lib/operational-weight';
import {
    CombinedConversionDialog,
    type CombinedConversionReview,
} from './combined-conversion-dialog';
import { RequestPendingDetailsDialog } from './request-pending-details-dialog';
import type {
    BookingDetailsPayload,
    EnquiryWorkspaceData,
    LorryHireDraftLine,
    QuotationCommContext,
    WorkspaceCapabilities,
    WorkspaceMasterData,
} from './types';

function mapHireLinesToRows(
    lines: LorryHireDraftLine[] | undefined,
    goodsRows: BiltyGoodsRow[],
): BiltyGoodsRow[] {
    return goodsRows.map((goods, idx) => {
        const line = lines?.[idx];
        return {
            ...emptyBiltyGoods(),
            goods_type_id: goods.goods_type_id,
            package_count:
                line?.package_count !== undefined &&
                line?.package_count !== null
                    ? String(line.package_count)
                    : goods.package_count,
            actual_weight:
                line?.actual_weight !== undefined &&
                line?.actual_weight !== null
                    ? String(line.actual_weight)
                    : goods.actual_weight,
            charged_weight:
                line?.charged_weight !== undefined &&
                line?.charged_weight !== null
                    ? String(line.charged_weight)
                    : goods.charged_weight,
            freight_rate_type:
                line?.rate_type || line?.freight_rate_type || 'fixed_amount',
            rate_semantics:
                line?.rate_semantics || goods.rate_semantics || 'weight_mt',
            freight_rate: line?.rate ?? line?.freight_rate ?? '0',
        };
    });
}

function hireLinesToPayload(
    rows: BiltyGoodsRow[],
): Array<Record<string, string>> {
    return rows.map((row) => ({
        rate_type: row.freight_rate_type,
        rate: row.freight_rate,
        rate_semantics: row.rate_semantics,
    }));
}

type AdditionalChargeRow = {
    description: string;
    amount: string;
};

type EwayBillRow = {
    ewb_number: string;
    ewb_date: string;
    valid_until: string;
};

type Props = {
    enquiry: EnquiryWorkspaceData;
    bookingDetails: BookingDetailsPayload;
    masters: WorkspaceMasterData;
    capabilities: WorkspaceCapabilities;
    commContext: QuotationCommContext;
};

const READINESS_LABELS: Record<
    | 'customer_and_goods'
    | 'vehicle_and_driver'
    | 'bilty_freight'
    | 'lorry_hire_freight',
    string
> = {
    customer_and_goods: 'Customer & Goods',
    vehicle_and_driver: 'Vehicle & Driver',
    bilty_freight: 'Bilty Freight',
    lorry_hire_freight: 'Lorry Hire Freight',
};

export function BookingDetailsSection({
    enquiry,
    bookingDetails,
    masters,
    capabilities,
    commContext,
}: Props) {
    const draft = bookingDetails.draft;

    const [lrDate, setLrDate] = useState(
        draft?.lr_date ?? new Date().toISOString().slice(0, 10),
    );
    const [customerPartyId, setCustomerPartyId] = useState(
        draft?.billing_customer_party_id ?? '',
    );
    const [customerName, setCustomerName] = useState(
        enquiry.customer_name ?? enquiry.party_label,
    );
    const [consignorPartyId, setConsignorPartyId] = useState(
        draft?.consignor_party_id ?? '',
    );
    const [consignorName, setConsignorName] = useState(
        enquiry.consignor_name ?? '',
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        draft?.consignee_party_id ?? '',
    );
    const [consigneeName, setConsigneeName] = useState(
        enquiry.consignee_name ?? '',
    );
    const [externalGrNumber, setExternalGrNumber] = useState(
        draft?.external_gr_number ?? '',
    );
    const [clientInvoiceNumber, setClientInvoiceNumber] = useState(
        draft?.client_invoice_number ?? '',
    );
    const [vehicleId, setVehicleId] = useState(draft?.vehicle_id ?? '');
    const [vehicleLabel, setVehicleLabel] = useState('');
    const [driverPartyId, setDriverPartyId] = useState(
        draft?.driver_party_id ?? '',
    );
    const [driverLabel, setDriverLabel] = useState('');

    const [biltyGoods, setBiltyGoods] = useState<BiltyGoodsRow[]>(() =>
        draft?.goods?.length
            ? mapGoodsFromReceipt(draft.goods)
            : [emptyBiltyGoods()],
    );
    const [chargedWeightTouched, setChargedWeightTouched] = useState<boolean[]>(
        [false],
    );

    const [hireGoods, setHireGoods] = useState<BiltyGoodsRow[]>(() => {
        const mappedGoods = draft?.goods?.length
            ? mapGoodsFromReceipt(draft.goods)
            : [emptyBiltyGoods()];
        return mapHireLinesToRows(draft?.lorry_hire_goods_lines, mappedGoods);
    });
    const [hireChargedTouched, setHireChargedTouched] = useState<boolean[]>([
        false,
    ]);

    const [additionalCharges, setAdditionalCharges] = useState<
        AdditionalChargeRow[]
    >(() => draft?.additional_charges ?? []);
    const [ewayBills, setEwayBills] = useState<EwayBillRow[]>(() =>
        (draft?.eway_bills ?? []).map((e) => ({
            ewb_number: e.ewb_number ?? '',
            ewb_date: e.ewb_date ?? '',
            valid_until: e.valid_until ?? '',
        })),
    );

    const [advanceAmount, setAdvanceAmount] = useState(
        draft?.advance_amount ?? '',
    );
    const [tdsOverrideRate, setTdsOverrideRate] = useState(
        draft?.tds_override_rate ?? '',
    );
    const [tdsOverrideRemark, setTdsOverrideRemark] = useState(
        draft?.tds_override_remark ?? '',
    );
    const [lorryHireRemarks, setLorryHireRemarks] = useState(
        draft?.lorry_hire_remarks ?? '',
    );

    const [extraGoodsTypes, setExtraGoodsTypes] = useState<
        { id: string; name: string }[]
    >([]);
    const [extraPackageTypes, setExtraPackageTypes] = useState<
        { id: string; name: string }[]
    >([]);
    const [catalogueQuick, setCatalogueQuick] = useState<{
        kind: 'goods_type' | 'package_type';
        rowIndex: number;
    } | null>(null);

    const [saving, setSaving] = useState(false);
    const [pendingReqOpen, setPendingReqOpen] = useState(false);
    const [convertOpen, setConvertOpen] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const finalizedId = bookingDetails.finalized_quotation?.id ?? '';

    useEffect(() => {
        if (!bookingDetails.draft) {
            return;
        }
        const d = bookingDetails.draft;
        setLrDate(d.lr_date);
        setCustomerPartyId(d.billing_customer_party_id ?? '');
        setConsignorPartyId(d.consignor_party_id ?? '');
        setConsigneePartyId(d.consignee_party_id ?? '');
        setExternalGrNumber(d.external_gr_number ?? '');
        setClientInvoiceNumber(d.client_invoice_number ?? '');
        setVehicleId(d.vehicle_id ?? '');
        setDriverPartyId(d.driver_party_id ?? '');
        const mappedGoods = d.goods.length
            ? mapGoodsFromReceipt(d.goods)
            : [emptyBiltyGoods()];
        setBiltyGoods(mappedGoods);
        setHireGoods(mapHireLinesToRows(d.lorry_hire_goods_lines, mappedGoods));
        setAdditionalCharges(d.additional_charges ?? []);
        setEwayBills(
            (d.eway_bills ?? []).map((e) => ({
                ewb_number: e.ewb_number ?? '',
                ewb_date: e.ewb_date ?? '',
                valid_until: e.valid_until ?? '',
            })),
        );
        setAdvanceAmount(d.advance_amount ?? '');
        setTdsOverrideRate(d.tds_override_rate ?? '');
        setTdsOverrideRemark(d.tds_override_remark ?? '');
        setLorryHireRemarks(d.lorry_hire_remarks ?? '');
    }, [finalizedId, enquiry.status, bookingDetails.draft]);

    useEffect(() => {
        if (!vehicleId) {
            setVehicleLabel('');
            return;
        }
        const match = masters.vehicles.find((v) => v.id === vehicleId);
        if (match) {
            setVehicleLabel(match.registration_number);
        }
    }, [vehicleId, masters.vehicles]);

    useEffect(() => {
        if (!driverPartyId) {
            setDriverLabel('');
            return;
        }
        const match = masters.drivers.find((d) => d.id === driverPartyId);
        if (match) {
            setDriverLabel(match.name);
        }
    }, [driverPartyId, masters.drivers]);

    const allGoodsTypes = useMemo(
        () => [...masters.goods_types, ...extraGoodsTypes],
        [masters.goods_types, extraGoodsTypes],
    );
    const allPackageTypes = useMemo(
        () => [...masters.package_types, ...extraPackageTypes],
        [masters.package_types, extraPackageTypes],
    );
    const goodsTypeOptions: ComboboxOption[] = allGoodsTypes.map((goods) => ({
        id: goods.id,
        label: goods.name,
    }));
    const packageTypeOptions: ComboboxOption[] = allPackageTypes.map(
        (packing) => ({
            id: packing.id,
            label: packing.name,
        }),
    );

    const customerFreightTotal = useMemo(
        () =>
            biltyGoods.reduce((sum, row) => {
                const val = computeFreightPreview(row);
                return sum + (val ?? 0);
            }, 0),
        [biltyGoods],
    );

    const additionalChargesTotal = useMemo(
        () =>
            additionalCharges.reduce((sum, ch) => {
                const amt = parseNumeric(ch.amount);
                return sum + (amt ?? 0);
            }, 0),
        [additionalCharges],
    );

    const transporterFreightTotal = useMemo(
        () =>
            hireGoods.reduce((sum, row) => {
                const val = computeFreightPreview(row);
                return sum + (val ?? 0);
            }, 0),
        [hireGoods],
    );

    const estimatedGrossProfit = customerFreightTotal - transporterFreightTotal;

    const liveReadiness = useMemo(() => {
        const customerOk =
            Boolean(customerPartyId) &&
            Boolean(consignorPartyId) &&
            Boolean(consigneePartyId) &&
            biltyGoods.some(
                (g) =>
                    Boolean(g.goods_type_id) &&
                    (parseNumeric(g.actual_weight) ?? 0) > 0 &&
                    (parseNumeric(g.charged_weight) ?? 0) > 0,
            );
        const vehicleOk = Boolean(vehicleId);
        const biltyFreightOk = !capabilities.view_freight
            ? Boolean(
                  bookingDetails.readiness?.sections.bilty_freight.complete ??
                  bookingDetails.readiness?.sections.bilty_freight.status?.toLowerCase() ===
                      'complete',
              )
            : customerFreightTotal > 0;
        const requireHire =
            bookingDetails.requires_lorry_hire !== false &&
            capabilities.create_lorry_hire;
        const hireFreightOk = !requireHire
            ? true
            : !capabilities.view_freight
              ? Boolean(
                    bookingDetails.readiness?.sections.lorry_hire_freight
                        ?.complete ??
                    bookingDetails.readiness?.sections.lorry_hire_freight?.status?.toLowerCase() ===
                        'complete',
                )
              : transporterFreightTotal > 0;

        return {
            customer_and_goods: customerOk,
            vehicle_and_driver: vehicleOk,
            bilty_freight: biltyFreightOk,
            lorry_hire_freight: hireFreightOk,
            all_ready:
                customerOk &&
                vehicleOk &&
                biltyFreightOk &&
                (!requireHire || hireFreightOk),
        };
    }, [
        customerPartyId,
        consignorPartyId,
        consigneePartyId,
        biltyGoods,
        vehicleId,
        capabilities.view_freight,
        capabilities.create_lorry_hire,
        customerFreightTotal,
        transporterFreightTotal,
        bookingDetails.requires_lorry_hire,
        bookingDetails.readiness?.sections.bilty_freight.complete,
        bookingDetails.readiness?.sections.bilty_freight.status,
        bookingDetails.readiness?.sections.lorry_hire_freight?.complete,
        bookingDetails.readiness?.sections.lorry_hire_freight?.status,
    ]);

    const buildDraftPayload = () => ({
        lr_date: lrDate,
        billing_customer_party_id: customerPartyId,
        consignor_party_id: consignorPartyId,
        consignee_party_id: consigneePartyId,
        external_gr_number: externalGrNumber,
        client_invoice_number: clientInvoiceNumber,
        vehicle_id: vehicleId,
        driver_party_id: driverPartyId,
        goods: goodsRowsToPayload(biltyGoods),
        eway_bills: ewayBills.filter((e) => e.ewb_number.trim() !== ''),
        additional_charges: additionalCharges.filter(
            (c) =>
                c.description.trim() !== '' &&
                (parseNumeric(c.amount) ?? 0) > 0,
        ),
        lorry_hire_goods_lines: hireLinesToPayload(hireGoods),
        advance_amount: advanceAmount,
        tds_override_rate: tdsOverrideRate,
        tds_override_remark: tdsOverrideRemark,
        lorry_hire_remarks: lorryHireRemarks,
    });

    const handleSaveDraft = () => {
        if (!masters.urls.booking_details_update) {
            return;
        }
        setSaving(true);
        setErrorMessage(null);

        router.patch(masters.urls.booking_details_update, buildDraftPayload(), {
            preserveScroll: true,
            onSuccess: () => {
                setSaving(false);
            },
            onError: (errors) => {
                setSaving(false);
                const first = Object.values(errors)[0];
                setErrorMessage(
                    typeof first === 'string'
                        ? first
                        : 'Could not save booking details.',
                );
            },
        });
    };

    const updateBiltyGoodsRow = (
        index: number,
        patch: Partial<BiltyGoodsRow>,
        source: BiltyGoodsFieldSource,
    ) => {
        setBiltyGoods((prev) => {
            const nextRows = prev.map((row, idx) =>
                idx === index
                    ? syncGoodsRow(
                          row,
                          patch,
                          source,
                          chargedWeightTouched[idx] ?? false,
                      )
                    : row,
            );
            const updated = nextRows[index];
            if (
                updated &&
                (patch.actual_weight !== undefined ||
                    patch.charged_weight !== undefined ||
                    patch.package_count !== undefined)
            ) {
                setHireGoods((prevHire) =>
                    prevHire.map((hRow, hIdx) =>
                        hIdx === index
                            ? {
                                  ...hRow,
                                  actual_weight: updated.actual_weight,
                                  charged_weight:
                                      hireChargedTouched[hIdx] === true
                                          ? hRow.charged_weight
                                          : updated.charged_weight,
                                  package_count: updated.package_count,
                              }
                            : hRow,
                    ),
                );
            }
            return nextRows;
        });
    };

    const updateHireGoodsRow = (
        index: number,
        patch: Partial<BiltyGoodsRow>,
        source: BiltyGoodsFieldSource,
    ) => {
        setHireGoods((prev) =>
            prev.map((row, idx) =>
                idx === index
                    ? syncGoodsRow(
                          row,
                          patch,
                          source,
                          hireChargedTouched[idx] ?? false,
                      )
                    : row,
            ),
        );
    };

    if (bookingDetails.visible === false || !bookingDetails.draft) {
        return null;
    }

    const requireLorryHire =
        bookingDetails.requires_lorry_hire !== false &&
        capabilities.create_lorry_hire;
    const canConvert =
        liveReadiness.all_ready &&
        capabilities.convert &&
        capabilities.create_bilty &&
        capabilities.broker_entitled &&
        (!requireLorryHire || capabilities.create_lorry_hire);

    const effectiveTdsPercent =
        tdsOverrideRate.trim() !== ''
            ? tdsOverrideRate.trim()
            : (bookingDetails.tds_preview?.tds_percent ?? '0');

    const firstBiltyGoods = biltyGoods[0];
    const firstGoodsTypeName =
        allGoodsTypes.find((g) => g.id === firstBiltyGoods?.goods_type_id)
            ?.name ?? 'Goods';

    const conversionReview: CombinedConversionReview = {
        customerName:
            customerName ||
            masters.customers.find((c) => c.id === customerPartyId)?.name ||
            'Customer',
        consignorName:
            consignorName ||
            masters.consignors.find((c) => c.id === consignorPartyId)?.name ||
            'Consignor',
        consigneeName:
            consigneeName ||
            masters.consignees.find((c) => c.id === consigneePartyId)?.name ||
            'Consignee',
        vehicleLabel: vehicleLabel || 'Market Vehicle',
        driverLabel: driverLabel,
        weightsSummary: `${firstGoodsTypeName} · ${firstBiltyGoods?.actual_weight || '0'} MT Actual / ${firstBiltyGoods?.charged_weight || '0'} MT Charged`,
        customerFreightTotal,
        additionalChargesTotal,
        transporterName:
            bookingDetails.finalized_quotation?.transporter_name ??
            bookingDetails.finalized_transporter?.name ??
            'Transporter',
        payeeName:
            bookingDetails.payee?.name ??
            bookingDetails.payee?.payee_name ??
            'Agency Payee',
        transporterFreightTotal,
        tdsPercent: effectiveTdsPercent,
        estimatedGrossProfit,
        canViewFreight: capabilities.view_freight,
        bookingDetailsPayload: buildDraftPayload(),
    };

    return (
        <section
            id="booking-details"
            className="space-y-5 rounded-xl border bg-card p-5"
        >
            <div className="flex flex-wrap items-start justify-between gap-3 border-b pb-4">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="text-base font-semibold">
                            Booking Details
                        </h2>
                        <Badge variant="outline">
                            Finalized:{' '}
                            {bookingDetails.finalized_quotation
                                ?.transporter_name ?? 'Transporter'}
                        </Badge>
                    </div>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        Prefilled from Enquiry, Customer Master, and Finalized
                        Quotation. Complete pending fields to{' '}
                        {requireLorryHire
                            ? 'create Bilty & Lorry Hire together'
                            : 'create the Bilty'}
                        .
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {capabilities.request_booking_details &&
                    masters.urls.pending_details_requests_store ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setPendingReqOpen(true)}
                        >
                            <Send className="mr-1.5 size-3.5" />
                            Request Pending Details
                        </Button>
                    ) : null}

                    {capabilities.edit ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={saving}
                            onClick={handleSaveDraft}
                        >
                            {saving ? (
                                <Loader2 className="mr-1.5 size-3.5 animate-spin" />
                            ) : (
                                <Save className="mr-1.5 size-3.5" />
                            )}
                            Save Details
                        </Button>
                    ) : null}

                    <Button
                        type="button"
                        size="sm"
                        disabled={!canConvert}
                        onClick={() => setConvertOpen(true)}
                    >
                        <Truck className="mr-1.5 size-3.5" />
                        {requireLorryHire
                            ? 'Create Bilty & Lorry Hire'
                            : 'Create Bilty'}
                    </Button>
                </div>
            </div>

            {errorMessage ? (
                <div className="rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-sm text-destructive">
                    {errorMessage}
                </div>
            ) : null}

            {/* Booking Readiness Indicator (§36) */}
            <div className="grid gap-2 rounded-lg border bg-muted/25 p-3 sm:grid-cols-2 lg:grid-cols-4">
                {(
                    Object.keys(READINESS_LABELS) as Array<
                        keyof typeof READINESS_LABELS
                    >
                )
                    .filter(
                        (key) =>
                            key !== 'lorry_hire_freight' || requireLorryHire,
                    )
                    .map((key) => {
                        const ok = liveReadiness[key];
                        return (
                            <div
                                key={key}
                                className="flex items-center justify-between rounded-md border bg-background px-3 py-2 text-xs"
                            >
                                <span className="font-medium">
                                    {READINESS_LABELS[key]}
                                </span>
                                {ok ? (
                                    <span className="inline-flex items-center gap-1 font-medium text-emerald-700">
                                        <CheckCircle2 className="size-3.5" />
                                        Complete
                                    </span>
                                ) : (
                                    <span className="inline-flex items-center gap-1 font-medium text-amber-700">
                                        <AlertCircle className="size-3.5" />
                                        Pending
                                    </span>
                                )}
                            </div>
                        );
                    })}
            </div>

            {/* Customer, Consignor, Consignee & Booking Metadata */}
            <div className="space-y-3 rounded-lg border p-4">
                <h3 className="text-sm font-semibold">
                    1. Customer & Parties (Bilty)
                </h3>
                <div className="grid gap-4 md:grid-cols-3">
                    <SearchablePartySelect
                        id="bd-billing-customer"
                        name="billing_customer_party_id"
                        label="Billing Customer"
                        role="customer"
                        createRole="customer"
                        options={masters.customers}
                        searchUrl={masters.urls.parties_options}
                        createStoreUrl={masters.urls.parties_store}
                        value={customerPartyId}
                        onValueChange={setCustomerPartyId}
                        onPartyChange={(p: PartyOption | null) =>
                            setCustomerName(p?.name ?? '')
                        }
                        required
                    />
                    <SearchablePartySelect
                        id="bd-consignor"
                        name="consignor_party_id"
                        label="Consignor"
                        role="consignor"
                        createRole="consignor"
                        options={masters.consignors}
                        searchUrl={masters.urls.parties_options}
                        createStoreUrl={masters.urls.parties_store}
                        value={consignorPartyId}
                        onValueChange={setConsignorPartyId}
                        onPartyChange={(p: PartyOption | null) =>
                            setConsignorName(p?.name ?? '')
                        }
                        required
                    />
                    <SearchablePartySelect
                        id="bd-consignee"
                        name="consignee_party_id"
                        label="Consignee"
                        role="consignee"
                        createRole="consignee"
                        options={masters.consignees}
                        searchUrl={masters.urls.parties_options}
                        createStoreUrl={masters.urls.parties_store}
                        value={consigneePartyId}
                        onValueChange={setConsigneePartyId}
                        onPartyChange={(p: PartyOption | null) =>
                            setConsigneeName(p?.name ?? '')
                        }
                        required
                    />
                </div>
                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="space-y-1">
                        <Label htmlFor="bd-lr-date">Bilty Date</Label>
                        <Input
                            id="bd-lr-date"
                            type="date"
                            value={lrDate}
                            onChange={(e) => setLrDate(e.target.value)}
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="bd-ext-gr">External GR No.</Label>
                        <Input
                            id="bd-ext-gr"
                            value={externalGrNumber}
                            onChange={(e) =>
                                setExternalGrNumber(e.target.value)
                            }
                            placeholder="Optional"
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="bd-client-inv">
                            Client Invoice No.
                        </Label>
                        <Input
                            id="bd-client-inv"
                            value={clientInvoiceNumber}
                            onChange={(e) =>
                                setClientInvoiceNumber(e.target.value)
                            }
                            placeholder="Optional"
                        />
                    </div>
                </div>
            </div>

            {/* Market Vehicle & Temporary Driver */}
            <div className="space-y-3 rounded-lg border p-4">
                <h3 className="text-sm font-semibold">
                    2. Vehicle & Driver (Broker Market Vehicle)
                </h3>
                <div className="grid gap-4 md:grid-cols-2">
                    <SearchableVehicleSelect
                        id="bd-vehicle"
                        name="vehicle_id"
                        label="Market Truck / Vehicle"
                        ownership="market"
                        defaultOwnership="market"
                        allowMarketQuickCreate
                        allowOwnQuickCreate={false}
                        options={masters.vehicles}
                        searchUrl={masters.urls.vehicles_options}
                        createStoreUrl={masters.urls.vehicles_store}
                        partiesOptionsUrl={masters.urls.parties_options}
                        partiesStoreUrl={masters.urls.parties_store}
                        vehicleCatalogues={masters.vehicle_quick_create}
                        value={vehicleId}
                        onValueChange={(
                            val: string,
                            opt: VehicleSelectOption | null,
                        ) => {
                            setVehicleId(val);
                            setVehicleLabel(opt?.registration_number ?? '');
                        }}
                        required
                    />
                    <SearchablePartySelect
                        id="bd-driver"
                        name="driver_party_id"
                        label="Driver (Temporary Driver)"
                        role="driver"
                        driverModule="broker"
                        createRole="driver"
                        options={masters.drivers}
                        searchUrl={masters.urls.parties_options}
                        createStoreUrl={masters.urls.parties_store}
                        value={driverPartyId}
                        onValueChange={setDriverPartyId}
                        onPartyChange={(p: PartyOption | null) =>
                            setDriverLabel(p?.name ?? '')
                        }
                    />
                </div>
            </div>

            {/* Goods, Customer Freight, Additional Charges & E-Way Bills */}
            <div className="space-y-3 rounded-lg border p-4">
                <h3 className="text-sm font-semibold">
                    3. Goods, Weights & Customer Freight (Receivable)
                </h3>

                {biltyGoods.map((row, idx) => (
                    <div
                        key={idx}
                        className="grid gap-3 rounded-md border bg-muted/20 p-3 sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <SearchableCombobox
                            id={`bd-goods-type-${idx}`}
                            name={`bd_goods_type_${idx}`}
                            label="Goods Type"
                            options={goodsTypeOptions}
                            value={row.goods_type_id}
                            onValueChange={(next) =>
                                updateBiltyGoodsRow(
                                    idx,
                                    { goods_type_id: next },
                                    'other',
                                )
                            }
                            emptyMessage="No goods types available."
                            addAction={
                                masters.urls.goods_types_store
                                    ? {
                                          label: 'Add',
                                          onClick: () =>
                                              setCatalogueQuick({
                                                  kind: 'goods_type',
                                                  rowIndex: idx,
                                              }),
                                      }
                                    : undefined
                            }
                        />

                        <div className="space-y-1">
                            <Label htmlFor={`bd-goods-desc-${idx}`}>
                                Goods Description
                            </Label>
                            <Input
                                id={`bd-goods-desc-${idx}`}
                                value={row.goods_description}
                                onChange={(e) =>
                                    updateBiltyGoodsRow(
                                        idx,
                                        { goods_description: e.target.value },
                                        'other',
                                    )
                                }
                            />
                        </div>

                        <SearchableCombobox
                            id={`bd-package-type-${idx}`}
                            name={`bd_package_type_${idx}`}
                            label="Package Type"
                            options={packageTypeOptions}
                            value={row.package_type_id}
                            onValueChange={(next) =>
                                updateBiltyGoodsRow(
                                    idx,
                                    { package_type_id: next },
                                    'other',
                                )
                            }
                            placeholder="Search and select package type..."
                            emptyMessage="No package types available."
                            addAction={
                                masters.urls.package_types_store
                                    ? {
                                          label: 'Add',
                                          onClick: () =>
                                              setCatalogueQuick({
                                                  kind: 'package_type',
                                                  rowIndex: idx,
                                              }),
                                      }
                                    : undefined
                            }
                        />

                        <div className="space-y-1">
                            <Label htmlFor={`bd-units-${idx}`}>Units</Label>
                            <Input
                                id={`bd-units-${idx}`}
                                type="number"
                                min="1"
                                value={row.package_count}
                                onChange={(e) =>
                                    updateBiltyGoodsRow(
                                        idx,
                                        { package_count: e.target.value },
                                        'package_count',
                                    )
                                }
                            />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor={`bd-actual-wt-${idx}`}>
                                Actual Weight (MT)
                            </Label>
                            <Input
                                id={`bd-actual-wt-${idx}`}
                                type="number"
                                step="0.001"
                                min="0.001"
                                value={row.actual_weight}
                                onChange={(e) =>
                                    updateBiltyGoodsRow(
                                        idx,
                                        { actual_weight: e.target.value },
                                        'actual_weight',
                                    )
                                }
                            />
                        </div>

                        <div className="space-y-1">
                            <Label htmlFor={`bd-charged-wt-${idx}`}>
                                Charged Weight (MT)
                            </Label>
                            <Input
                                id={`bd-charged-wt-${idx}`}
                                type="number"
                                step="0.001"
                                min="0.001"
                                value={row.charged_weight}
                                onChange={(e) => {
                                    setChargedWeightTouched((prev) =>
                                        prev.map((v, i) =>
                                            i === idx ? true : v,
                                        ),
                                    );
                                    updateBiltyGoodsRow(
                                        idx,
                                        { charged_weight: e.target.value },
                                        'charged_weight',
                                    );
                                }}
                            />
                        </div>

                        {capabilities.view_freight ? (
                            <>
                                <div className="space-y-1">
                                    <Label htmlFor={`bd-cust-rate-type-${idx}`}>
                                        Customer Rate Type
                                    </Label>
                                    <select
                                        id={`bd-cust-rate-type-${idx}`}
                                        value={row.freight_rate_type}
                                        onChange={(e) =>
                                            updateBiltyGoodsRow(
                                                idx,
                                                {
                                                    freight_rate_type:
                                                        e.target.value,
                                                },
                                                'other',
                                            )
                                        }
                                        className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    >
                                        {FREIGHT_RATE_TYPE_OPTIONS.map((o) => (
                                            <option
                                                key={o.value}
                                                value={o.value}
                                            >
                                                {o.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className="space-y-1">
                                    <Label htmlFor={`bd-cust-rate-${idx}`}>
                                        Customer Freight Rate
                                    </Label>
                                    <Input
                                        id={`bd-cust-rate-${idx}`}
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value={row.freight_rate}
                                        onChange={(e) =>
                                            updateBiltyGoodsRow(
                                                idx,
                                                {
                                                    freight_rate:
                                                        e.target.value,
                                                },
                                                'other',
                                            )
                                        }
                                        placeholder="Enter Customer Rate"
                                    />
                                </div>
                            </>
                        ) : null}
                    </div>
                ))}

                {capabilities.view_freight ? (
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <Label>Additional Charges (Optional)</Label>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setAdditionalCharges((prev) => [
                                            ...prev,
                                            { description: '', amount: '' },
                                        ])
                                    }
                                >
                                    <Plus className="mr-1 size-3" /> Add Charge
                                </Button>
                            </div>
                            {additionalCharges.map((ch, idx) => (
                                <div key={idx} className="flex gap-2">
                                    <Input
                                        placeholder="Description"
                                        value={ch.description}
                                        onChange={(e) =>
                                            setAdditionalCharges((prev) =>
                                                prev.map((row, i) =>
                                                    i === idx
                                                        ? {
                                                              ...row,
                                                              description:
                                                                  e.target
                                                                      .value,
                                                          }
                                                        : row,
                                                ),
                                            )
                                        }
                                    />
                                    <Input
                                        type="number"
                                        step="0.01"
                                        placeholder="Amount"
                                        className="w-32"
                                        value={ch.amount}
                                        onChange={(e) =>
                                            setAdditionalCharges((prev) =>
                                                prev.map((row, i) =>
                                                    i === idx
                                                        ? {
                                                              ...row,
                                                              amount: e.target
                                                                  .value,
                                                          }
                                                        : row,
                                                ),
                                            )
                                        }
                                    />
                                </div>
                            ))}
                        </div>

                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <Label>E-Way Bills (Optional)</Label>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setEwayBills((prev) => [
                                            ...prev,
                                            {
                                                ewb_number: '',
                                                ewb_date: lrDate,
                                                valid_until: lrDate,
                                            },
                                        ])
                                    }
                                >
                                    <Plus className="mr-1 size-3" /> Add EWB
                                </Button>
                            </div>
                            {ewayBills.map((ewb, idx) => (
                                <div
                                    key={idx}
                                    className="grid grid-cols-3 gap-2"
                                >
                                    <Input
                                        placeholder="EWB Number"
                                        value={ewb.ewb_number}
                                        onChange={(e) =>
                                            setEwayBills((prev) =>
                                                prev.map((row, i) =>
                                                    i === idx
                                                        ? {
                                                              ...row,
                                                              ewb_number:
                                                                  e.target
                                                                      .value,
                                                          }
                                                        : row,
                                                ),
                                            )
                                        }
                                    />
                                    <Input
                                        type="date"
                                        value={ewb.ewb_date}
                                        onChange={(e) =>
                                            setEwayBills((prev) =>
                                                prev.map((row, i) =>
                                                    i === idx
                                                        ? {
                                                              ...row,
                                                              ewb_date:
                                                                  e.target
                                                                      .value,
                                                          }
                                                        : row,
                                                ),
                                            )
                                        }
                                    />
                                    <Input
                                        type="date"
                                        value={ewb.valid_until}
                                        onChange={(e) =>
                                            setEwayBills((prev) =>
                                                prev.map((row, i) =>
                                                    i === idx
                                                        ? {
                                                              ...row,
                                                              valid_until:
                                                                  e.target
                                                                      .value,
                                                          }
                                                        : row,
                                                ),
                                            )
                                        }
                                    />
                                </div>
                            ))}
                        </div>
                    </div>
                ) : null}
            </div>

            {/* Lorry Hire Details & Financial Summary (requires purchased add-on) */}
            {requireLorryHire && capabilities.view_freight ? (
                <div className="space-y-4 rounded-lg border p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-sm font-semibold">
                            4. Lorry Hire Details (Payable to Finalized
                            Transporter)
                        </h3>
                        <span className="text-xs text-muted-foreground">
                            Agency Payee (Inherited):{' '}
                            <strong>
                                {bookingDetails.payee?.name ??
                                    bookingDetails.payee?.payee_name}
                            </strong>
                        </span>
                    </div>

                    {hireGoods.map((row, idx) => (
                        <div
                            key={idx}
                            className="grid gap-3 rounded-md border bg-muted/20 p-3 sm:grid-cols-2 lg:grid-cols-4"
                        >
                            <div className="space-y-1">
                                <Label htmlFor={`bd-hire-rate-type-${idx}`}>
                                    Transporter Rate Type
                                </Label>
                                <select
                                    id={`bd-hire-rate-type-${idx}`}
                                    value={row.freight_rate_type}
                                    onChange={(e) =>
                                        updateHireGoodsRow(
                                            idx,
                                            {
                                                freight_rate_type:
                                                    e.target.value,
                                            },
                                            'other',
                                        )
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                >
                                    {FREIGHT_RATE_TYPE_OPTIONS.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor={`bd-hire-rate-${idx}`}>
                                    Agreed Transporter Rate
                                </Label>
                                <Input
                                    id={`bd-hire-rate-${idx}`}
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={row.freight_rate}
                                    onChange={(e) =>
                                        updateHireGoodsRow(
                                            idx,
                                            { freight_rate: e.target.value },
                                            'other',
                                        )
                                    }
                                />
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor={`bd-hire-actual-${idx}`}>
                                    Actual Weight (MT)
                                </Label>
                                <Input
                                    id={`bd-hire-actual-${idx}`}
                                    type="number"
                                    step="0.001"
                                    min="0.001"
                                    value={row.actual_weight}
                                    onChange={(e) =>
                                        updateHireGoodsRow(
                                            idx,
                                            { actual_weight: e.target.value },
                                            'actual_weight',
                                        )
                                    }
                                />
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor={`bd-hire-charged-${idx}`}>
                                    Charged Weight (MT)
                                </Label>
                                <Input
                                    id={`bd-hire-charged-${idx}`}
                                    type="number"
                                    step="0.001"
                                    min="0.001"
                                    value={row.charged_weight}
                                    onChange={(e) => {
                                        setHireChargedTouched((prev) =>
                                            prev.map((v, i) =>
                                                i === idx ? true : v,
                                            ),
                                        );
                                        updateHireGoodsRow(
                                            idx,
                                            { charged_weight: e.target.value },
                                            'charged_weight',
                                        );
                                    }}
                                />
                            </div>
                        </div>
                    ))}

                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="space-y-1">
                            <Label htmlFor="bd-advance-amount">
                                Expected Advance (Info)
                            </Label>
                            <Input
                                id="bd-advance-amount"
                                type="number"
                                step="0.01"
                                min="0"
                                value={advanceAmount}
                                onChange={(e) =>
                                    setAdvanceAmount(e.target.value)
                                }
                                placeholder="0.00"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="bd-tds-override">
                                TDS % Override (Optional)
                            </Label>
                            <Input
                                id="bd-tds-override"
                                type="number"
                                step="0.01"
                                min="0"
                                max="100"
                                disabled={!capabilities.override_tds}
                                value={tdsOverrideRate}
                                onChange={(e) =>
                                    setTdsOverrideRate(e.target.value)
                                }
                                placeholder={`Default ${bookingDetails.tds_preview?.tds_percent ?? '0'}%`}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="bd-hire-remarks">
                                Lorry Hire Remarks
                            </Label>
                            <Input
                                id="bd-hire-remarks"
                                value={lorryHireRemarks}
                                onChange={(e) =>
                                    setLorryHireRemarks(e.target.value)
                                }
                            />
                        </div>
                    </div>

                    {tdsOverrideRate.trim() !== '' ? (
                        <div className="space-y-1">
                            <Label htmlFor="bd-tds-remark">
                                TDS Override Reason (Required when overridden)
                            </Label>
                            <textarea
                                id="bd-tds-remark"
                                rows={2}
                                value={tdsOverrideRemark}
                                onChange={(e) =>
                                    setTdsOverrideRemark(e.target.value)
                                }
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </div>
                    ) : null}

                    {/* Compact Financial Summary (§38) */}
                    <div className="grid gap-3 rounded-lg border bg-muted/30 p-3 text-sm sm:grid-cols-2 lg:grid-cols-5">
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Customer Freight
                            </div>
                            <div className="font-semibold">
                                {formatInr(customerFreightTotal)}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Additional Charges
                            </div>
                            <div className="font-medium">
                                {formatInr(additionalChargesTotal)}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Transporter Freight
                            </div>
                            <div className="font-semibold">
                                {formatInr(transporterFreightTotal)}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Applicable TDS
                            </div>
                            <div className="font-medium">
                                {effectiveTdsPercent}%
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Est. Gross Profit / Loss
                            </div>
                            <div
                                className={
                                    estimatedGrossProfit >= 0
                                        ? 'font-bold text-emerald-700'
                                        : 'font-bold text-destructive'
                                }
                            >
                                {formatInr(estimatedGrossProfit)}
                            </div>
                        </div>
                    </div>
                </div>
            ) : null}

            {catalogueQuick &&
            (catalogueQuick.kind === 'goods_type'
                ? masters.urls.goods_types_store
                : masters.urls.package_types_store) ? (
                <QuickCreateCatalogueSheet
                    open
                    onOpenChange={(open) => {
                        if (!open) {
                            setCatalogueQuick(null);
                        }
                    }}
                    storeUrl={
                        catalogueQuick.kind === 'goods_type'
                            ? (masters.urls.goods_types_store ?? '')
                            : (masters.urls.package_types_store ?? '')
                    }
                    title={
                        catalogueQuick.kind === 'goods_type'
                            ? 'Goods Type'
                            : 'Package Type'
                    }
                    onCreated={(created) => {
                        if (catalogueQuick.kind === 'goods_type') {
                            setExtraGoodsTypes((prev) =>
                                prev.some((item) => item.id === created.id)
                                    ? prev
                                    : [...prev, created],
                            );
                            updateBiltyGoodsRow(
                                catalogueQuick.rowIndex,
                                { goods_type_id: created.id },
                                'other',
                            );
                        } else {
                            setExtraPackageTypes((prev) =>
                                prev.some((item) => item.id === created.id)
                                    ? prev
                                    : [...prev, created],
                            );
                            updateBiltyGoodsRow(
                                catalogueQuick.rowIndex,
                                { package_type_id: created.id },
                                'other',
                            );
                        }
                        setCatalogueQuick(null);
                    }}
                />
            ) : null}

            {masters.urls.pending_details_requests_store ? (
                <RequestPendingDetailsDialog
                    open={pendingReqOpen}
                    onOpenChange={setPendingReqOpen}
                    enquiry={enquiry}
                    bookingDetails={bookingDetails}
                    commContext={commContext}
                    storeUrl={masters.urls.pending_details_requests_store}
                />
            ) : null}

            {masters.urls.convert ? (
                <CombinedConversionDialog
                    open={convertOpen}
                    onOpenChange={setConvertOpen}
                    enquiry={enquiry}
                    convertUrl={masters.urls.convert}
                    review={conversionReview}
                    includeLorryHire={requireLorryHire}
                />
            ) : null}
        </section>
    );
}
