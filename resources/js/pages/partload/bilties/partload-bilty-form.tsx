import { Head, Link, router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { GoodsHsnField } from '@/components/bilty/goods-hsn-field';
import {
    GstPayableByFields,
    gstPayableByLabel,
} from '@/components/bilty/gst-payable-by-fields';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { EwaybillLookup } from '@/components/ewaybill/ewaybill-lookup';
import InputError from '@/components/input-error';
import {
    QuickCreateCatalogueSheet,
    type QuickCreatedCatalogueItem,
} from '@/components/masters/quick-create-catalogue-sheet';
import {
    PartloadBiltyConfirmationDialog,
    type PartloadBiltyConfirmationReview,
} from '@/components/partload/partload-bilty-confirmation-dialog';
import { SearchableBankCashSelect } from '@/components/searchable-bank-cash-select';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { NumericInput } from '@/components/numeric-input';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    formatResolvedCharge,
    isPercentageCharge,
    PARTY_CHARGE_FIELDS,
    resolvePartyCharge,
    type PartyChargeFieldKey,
} from '@/lib/party-charge-defaults';
import {
    isUnitsRequired,
    packageCountError,
    type BiltyGoodsFieldSource,
    type BiltyGoodsRow,
} from '@/lib/bilty-goods';
import { formatDisplayDate, todayIsoDate } from '@/lib/dates';
import {
    formatAmount,
    formatQuantity,
    formatRate,
    formatWeightKg,
} from '@/lib/display-format';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';

/** Partload Frt. Type labels (approved bilty spec); values match FreightRateType. */
const PARTLOAD_FREIGHT_TYPE_OPTIONS = [
    { value: 'fixed_amount', label: 'Fixed' },
    { value: 'per_charged_weight', label: 'Charged Weight' },
    { value: 'per_actual_weight', label: 'Actual Weight' },
    { value: 'per_package_unit', label: 'Package' },
] as const;
import {
    formatFixed,
    normalizeEditableDecimal,
    parseNumeric,
} from '@/lib/operational-weight';
import {
    computePartloadFreightPreview,
    emptyPartloadBiltyGoods,
    mapPartloadGoodsFromReceipt,
    partloadGoodsRowsToPayload,
    syncPartloadGoodsRow,
} from '@/lib/partload-bilty-goods';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import {
    fetchSelectedPartyOption,
    findOptionById,
} from '@/lib/create-form-draft-options';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import {
    PartloadBiltyFormActions,
    PartloadBiltyFormPage,
    PartloadBiltyFormSection,
    PartloadBiltySubPanel,
    PartloadPartyMeta,
} from '@/pages/partload/bilties/partload-bilty-form-sections';

type Option = { value: string; label: string };
type NamedOption = {
    id: string;
    name: string;
    hsn_code?: string | null;
    city?: string | null;
    state?: string | null;
};

type EwbRow = {
    ewb_number: string;
    ewb_date: string;
    valid_until: string;
};

type ChargeRow = {
    description: string;
    amount: string;
};

type PartloadBiltyCreateDraft = {
    numberMode: 'auto' | 'manual';
    lrNumber: string;
    lrDate: string;
    paymentTerm: string;
    fromStationId: string;
    toStationId: string;
    consignorPartyId: string;
    consigneePartyId: string;
    goods: BiltyGoodsRow[];
    biltyCharge: string;
    surcharge: string;
    handlingCharge: string;
    riskDdCharge: string;
    cartage: string;
    cartageType: string;
    cartageAccountId: string;
    addonCharges: ChargeRow[];
    gstLiabilityBy: string;
    gstPayableBySelection: string;
    gstPayableByPartyId: string;
    lessAdvanceReceived: string;
    advancePaymentMode: string;
    externalGrNumber: string;
    clientInvoiceNumber: string;
    clientReferenceNumber: string;
    lcNumber: string;
    lcDate: string;
    sealNumber: string;
    goodsValue: string;
    deliveryAt: string;
    ewayBills: EwbRow[];
};

type BiltyDetail = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    status: string;
    from_station_id: string | null;
    to_station_id: string | null;
    consignor_party_id: string | null;
    consignee_party_id: string | null;
    billing_customer_party_id: string | null;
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
    freight_payment_term?: string | null;
    gst_liability_by?: string | null;
    gst_payable_by_selection?: string | null;
    gst_payable_by_party_id?: string | null;
    gst_payable_by_party_name?: string | null;
    less_advance_received?: string | null;
    advance_payment_mode?: string | null;
    cartage_type?: string | null;
    cartage_account_id?: string | null;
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

export type PartloadBiltyFormProps = {
    mode: 'create' | 'edit';
    bilty: BiltyDetail | null;
    suggestedLrNumber?: string | null;
    formOptions: {
        rateTypeOptions: Option[];
        consignors: PartyOption[];
        consignees: PartyOption[];
        stations: NamedOption[];
        goodsTypes: NamedOption[];
        packageTypes: NamedOption[];
        gstPayableBy?: {
            applicable: boolean;
            options: Array<{ value: string; label: string }>;
        };
        bankCashAccounts?: Array<{
            id: string;
            name: string;
            account_type: string;
        }>;
    };
    gstSettings: {
        gst_rate_percent: number;
        gst_exemption_limit: number;
    };
    paymentTermOptions: Option[];
    gstLiabilityOptions: Option[];
    permissions?: {
        can_view_freight?: boolean;
        can_create_masters?: boolean;
        can_quick_create_stations?: boolean;
        can_quick_create_catalogues?: boolean;
    };
    urls: {
        index: string;
        store?: string;
        update?: string;
        show?: string;
        parties_options?: string | null;
        parties_create?: string | null;
        parties_store?: string | null;
        goods_types_store?: string | null;
        package_types_store?: string | null;
        stations_store?: string | null;
    };
};

const NAMED_CHARGE_DESCRIPTIONS = {
    bilty_charge: 'Bilty Charge',
    surcharge: 'Surcharge',
    handling_charge: 'Handling Charge',
    risk_dd_charge: 'Risk / Door Delivery',
    cartage: 'Cartage',
} as const;

const ADVANCE_MODE_LABEL: Record<string, string> = {
    cash: 'Cash',
    bank: 'Bank',
};

type BiltyComparable = Record<string, string>;

const BILTY_COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'lrDate', label: 'Bilty Date' },
    { key: 'paymentTerm', label: 'Payment Term' },
    { key: 'fromStation', label: 'From Station' },
    { key: 'toStation', label: 'To Station' },
    { key: 'consignor', label: 'Consignor' },
    { key: 'consignee', label: 'Consignee' },
    { key: 'gstLiability', label: 'GST Liability' },
    { key: 'gstPayableBy', label: 'GST Payable By' },
    { key: 'grNumber', label: 'GR No.' },
    { key: 'clientInvoiceNumber', label: 'Client Invoice No.' },
    { key: 'clientReferenceNumber', label: 'Client Reference Number' },
    { key: 'lcNumber', label: 'LC Number' },
    { key: 'lcDate', label: 'LC Date' },
    { key: 'sealNumber', label: 'Seal Number' },
    { key: 'declaredValue', label: 'Declared Value' },
    { key: 'deliveryAt', label: 'Delivery At' },
    { key: 'ewayBills', label: 'E-Way Bills' },
    { key: 'charges', label: 'Additional Charges' },
    { key: 'advance', label: 'Less Advance Received' },
    { key: 'freight', label: 'Freight' },
    { key: 'gstAmount', label: 'GST Amount' },
    { key: 'totalAmount', label: 'Total Amount' },
];

const BILTY_FINANCIAL_KEYS = new Set([
    'Freight',
    'GST Amount',
    'Total Amount',
    'Less Advance Received',
]);

const fieldClass =
    'flex h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm';

const numericInputClass = 'text-right tabular-nums';

function todayIsoLocal(): string {
    return todayIsoDate();
}

function findParty(
    list: PartyOption[],
    id: string | null | undefined,
): PartyOption | null {
    if (!id) {
        return null;
    }
    return list.find((item) => item.id === id) ?? null;
}

function resolvePartloadBillingCustomerPartyId(
    paymentTerm: string,
    consignorPartyId: string,
    consigneePartyId: string,
): string {
    return paymentTerm === 'to_pay' ? consigneePartyId : consignorPartyId;
}

function splitInitialCharges(charges: ChargeRow[] | undefined) {
    let biltyCharge = '';
    let surcharge = '';
    let handlingCharge = '';
    let riskDdCharge = '';
    let cartage = '';
    const addonCharges: ChargeRow[] = [];

    for (const row of charges ?? []) {
        const desc = row.description.trim().toLowerCase();
        const amt = normalizeEditableDecimal(row.amount, 2);
        if (desc === 'bilty charge' && biltyCharge === '') {
            biltyCharge = amt;
        } else if (desc === 'surcharge' && surcharge === '') {
            surcharge = amt;
        } else if (desc === 'handling charge' && handlingCharge === '') {
            handlingCharge = amt;
        } else if (
            (desc === 'risk / door delivery' ||
                desc === 'risk/door delivery') &&
            riskDdCharge === ''
        ) {
            riskDdCharge = amt;
        } else if (desc === 'cartage' && cartage === '') {
            cartage = amt;
        } else {
            addonCharges.push({
                description: row.description,
                amount: amt,
            });
        }
    }

    return {
        biltyCharge,
        surcharge,
        handlingCharge,
        riskDdCharge,
        cartage,
        addonCharges,
    };
}

function PartloadEwayBillRow({
    row,
    index,
    onChange,
    onRemove,
}: {
    row: EwbRow;
    index: number;
    onChange: (patch: Partial<EwbRow>) => void;
    onRemove: () => void;
}) {
    const numberId = `ewb-${index}-number`;
    const dateId = `ewb-${index}-date`;
    const validUntilId = `ewb-${index}-valid`;

    return (
        <EwaybillLookup
            ewbNumber={row.ewb_number}
            ewbDate={row.ewb_date}
            validUntil={row.valid_until}
            onApply={(dates) => onChange(dates)}
        >
            {({ fetchButton, panel }) => (
                <div className="space-y-3">
                    <div className="flex min-w-0 flex-wrap items-end gap-3">
                        <div className="w-full min-w-[12rem] flex-1 space-y-1 sm:w-auto">
                            <Label htmlFor={numberId} required>
                                E-Way Bill No.
                            </Label>
                            <div className="flex items-center gap-2">
                                <Input
                                    id={numberId}
                                    value={row.ewb_number}
                                    onChange={(event) =>
                                        onChange({
                                            ewb_number: event.target.value,
                                        })
                                    }
                                    placeholder="E-Way Bill No."
                                    required
                                />
                                {fetchButton}
                            </div>
                        </div>
                        <div className="w-full min-w-0 flex-1 space-y-1 sm:max-w-[15rem]">
                            <Label htmlFor={dateId}>
                                Date{' '}
                                <span className="font-normal text-muted-foreground">
                                    (optional)
                                </span>
                            </Label>
                            <Input
                                id={dateId}
                                type="date"
                                value={row.ewb_date}
                                onChange={(event) =>
                                    onChange({ ewb_date: event.target.value })
                                }
                                className="w-full"
                            />
                        </div>
                        <div className="w-full min-w-0 flex-1 space-y-1 sm:max-w-[15rem]">
                            <Label htmlFor={validUntilId} required>
                                Valid Until
                            </Label>
                            <Input
                                id={validUntilId}
                                type="date"
                                value={row.valid_until}
                                onChange={(event) =>
                                    onChange({
                                        valid_until: event.target.value,
                                    })
                                }
                                className="w-full"
                                required
                            />
                        </div>
                        <Button
                            type="button"
                            size="sm"
                            variant="destructive"
                            className="gap-1.5"
                            aria-label={`Remove E-Way Bill ${index + 1}`}
                            onClick={onRemove}
                        >
                            <Trash2 className="size-3.5" aria-hidden />
                            Remove
                        </Button>
                    </div>
                    {panel}
                </div>
            )}
        </EwaybillLookup>
    );
}

export default function PartloadBiltyForm({
    mode,
    bilty,
    suggestedLrNumber,
    formOptions,
    gstSettings,
    paymentTermOptions,
    gstLiabilityOptions,
    permissions,
    urls,
}: PartloadBiltyFormProps) {
    const restored = useRestoredCreateFormDraft<PartloadBiltyCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.partloadBilties,
    );
    const mayViewFreight = permissions?.can_view_freight !== false;
    const canQuickCreateStations =
        (permissions?.can_quick_create_stations === true ||
            permissions?.can_create_masters === true) &&
        Boolean(urls.stations_store);
    const canQuickCreateCatalogues =
        permissions?.can_quick_create_catalogues === true ||
        permissions?.can_create_masters === true;

    const [stations, setStations] = useState<NamedOption[]>(
        formOptions.stations ?? [],
    );

    const rememberStation = (option: StationSelectOption | null) => {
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
    };
    const [goodsTypes, setGoodsTypes] = useState<NamedOption[]>(
        formOptions.goodsTypes ?? [],
    );
    const [packageTypes, setPackageTypes] = useState<NamedOption[]>(
        formOptions.packageTypes ?? [],
    );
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

    const [numberMode, setNumberMode] = useState<'auto' | 'manual'>(
        restored?.numberMode ?? 'auto',
    );
    const [lrNumber, setLrNumber] = useState(
        restored?.numberMode === 'manual'
            ? (restored.lrNumber ?? '')
            : (bilty?.lr_number ?? ''),
    );
    const [lrDate, setLrDate] = useState(
        restored?.lrDate ??
            (mode === 'create' ? todayIsoLocal() : (bilty?.lr_date ?? '')),
    );
    const [paymentTerm, setPaymentTerm] = useState(
        restored?.paymentTerm ?? bilty?.freight_payment_term ?? 'to_pay',
    );
    const [fromStationId, setFromStationId] = useState(
        restored?.fromStationId ?? bilty?.from_station_id ?? '',
    );
    const [toStationId, setToStationId] = useState(
        restored?.toStationId ?? bilty?.to_station_id ?? '',
    );
    const [consignorPartyId, setConsignorPartyId] = useState(
        restored?.consignorPartyId ?? bilty?.consignor_party_id ?? '',
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        restored?.consigneePartyId ?? bilty?.consignee_party_id ?? '',
    );
    const [consignorParty, setConsignorParty] = useState<PartyOption | null>(
        () =>
            findParty(
                formOptions.consignors ?? [],
                restored?.consignorPartyId ?? bilty?.consignor_party_id,
            ),
    );
    const [consigneeParty, setConsigneeParty] = useState<PartyOption | null>(
        () =>
            findParty(
                formOptions.consignees ?? [],
                restored?.consigneePartyId ?? bilty?.consignee_party_id,
            ),
    );
    const [goods, setGoods] = useState<BiltyGoodsRow[]>(() =>
        restored?.goods?.length
            ? mergeCreateFormDraft([emptyPartloadBiltyGoods()], restored.goods)
            : bilty
              ? mapPartloadGoodsFromReceipt(bilty.goods)
              : [emptyPartloadBiltyGoods()],
    );
    const [chargedWeightTouched, setChargedWeightTouched] = useState<
        Record<number, boolean>
    >(() => {
        const init: Record<number, boolean> = {};
        if (bilty?.goods) {
            bilty.goods.forEach((row, idx) => {
                if (row.charged_weight !== row.actual_weight) {
                    init[idx] = true;
                }
            });
        }
        return init;
    });

    const initialSplit = useMemo(
        () => splitInitialCharges(bilty?.additional_charges),
        [bilty?.additional_charges],
    );

    const [biltyCharge, setBiltyCharge] = useState(
        restored?.biltyCharge ?? initialSplit.biltyCharge,
    );
    const [surcharge, setSurcharge] = useState(
        restored?.surcharge ?? initialSplit.surcharge,
    );
    const [handlingCharge, setHandlingCharge] = useState(
        restored?.handlingCharge ?? initialSplit.handlingCharge,
    );
    const [riskDdCharge, setRiskDdCharge] = useState(
        restored?.riskDdCharge ?? initialSplit.riskDdCharge,
    );
    const [cartage, setCartage] = useState(
        restored?.cartage ?? initialSplit.cartage,
    );
    const [cartageType, setCartageType] = useState(
        restored?.cartageType ?? bilty?.cartage_type ?? '',
    );
    const [cartageAccountId, setCartageAccountId] = useState(
        restored?.cartageAccountId ?? bilty?.cartage_account_id ?? '',
    );
    const [addonCharges, setAddonCharges] = useState<ChargeRow[]>(
        mergeCreateFormDraft(initialSplit.addonCharges, restored?.addonCharges),
    );

    const companyGstRatePercent = Number(gstSettings.gst_rate_percent || 0);
    const gstLiabilityApplicable = companyGstRatePercent > 0;
    const gstPayableByApplicable =
        formOptions.gstPayableBy?.applicable ?? false;
    const gstPayableByOptions = formOptions.gstPayableBy?.options ?? [
        { value: 'automatic', label: 'Automatic' },
        { value: 'consignor', label: 'Consignor' },
        { value: 'consignee', label: 'Consignee' },
        { value: 'transport_agency', label: 'Transport Agency' },
        { value: 'other', label: 'Other' },
    ];

    const [gstLiabilityBy, setGstLiabilityBy] = useState(
        restored?.gstLiabilityBy ?? bilty?.gst_liability_by ?? 'Consignee',
    );
    const [gstPayableBySelection, setGstPayableBySelection] = useState(
        restored?.gstPayableBySelection ??
            (bilty?.gst_payable_by_selection || 'automatic'),
    );
    const [gstPayableByPartyId, setGstPayableByPartyId] = useState(
        restored?.gstPayableByPartyId ?? bilty?.gst_payable_by_party_id ?? '',
    );
    const [gstPayableByParty, setGstPayableByParty] =
        useState<PartyOption | null>(() => {
            const partyId =
                restored?.gstPayableByPartyId ??
                bilty?.gst_payable_by_party_id ??
                '';
            if (partyId === '') {
                return null;
            }
            return (
                findParty(formOptions.consignors ?? [], partyId) ??
                findParty(formOptions.consignees ?? [], partyId) ?? {
                    id: partyId,
                    name: bilty?.gst_payable_by_party_name ?? 'Selected party',
                }
            );
        });
    useEffect(() => {
        if (mode !== 'create') {
            return;
        }

        const hydrate = (
            partyId: string,
            current: PartyOption | null,
            lists: PartyOption[][],
            apply: (party: PartyOption | null) => void,
        ): void => {
            if (partyId === '') {
                return;
            }
            if (current?.id === partyId && current.name !== 'Selected party') {
                return;
            }
            for (const list of lists) {
                const found = findOptionById(list, partyId);
                if (found) {
                    apply(found);
                    return;
                }
            }
            void fetchSelectedPartyOption(
                urls.parties_options,
                partyId,
                'customer',
            ).then((party) => {
                if (party) {
                    apply(party);
                }
            });
        };

        hydrate(
            consignorPartyId,
            consignorParty,
            [formOptions.consignors ?? []],
            setConsignorParty,
        );
        hydrate(
            consigneePartyId,
            consigneeParty,
            [formOptions.consignees ?? []],
            setConsigneeParty,
        );
        hydrate(
            gstPayableByPartyId,
            gstPayableByParty,
            [formOptions.consignors ?? [], formOptions.consignees ?? []],
            setGstPayableByParty,
        );
        // Restore party labels from stored IDs.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [consigneePartyId, consignorPartyId, gstPayableByPartyId, mode]);
    const [lessAdvanceReceived, setLessAdvanceReceived] = useState(
        restored?.lessAdvanceReceived ??
            (bilty?.less_advance_received
                ? normalizeEditableDecimal(bilty.less_advance_received, 2)
                : ''),
    );
    const [advancePaymentMode, setAdvancePaymentMode] = useState(
        restored?.advancePaymentMode ?? bilty?.advance_payment_mode ?? '',
    );

    const [externalGrNumber, setExternalGrNumber] = useState(
        restored?.externalGrNumber ?? bilty?.external_gr_number ?? '',
    );
    const [clientInvoiceNumber, setClientInvoiceNumber] = useState(
        restored?.clientInvoiceNumber ?? bilty?.client_invoice_number ?? '',
    );
    const [clientReferenceNumber, setClientReferenceNumber] = useState(
        restored?.clientReferenceNumber ?? bilty?.client_reference_number ?? '',
    );
    const [lcNumber, setLcNumber] = useState(
        restored?.lcNumber ?? bilty?.lc_number ?? '',
    );
    const [lcDate, setLcDate] = useState(
        restored?.lcDate ?? bilty?.lc_date ?? '',
    );
    const [sealNumber, setSealNumber] = useState(
        restored?.sealNumber ?? bilty?.seal_number ?? '',
    );
    const [goodsValue, setGoodsValue] = useState(
        restored?.goodsValue ??
            (bilty?.goods_value
                ? normalizeEditableDecimal(bilty.goods_value, 2)
                : ''),
    );
    const [deliveryAt, setDeliveryAt] = useState(() => {
        if (restored?.deliveryAt !== undefined) {
            return restored.deliveryAt;
        }
        if (bilty?.reference_by_party_id) {
            return '';
        }

        return bilty?.reference_by ?? '';
    });
    const [ewayBills, setEwayBills] = useState<EwbRow[]>(() =>
        restored?.ewayBills
            ? mergeCreateFormDraft(
                  [
                      {
                          ewb_number: '',
                          ewb_date: '',
                          valid_until: '',
                      },
                  ],
                  restored.ewayBills,
              )
            : bilty?.eway_bills?.length
              ? bilty.eway_bills.map((ewb) => ({
                    ewb_number: ewb.ewb_number,
                    ewb_date: ewb.ewb_date ?? '',
                    valid_until: ewb.valid_until ?? '',
                }))
              : [],
    );
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.partloadBilties,
        watch: {
            numberMode,
            lrNumber,
            lrDate,
            paymentTerm,
            fromStationId,
            toStationId,
            consignorPartyId,
            consigneePartyId,
            goods,
            biltyCharge,
            surcharge,
            handlingCharge,
            riskDdCharge,
            cartage,
            cartageType,
            cartageAccountId,
            addonCharges,
            gstLiabilityBy,
            gstPayableBySelection,
            gstPayableByPartyId,
            lessAdvanceReceived,
            advancePaymentMode,
            externalGrNumber,
            clientInvoiceNumber,
            clientReferenceNumber,
            lcNumber,
            lcDate,
            sealNumber,
            goodsValue,
            deliveryAt,
            ewayBills,
        },
        getSnapshot: () =>
            ({
                numberMode,
                lrNumber,
                lrDate,
                paymentTerm,
                fromStationId,
                toStationId,
                consignorPartyId,
                consigneePartyId,
                goods,
                biltyCharge,
                surcharge,
                handlingCharge,
                riskDdCharge,
                cartage,
                cartageType,
                cartageAccountId,
                addonCharges,
                gstLiabilityBy,
                gstPayableBySelection,
                gstPayableByPartyId,
                lessAdvanceReceived,
                advancePaymentMode,
                externalGrNumber,
                clientInvoiceNumber,
                clientReferenceNumber,
                lcNumber,
                lcDate,
                sealNumber,
                goodsValue,
                deliveryAt,
                ewayBills,
            }) satisfies PartloadBiltyCreateDraft,
    });

    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [biltyReview, setBiltyReview] =
        useState<PartloadBiltyConfirmationReview | null>(null);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [ackDeclaredBelowTotal, setAckDeclaredBelowTotal] = useState(false);

    const [catalogueSheetTarget, setCatalogueSheetTarget] = useState<{
        type: 'goods_type' | 'package_type';
        rowIndex: number;
    } | null>(null);

    const bankCashAccounts = formOptions.bankCashAccounts ?? [];

    const cartageAmount = parseNumeric(cartage) ?? 0;
    const cartageAccountName =
        bankCashAccounts.find((account) => account.id === cartageAccountId)
            ?.name ?? '';

    const handleCartageChange = (value: string) => {
        setCartage(value);
        const amount = parseNumeric(value) ?? 0;
        if (amount <= 0) {
            setCartageType('');
            setCartageAccountId('');
        }
    };

    const lastAppliedChargesRef = useRef<
        Partial<Record<PartyChargeFieldKey, string>>
    >({});
    const chargeAmountsRef = useRef({
        bilty_charge: biltyCharge,
        surcharge,
        handling_charge: handlingCharge,
    });
    chargeAmountsRef.current = {
        bilty_charge: biltyCharge,
        surcharge,
        handling_charge: handlingCharge,
    };

    const setChargeAmount = (key: PartyChargeFieldKey, value: string) => {
        if (key === 'bilty_charge') {
            setBiltyCharge(value);
        } else if (key === 'surcharge') {
            setSurcharge(value);
        } else {
            setHandlingCharge(value);
        }
    };

    const isChargeUntouched = (key: PartyChargeFieldKey): boolean => {
        const lastApplied = lastAppliedChargesRef.current[key];
        if (lastApplied === undefined) {
            return false;
        }

        return (
            Number(chargeAmountsRef.current[key] || 0) === Number(lastApplied)
        );
    };

    const totalFreightForCharges = useMemo(
        () =>
            goods.reduce((sum, row) => {
                const n = computePartloadFreightPreview(row);

                return sum + (n ?? 0);
            }, 0),
        [goods],
    );

    const applyPartyChargeDefaults = (party: PartyOption | null) => {
        for (const field of PARTY_CHARGE_FIELDS) {
            const charge = resolvePartyCharge(
                party,
                field,
                totalFreightForCharges,
            );

            if (charge !== null) {
                const formatted = formatResolvedCharge(charge);
                setChargeAmount(field.key, formatted);
                lastAppliedChargesRef.current[field.key] = formatted;
                continue;
            }

            if (isChargeUntouched(field.key)) {
                setChargeAmount(field.key, '');
            }
            delete lastAppliedChargesRef.current[field.key];
        }
    };

    useEffect(() => {
        if (!consignorParty) {
            return;
        }

        let changed = false;

        for (const field of PARTY_CHARGE_FIELDS) {
            if (
                !isPercentageCharge(consignorParty, field) ||
                !isChargeUntouched(field.key)
            ) {
                continue;
            }

            const charge = resolvePartyCharge(
                consignorParty,
                field,
                totalFreightForCharges,
            );
            if (charge === null) {
                continue;
            }

            const formatted = formatResolvedCharge(charge);
            if (
                Number(chargeAmountsRef.current[field.key] || 0) ===
                Number(formatted)
            ) {
                continue;
            }

            setChargeAmount(field.key, formatted);
            lastAppliedChargesRef.current[field.key] = formatted;
            changed = true;
        }

        if (!changed) {
            return;
        }
    }, [consignorParty, totalFreightForCharges]);

    const summary = useMemo(() => {
        const totalPackages = goods.reduce((sum, row) => {
            const n = parseNumeric(row.package_count);
            return sum + (n ?? 0);
        }, 0);
        const totalActualKg = goods.reduce((sum, row) => {
            const n = parseNumeric(row.actual_weight);
            return sum + (n ?? 0);
        }, 0);
        const totalChargedKg = goods.reduce((sum, row) => {
            const n = parseNumeric(row.charged_weight);
            return sum + (n ?? 0);
        }, 0);
        const totalFreight = goods.reduce((sum, row) => {
            const n = computePartloadFreightPreview(row);
            return sum + (n ?? 0);
        }, 0);

        const namedExtra =
            (parseNumeric(biltyCharge) ?? 0) +
            (parseNumeric(surcharge) ?? 0) +
            (parseNumeric(handlingCharge) ?? 0) +
            (parseNumeric(riskDdCharge) ?? 0) +
            (parseNumeric(cartage) ?? 0);

        const addonTotal = addonCharges.reduce(
            (sum, row) => sum + (parseNumeric(row.amount) ?? 0),
            0,
        );

        const extraTotal = namedExtra + addonTotal;
        const chargeBase = totalFreight + extraTotal;
        const exemption = Number(gstSettings.gst_exemption_limit || 0);
        const gstRate =
            gstLiabilityBy === 'Exempted' || chargeBase <= exemption
                ? 0
                : Number(gstSettings.gst_rate_percent || 0);
        const gstAmount =
            gstRate > 0 ? Math.round(chargeBase * gstRate) / 100 : 0;
        const gstAddedToTotal =
            gstLiabilityBy === 'Transporter' ? gstAmount : 0;
        const advance = parseNumeric(lessAdvanceReceived) ?? 0;
        const subTotal = chargeBase + gstAddedToTotal;
        const totalAmount = Math.max(0, subTotal - advance);

        return {
            totalPackages,
            totalActualKg,
            totalChargedKg,
            totalFreight,
            extraTotal,
            chargeBase,
            gstRate,
            gstAmount,
            subTotal,
            advance,
            totalAmount,
        };
    }, [
        addonCharges,
        biltyCharge,
        cartage,
        goods,
        gstLiabilityBy,
        gstSettings.gst_exemption_limit,
        gstSettings.gst_rate_percent,
        handlingCharge,
        lessAdvanceReceived,
        riskDdCharge,
        surcharge,
    ]);

    const declaredNum = parseNumeric(goodsValue);
    const declaredBelowTotal =
        declaredNum !== null &&
        declaredNum > 0 &&
        declaredNum < summary.totalAmount;

    const updateGoodsRow = (
        index: number,
        patch: Partial<BiltyGoodsRow>,
        source: BiltyGoodsFieldSource,
    ) => {
        let nextTouched = Boolean(chargedWeightTouched[index]);
        if (source === 'charged_weight') {
            nextTouched = true;
            setChargedWeightTouched((prev) => ({ ...prev, [index]: true }));
        } else if (source === 'match_actual') {
            nextTouched = false;
            setChargedWeightTouched((prev) => ({ ...prev, [index]: false }));
        }
        setGoods((rows) =>
            rows.map((row, idx) =>
                idx === index
                    ? syncPartloadGoodsRow(row, patch, source, nextTouched)
                    : row,
            ),
        );
    };

    const buildAdditionalChargesPayload = (): ChargeRow[] => {
        const result: ChargeRow[] = [];
        const addIfPositive = (description: string, raw: string) => {
            const num = parseNumeric(raw);
            if (num !== null && num > 0) {
                result.push({ description, amount: formatFixed(num, 2) });
            }
        };

        addIfPositive(NAMED_CHARGE_DESCRIPTIONS.bilty_charge, biltyCharge);
        addIfPositive(NAMED_CHARGE_DESCRIPTIONS.surcharge, surcharge);
        addIfPositive(
            NAMED_CHARGE_DESCRIPTIONS.handling_charge,
            handlingCharge,
        );
        addIfPositive(NAMED_CHARGE_DESCRIPTIONS.risk_dd_charge, riskDdCharge);
        addIfPositive(NAMED_CHARGE_DESCRIPTIONS.cartage, cartage);

        for (const row of addonCharges) {
            const num = parseNumeric(row.amount);
            if (row.description.trim() !== '' && num !== null && num > 0) {
                result.push({
                    description: row.description.trim(),
                    amount: formatFixed(num, 2),
                });
            }
        }

        return result;
    };

    const validateClient = (): Record<string, string> => {
        const next: Record<string, string> = {};
        if (!fromStationId) {
            next.from_station_id = 'From Station is required.';
        }
        if (!toStationId) {
            next.to_station_id = 'To Station is required.';
        } else if (fromStationId === toStationId) {
            next.to_station_id = 'From and To stations must differ.';
        }
        if (!consignorPartyId) {
            next.consignor_party_id = 'Consignor is required.';
        }
        if (!consigneePartyId) {
            next.consignee_party_id = 'Consignee is required.';
        }
        const foc = paymentTerm === 'foc';
        if (foc && summary.advance > 0) {
            next.less_advance_received = 'FOC bookings must have zero advance.';
        } else if (summary.advance > 0 && !advancePaymentMode) {
            next.advance_payment_mode =
                'Select Cash or Bank for Less Advance Received.';
        }
        if (foc && summary.extraTotal > 0) {
            next.additional_charges =
                'FOC bookings must have zero additional charges.';
        }
        if (cartageAmount > 0 && !cartageType) {
            next.cartage_type = 'Please select whether cartage is Cash or Due.';
        }
        if (cartageAmount > 0 && cartageType === 'Due' && !cartageAccountId) {
            next.cartage_account_id =
                'Please select an account for due cartage.';
        }

        goods.forEach((row, index) => {
            if (!row.goods_type_id) {
                next[`goods.${index}.goods_type_id`] =
                    'Goods Type is required.';
            }
            const pkgErr = packageCountError(row);
            if (pkgErr) {
                next[`goods.${index}.package_count`] = pkgErr;
            }
            const actual = parseNumeric(row.actual_weight);
            const charged = parseNumeric(row.charged_weight);
            const rate = parseNumeric(row.freight_rate);
            if (actual === null || actual <= 0) {
                next[`goods.${index}.actual_weight`] =
                    'Actual weight must be greater than 0.';
            }
            if (charged === null || charged <= 0) {
                next[`goods.${index}.charged_weight`] =
                    'Charged weight must be greater than 0.';
            }
            if (foc) {
                if (rate !== null && rate > 0) {
                    next[`goods.${index}.freight_rate`] =
                        'FOC bookings must have zero freight.';
                }
            } else if (rate === null || rate <= 0) {
                next[`goods.${index}.freight_rate`] =
                    'Rate must be greater than 0.';
            }
        });

        return next;
    };

    const submitPayload = (saveAndPrint: boolean) => {
        const target = mode === 'create' ? urls.store! : urls.update!;
        const billingCustomerPartyId = resolvePartloadBillingCustomerPartyId(
            paymentTerm,
            consignorPartyId,
            consigneePartyId,
        );
        const payload = {
            number_mode: mode === 'create' ? numberMode : undefined,
            lr_number:
                mode === 'create' && numberMode === 'manual'
                    ? lrNumber.trim()
                    : undefined,
            lr_date: lrDate || undefined,
            from_station_id: fromStationId,
            to_station_id: toStationId,
            consignor_party_id: consignorPartyId,
            consignee_party_id: consigneePartyId,
            billing_customer_party_id: billingCustomerPartyId,
            freight_payment_term: paymentTerm,
            gst_liability_by: gstLiabilityApplicable ? gstLiabilityBy : null,
            gst_payable_by_selection: gstPayableByApplicable
                ? gstPayableBySelection
                : null,
            gst_payable_by_party_id:
                gstPayableByApplicable && gstPayableBySelection === 'other'
                    ? gstPayableByPartyId || null
                    : null,
            cartage_type: cartageAmount > 0 ? cartageType || null : null,
            cartage_account_id:
                cartageAmount > 0 && cartageType === 'Due'
                    ? cartageAccountId || null
                    : null,
            less_advance_received:
                summary.advance > 0 ? formatFixed(summary.advance, 2) : '0',
            advance_payment_mode:
                summary.advance > 0 ? advancePaymentMode : null,
            goods_value: goodsValue.trim() || null,
            external_gr_number: externalGrNumber.trim() || null,
            client_invoice_number: clientInvoiceNumber.trim() || null,
            client_reference_number: clientReferenceNumber.trim() || null,
            lc_number: lcNumber.trim() || null,
            lc_date: lcDate.trim() || null,
            seal_number: sealNumber.trim() || null,
            reference_by_party_id: null,
            reference_by: deliveryAt.trim() || null,
            save_and_print: saveAndPrint,
            goods: partloadGoodsRowsToPayload(goods).map((row) => ({
                ...row,
                goods_type_id: row.goods_type_id || null,
                package_type_id: row.package_type_id || null,
                goods_description: row.goods_description.trim() || null,
                package_count: row.package_count.trim() || null,
                goods_value: row.goods_value.trim() || null,
            })),
            eway_bills: ewayBills.filter(
                (ewb) =>
                    ewb.ewb_number.trim() !== '' &&
                    ewb.valid_until.trim() !== '',
            ),
            additional_charges: buildAdditionalChargesPayload(),
        };

        const options = {
            onStart: () => setSubmitting(true),
            onFinish: () => setSubmitting(false),
            onSuccess: () => {
                draft.markSubmittedSuccessfully();
                setConfirmOpen(false);
            },
            onError: (serverErrors: Record<string, string>) => {
                setErrors(serverErrors);
                setConfirmErrors([...new Set(Object.values(serverErrors))]);
            },
        };

        if (mode === 'create') {
            router.post(target, payload, options);
        } else {
            router.patch(target, payload, options);
        }
    };

    const fromStationName =
        stations.find((s) => s.id === fromStationId)?.name ?? '—';
    const toStationName =
        stations.find((s) => s.id === toStationId)?.name ?? '—';
    const payerPartyName = (() => {
        const payerId = resolvePartloadBillingCustomerPartyId(
            paymentTerm,
            consignorPartyId,
            consigneePartyId,
        );

        return (
            findParty(
                [
                    ...(formOptions.consignors ?? []),
                    ...(formOptions.consignees ?? []),
                ],
                payerId,
            )?.name ?? '—'
        );
    })();

    const goodsTypeName = (row: BiltyGoodsRow): string =>
        goodsTypes.find((type) => type.id === row.goods_type_id)?.name ??
        (row.goods_description || 'Goods');
    const paymentTermLabel =
        paymentTermOptions.find((term) => term.value === paymentTerm)?.label ??
        paymentTerm;
    const advanceModeLabel = ADVANCE_MODE_LABEL[advancePaymentMode] ?? '';

    const comparableValues = (): BiltyComparable => {
        const amount = (value: number | string | null) =>
            mayViewFreight ? formatAmount(value) : '';
        const values: BiltyComparable = {
            lrDate: formatDisplayDate(lrDate),
            paymentTerm: paymentTermLabel,
            fromStation: fromStationName,
            toStation: toStationName,
            consignor: consignorParty?.name ?? '',
            consignee: consigneeParty?.name ?? '',
            gstLiability: gstLiabilityApplicable ? gstLiabilityBy : '',
            gstPayableBy: gstPayableByApplicable
                ? gstPayableByLabel(
                      gstPayableBySelection,
                      gstPayableByParty?.name,
                      gstPayableByOptions,
                  )
                : '',
            grNumber: externalGrNumber.trim(),
            clientInvoiceNumber: clientInvoiceNumber.trim(),
            clientReferenceNumber: clientReferenceNumber.trim(),
            lcNumber: lcNumber.trim(),
            lcDate: lcDate.trim() ? formatDisplayDate(lcDate.trim()) : '',
            sealNumber: sealNumber.trim(),
            declaredValue: goodsValue.trim() ? formatAmount(goodsValue) : '',
            deliveryAt: deliveryAt.trim(),
            ewayBills: ewayBills
                .map((ewb) => ewb.ewb_number.trim())
                .filter(Boolean)
                .join(', '),
            charges: buildAdditionalChargesPayload()
                .map(
                    (charge) =>
                        `${charge.description} ${amount(charge.amount)}`,
                )
                .join(', '),
            advance:
                summary.advance > 0
                    ? `${amount(summary.advance)} ${advanceModeLabel}`.trim()
                    : '',
            freight: amount(summary.totalFreight),
            gstAmount: amount(summary.gstAmount),
            totalAmount: amount(summary.totalAmount),
        };
        goods.forEach((row, index) => {
            const rate = mayViewFreight
                ? ` @ ${formatRate(row.freight_rate)} = ${amount(computePartloadFreightPreview(row))}`
                : '';
            values[`goods${index}`] =
                `${goodsTypeName(row)}${row.hsn_code?.trim() ? ` · HSN ${row.hsn_code.trim()}` : ''} · ${formatQuantity(row.package_count)} units · ${formatWeightKg(row.charged_weight)} · ${freightRateTypeLabel(row.freight_rate_type)}${rate}`;
        });

        return values;
    };
    const [originalComparable] = useState(comparableValues);

    const editChanges = (): ChangeReview[] => {
        const current = comparableValues();
        const goodsCount = Math.max(goods.length, bilty?.goods.length ?? 0);
        const goodsFields = Array.from({ length: goodsCount }, (_, index) => ({
            key: `goods${index}`,
            label: `Goods Line ${index + 1}`,
        }));

        const comparisonFields = BILTY_COMPARISON_FIELDS.filter((field) => {
            if (field.key === 'gstLiability') {
                return gstLiabilityApplicable;
            }
            if (field.key === 'gstPayableBy') {
                return gstPayableByApplicable;
            }

            return true;
        });

        return diffScalarFields(originalComparable, current, [
            ...comparisonFields,
            ...goodsFields,
        ]).map((change) =>
            BILTY_FINANCIAL_KEYS.has(change.label)
                ? { ...change, bold: true, group: 'Charges' }
                : change,
        );
    };

    const buildReview = (): PartloadBiltyConfirmationReview => {
        const total = mayViewFreight ? summary.totalAmount : null;
        if (mode === 'edit') {
            return {
                mode: 'edit',
                biltyNumber: bilty?.lr_number ?? '',
                biltyDate: lrDate,
                paymentTerm,
                billingCustomer: payerPartyName,
                from: fromStationName,
                to: toStationName,
                total,
                changes: editChanges(),
            };
        }
        const declared = parseNumeric(goodsValue);

        return {
            mode: 'create',
            biltyNumber:
                numberMode === 'manual' && lrNumber.trim() !== ''
                    ? lrNumber.trim()
                    : 'Auto-generated on save',
            biltyDate: lrDate,
            paymentTerm,
            billingCustomer: payerPartyName,
            referenceBy: deliveryAt.trim(),
            consignor: consignorParty?.name ?? '—',
            consignee: consigneeParty?.name ?? '—',
            from: fromStationName,
            to: toStationName,
            grNumber: externalGrNumber.trim(),
            clientInvoiceNumber: clientInvoiceNumber.trim(),
            clientReferenceNumber: clientReferenceNumber.trim(),
            lcNumber: lcNumber.trim(),
            lcDate: lcDate.trim(),
            sealNumber: sealNumber.trim(),
            declaredValue: declared !== null && declared > 0 ? declared : null,
            ewayBillCount: ewayBills.filter(
                (ewb) => ewb.ewb_number.trim() !== '',
            ).length,
            goods: goods.map((row) => ({
                goods: goodsTypeName(row),
                packageType:
                    packageTypes.find((type) => type.id === row.package_type_id)
                        ?.name ?? '',
                description: row.goods_type_id ? row.goods_description : '',
                units: row.package_count,
                actualWeightKg: row.actual_weight,
                chargedWeightKg: row.charged_weight,
                rateType: freightRateTypeLabel(row.freight_rate_type),
                rate: mayViewFreight ? row.freight_rate : null,
                freight: mayViewFreight
                    ? computePartloadFreightPreview(row)
                    : null,
            })),
            totals: {
                units: summary.totalPackages,
                actualKg: summary.totalActualKg,
                chargedKg: summary.totalChargedKg,
            },
            charges: mayViewFreight
                ? {
                      freight: summary.totalFreight,
                      charges: buildAdditionalChargesPayload().map(
                          (charge) => ({
                              label: charge.description,
                              amount: Number(charge.amount),
                          }),
                      ),
                      additionalTotal: summary.extraTotal,
                      gstRatePercent: summary.gstRate,
                      gstAmount: summary.gstAmount,
                      gstLiability: gstLiabilityApplicable
                          ? gstLiabilityBy
                          : '',
                      gstAddedToTotal:
                          gstLiabilityApplicable &&
                          gstLiabilityBy === 'Transporter',
                      cartageMode:
                          cartageAmount > 0 && cartageType ? cartageType : null,
                      cartageAccount:
                          cartageAmount > 0 &&
                          cartageType === 'Due' &&
                          cartageAccountName
                              ? cartageAccountName
                              : null,
                      advance: summary.advance,
                      advanceMode: advanceModeLabel,
                      total: summary.totalAmount,
                  }
                : null,
        };
    };

    const handleOpenConfirm = (event: React.FormEvent) => {
        event.preventDefault();
        const clientErrors = validateClient();
        setErrors(clientErrors);
        if (Object.keys(clientErrors).length > 0) {
            return;
        }
        setAckDeclaredBelowTotal(false);
        setConfirmErrors([]);
        setBiltyReview(buildReview());
        setConfirmOpen(true);
    };

    return (
        <>
            <Head
                title={
                    mode === 'create'
                        ? 'Add Partload Bilty'
                        : `Edit Partload Bilty ${bilty?.lr_number ?? ''}`
                }
            />
            <PartloadBiltyFormPage
                title={
                    mode === 'create'
                        ? 'Add Partload Bilty'
                        : `Edit Partload Bilty ${bilty?.lr_number ?? ''}`
                }
                backHref={urls.index}
                backLabel="Booking Register"
                actions={
                    <div className="flex items-center gap-2">
                        <Badge variant="secondary">Partload</Badge>
                        {mode === 'edit' && bilty ? (
                            <Badge variant="outline">{bilty.status}</Badge>
                        ) : null}
                    </div>
                }
            >
                <form onSubmit={handleOpenConfirm} className="w-full space-y-3">
                    {/* 1. Bilty Details (number, date, payment, stations, parties) */}
                    <PartloadBiltyFormSection
                        step={1}
                        title="Bilty Details"
                        accent="booking"
                        headRight={
                            <div className="flex flex-wrap items-end gap-3">
                                <div className="min-w-[10rem] space-y-1">
                                    <Label
                                        htmlFor="lr_number"
                                        className="text-xs"
                                        required={
                                            mode === 'create' &&
                                            numberMode === 'manual'
                                        }
                                    >
                                        Bilty Number
                                    </Label>
                                    {mode === 'create' ? (
                                        <div className="flex gap-1.5">
                                            <select
                                                className="h-9 w-[6.5rem] shrink-0 rounded-md border border-input bg-background px-2 text-sm"
                                                value={numberMode}
                                                onChange={(e) =>
                                                    setNumberMode(
                                                        e.target.value as
                                                            | 'auto'
                                                            | 'manual',
                                                    )
                                                }
                                                aria-label="Number mode"
                                            >
                                                <option value="auto">
                                                    Auto
                                                </option>
                                                <option value="manual">
                                                    Manual
                                                </option>
                                            </select>
                                            {numberMode === 'manual' ? (
                                                <Input
                                                    id="lr_number"
                                                    value={lrNumber}
                                                    onChange={(e) =>
                                                        setLrNumber(
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Enter Bilty#"
                                                    required
                                                    className="h-9"
                                                />
                                            ) : (
                                                <Input
                                                    value={
                                                        suggestedLrNumber
                                                            ? `Suggested ${suggestedLrNumber}`
                                                            : 'Auto'
                                                    }
                                                    readOnly
                                                    disabled
                                                    className="h-9"
                                                />
                                            )}
                                        </div>
                                    ) : (
                                        <Input
                                            value={bilty?.lr_number ?? ''}
                                            readOnly
                                            disabled
                                            className="h-9"
                                        />
                                    )}
                                    <InputError message={errors.lr_number} />
                                </div>
                                <div className="space-y-1">
                                    <Label
                                        htmlFor="lr_date"
                                        className="text-xs"
                                    >
                                        Date
                                    </Label>
                                    <Input
                                        id="lr_date"
                                        type="date"
                                        className="h-9"
                                        value={lrDate}
                                        onChange={(e) =>
                                            setLrDate(e.target.value)
                                        }
                                    />
                                    <InputError message={errors.lr_date} />
                                </div>
                            </div>
                        }
                    >
                        <div className="grid gap-3 md:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="freight_payment_term">
                                    Payment Type
                                </Label>
                                <select
                                    id="freight_payment_term"
                                    className={fieldClass}
                                    value={paymentTerm}
                                    onChange={(e) =>
                                        setPaymentTerm(e.target.value)
                                    }
                                >
                                    {paymentTermOptions
                                        .filter(
                                            (opt) =>
                                                opt.value !== 'foc' ||
                                                paymentTerm === 'foc',
                                        )
                                        .map((opt) => (
                                            <option
                                                key={opt.value}
                                                value={opt.value}
                                            >
                                                {opt.label}
                                            </option>
                                        ))}
                                </select>
                                <InputError
                                    message={errors.freight_payment_term}
                                />
                            </div>

                            <SearchableStationSelect
                                id="from_station_id"
                                name="from_station_id"
                                label="From Station"
                                options={stations}
                                value={fromStationId}
                                onValueChange={(next, option) => {
                                    rememberStation(option);
                                    setFromStationId(next);
                                }}
                                required
                                createStoreUrl={
                                    canQuickCreateStations
                                        ? urls.stations_store
                                        : undefined
                                }
                                error={errors.from_station_id}
                            />

                            <SearchableStationSelect
                                id="to_station_id"
                                name="to_station_id"
                                label="To Station"
                                options={stations}
                                value={toStationId}
                                onValueChange={(next, option) => {
                                    rememberStation(option);
                                    setToStationId(next);
                                }}
                                required
                                createStoreUrl={
                                    canQuickCreateStations
                                        ? urls.stations_store
                                        : undefined
                                }
                                error={errors.to_station_id}
                            />
                        </div>

                        <div className="grid items-start gap-4 md:grid-cols-2">
                            <div className="space-y-1">
                                <SearchablePartySelect
                                    id="consignor_party_id"
                                    name="consignor_party_id"
                                    label="Consignor"
                                    required
                                    options={formOptions.consignors ?? []}
                                    value={consignorPartyId}
                                    onValueChange={(id) =>
                                        setConsignorPartyId(id)
                                    }
                                    onPartyChange={(opt) => {
                                        setConsignorParty(opt);
                                        applyPartyChargeDefaults(opt);
                                    }}
                                    searchUrl={urls.parties_options}
                                    role="customer"
                                    createStoreUrl={urls.parties_store}
                                    createHref={urls.parties_create}
                                    createLabel="Add"
                                    createRole="customer"
                                />
                                <InputError
                                    message={errors.consignor_party_id}
                                />
                                <PartloadPartyMeta
                                    items={[
                                        {
                                            label: 'State',
                                            value: consignorParty?.state ?? '—',
                                        },
                                        {
                                            label: 'City',
                                            value: consignorParty?.city ?? '—',
                                        },
                                        {
                                            label: 'Mobile',
                                            value:
                                                consignorParty?.contact_number ??
                                                '—',
                                        },
                                        {
                                            label: 'GSTIN',
                                            value: consignorParty?.gstin ?? '—',
                                        },
                                    ]}
                                />
                            </div>

                            <div className="space-y-1">
                                <SearchablePartySelect
                                    id="consignee_party_id"
                                    name="consignee_party_id"
                                    label="Consignee"
                                    required
                                    options={formOptions.consignees ?? []}
                                    value={consigneePartyId}
                                    onValueChange={(id) =>
                                        setConsigneePartyId(id)
                                    }
                                    onPartyChange={(opt) => {
                                        setConsigneeParty(opt);
                                    }}
                                    searchUrl={urls.parties_options}
                                    role="customer"
                                    createStoreUrl={urls.parties_store}
                                    createHref={urls.parties_create}
                                    createLabel="Add"
                                    createRole="customer"
                                />
                                <InputError
                                    message={errors.consignee_party_id}
                                />
                                <PartloadPartyMeta
                                    items={[
                                        {
                                            label: 'State',
                                            value: consigneeParty?.state ?? '—',
                                        },
                                        {
                                            label: 'City',
                                            value: consigneeParty?.city ?? '—',
                                        },
                                        {
                                            label: 'Mobile',
                                            value:
                                                consigneeParty?.contact_number ??
                                                '—',
                                        },
                                        {
                                            label: 'GSTIN',
                                            value: consigneeParty?.gstin ?? '—',
                                        },
                                    ]}
                                />
                            </div>
                        </div>
                    </PartloadBiltyFormSection>

                    {/* 2. Goods Details */}
                    <PartloadBiltyFormSection
                        step={2}
                        title="Goods Details"
                        accent="goods"
                    >
                        <div className="space-y-3">
                            {goods.map((row, index) => {
                                const preview =
                                    computePartloadFreightPreview(row);
                                const unitsRequired = isUnitsRequired(row);

                                return (
                                    <div
                                        key={index}
                                        className="space-y-3 rounded-lg border border-border/80 bg-background p-3.5"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="text-xs font-semibold text-muted-foreground">
                                                Item #{index + 1}
                                            </span>
                                            {goods.length > 1 ? (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-7 gap-1 px-2 text-xs text-destructive hover:text-destructive"
                                                    aria-label={`Remove goods row ${index + 1}`}
                                                    onClick={() =>
                                                        setGoods((curr) =>
                                                            curr.filter(
                                                                (_, i) =>
                                                                    i !== index,
                                                            ),
                                                        )
                                                    }
                                                >
                                                    <Trash2 className="size-3.5" />
                                                    Remove
                                                </Button>
                                            ) : null}
                                        </div>

                                        {/* Line 1: Goods Type, Package Type, Description */}
                                        <div className="grid gap-3 md:grid-cols-3">
                                            <div data-quick-add-control="">
                                                <SearchableCombobox
                                                    id={`goods-${index}-goods-type`}
                                                    name={`goods[${index}][goods_type_id]`}
                                                    label="Goods Name"
                                                    options={
                                                        goodsTypeComboboxOptions
                                                    }
                                                    value={row.goods_type_id}
                                                    onValueChange={(next) =>
                                                        updateGoodsRow(
                                                            index,
                                                            {
                                                                goods_type_id:
                                                                    next,
                                                                hsn_code:
                                                                    goodsTypes.find(
                                                                        (
                                                                            type,
                                                                        ) =>
                                                                            type.id ===
                                                                            next,
                                                                    )
                                                                        ?.hsn_code ??
                                                                    '',
                                                            },
                                                            'other',
                                                        )
                                                    }
                                                    required
                                                    addAction={
                                                        canQuickCreateCatalogues &&
                                                        urls.goods_types_store
                                                            ? {
                                                                  label: 'Add',
                                                                  onClick: () =>
                                                                      setCatalogueSheetTarget(
                                                                          {
                                                                              type: 'goods_type',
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
                                            </div>

                                            <GoodsHsnField
                                                id={`goods-${index}-hsn`}
                                                hsnCode={row.hsn_code}
                                            />

                                            <div data-quick-add-control="">
                                                <SearchableCombobox
                                                    id={`goods-${index}-package-type`}
                                                    name={`goods[${index}][package_type_id]`}
                                                    label="Packing"
                                                    options={
                                                        packageTypeComboboxOptions
                                                    }
                                                    value={row.package_type_id}
                                                    onValueChange={(next) =>
                                                        updateGoodsRow(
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
                                                                  onClick: () =>
                                                                      setCatalogueSheetTarget(
                                                                          {
                                                                              type: 'package_type',
                                                                              rowIndex:
                                                                                  index,
                                                                          },
                                                                      ),
                                                              }
                                                            : undefined
                                                    }
                                                    placeholder="Search and select package type..."
                                                />
                                            </div>

                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor={`goods-${index}-description`}
                                                >
                                                    Description
                                                </Label>
                                                <Input
                                                    id={`goods-${index}-description`}
                                                    name={`goods[${index}][goods_description]`}
                                                    aria-label={`Goods description row ${index + 1}`}
                                                    value={
                                                        row.goods_description
                                                    }
                                                    onChange={(e) =>
                                                        updateGoodsRow(
                                                            index,
                                                            {
                                                                goods_description:
                                                                    e.target
                                                                        .value,
                                                            },
                                                            'other',
                                                        )
                                                    }
                                                    placeholder="Description"
                                                />
                                            </div>
                                        </div>

                                        {/* Line 2: Units, Weights, Rate Type, Rate, Freight */}
                                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[0.85fr_1fr_1fr_1.45fr_1fr_1fr]">
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor={`goods-${index}-units`}
                                                    required={unitsRequired}
                                                >
                                                    No. of Pkg
                                                </Label>
                                                <NumericInput
                                                    id={`goods-${index}-units`}
                                                    name={`goods[${index}][package_count]`}
                                                    aria-label={`No. of packages row ${index + 1}`}
                                                    integer
                                                    className={
                                                        numericInputClass
                                                    }
                                                    aria-required={
                                                        unitsRequired
                                                            ? true
                                                            : undefined
                                                    }
                                                    value={row.package_count}
                                                    onChange={(value) =>
                                                        updateGoodsRow(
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
                                                <Label
                                                    htmlFor={`goods-${index}-actual-weight`}
                                                    required
                                                >
                                                    Actual Wt (KG)
                                                </Label>
                                                <NumericInput
                                                    id={`goods-${index}-actual-weight`}
                                                    name={`goods[${index}][actual_weight]`}
                                                    aria-label={`Actual weight KG row ${index + 1}`}
                                                    decimals={3}
                                                    className={
                                                        numericInputClass
                                                    }
                                                    value={row.actual_weight}
                                                    onChange={(value) =>
                                                        updateGoodsRow(
                                                            index,
                                                            {
                                                                actual_weight:
                                                                    value,
                                                            },
                                                            'actual_weight',
                                                        )
                                                    }
                                                    aria-required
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
                                                <Label
                                                    htmlFor={`goods-${index}-charged-weight`}
                                                    required
                                                >
                                                    Charged Wt (KG)
                                                </Label>
                                                <NumericInput
                                                    id={`goods-${index}-charged-weight`}
                                                    name={`goods[${index}][charged_weight]`}
                                                    aria-label={`Charged weight KG row ${index + 1}`}
                                                    decimals={3}
                                                    className={
                                                        numericInputClass
                                                    }
                                                    value={row.charged_weight}
                                                    onChange={(value) =>
                                                        updateGoodsRow(
                                                            index,
                                                            {
                                                                charged_weight:
                                                                    value,
                                                            },
                                                            'charged_weight',
                                                        )
                                                    }
                                                    aria-required
                                                />
                                                <InputError
                                                    message={
                                                        errors[
                                                            `goods.${index}.charged_weight`
                                                        ]
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor={`goods-${index}-rate-type`}
                                                    required
                                                >
                                                    Frt. Type
                                                </Label>
                                                <select
                                                    id={`goods-${index}-rate-type`}
                                                    name={`goods[${index}][freight_rate_type]`}
                                                    aria-label={`Freight type row ${index + 1}`}
                                                    className={fieldClass}
                                                    value={
                                                        row.freight_rate_type
                                                    }
                                                    onChange={(e) =>
                                                        updateGoodsRow(
                                                            index,
                                                            {
                                                                freight_rate_type:
                                                                    e.target
                                                                        .value,
                                                            },
                                                            'other',
                                                        )
                                                    }
                                                    required
                                                >
                                                    {PARTLOAD_FREIGHT_TYPE_OPTIONS.map(
                                                        (opt) => (
                                                            <option
                                                                key={opt.value}
                                                                value={
                                                                    opt.value
                                                                }
                                                            >
                                                                {opt.label}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>

                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor={`goods-${index}-rate`}
                                                    required
                                                >
                                                    Frt. Rate
                                                </Label>
                                                <NumericInput
                                                    id={`goods-${index}-rate`}
                                                    name={`goods[${index}][freight_rate]`}
                                                    aria-label={`Freight rate row ${index + 1}`}
                                                    decimals={2}
                                                    className={
                                                        numericInputClass
                                                    }
                                                    value={row.freight_rate}
                                                    onChange={(value) =>
                                                        updateGoodsRow(
                                                            index,
                                                            {
                                                                freight_rate:
                                                                    value,
                                                            },
                                                            'other',
                                                        )
                                                    }
                                                    aria-required
                                                />
                                                <InputError
                                                    message={
                                                        errors[
                                                            `goods.${index}.freight_rate`
                                                        ]
                                                    }
                                                />
                                            </div>

                                            <div className="space-y-1">
                                                <Label>Goods Frt.</Label>
                                                <div className="flex h-9 items-center justify-end rounded-md border border-dashed border-border bg-muted/40 px-3 text-sm font-semibold tabular-nums">
                                                    {mayViewFreight
                                                        ? formatAmount(
                                                              preview ?? 0,
                                                          )
                                                        : '—'}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-2 px-2 pt-2">
                            <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                <span>
                                    Units:{' '}
                                    <strong className="text-foreground">
                                        {summary.totalPackages}
                                    </strong>
                                </span>
                                <span>
                                    Charged weight:{' '}
                                    <strong className="text-foreground">
                                        {formatWeightKg(summary.totalChargedKg)}
                                    </strong>
                                </span>
                                {mayViewFreight ? (
                                    <span>
                                        Line freight:{' '}
                                        <strong className="text-foreground">
                                            {formatAmount(summary.totalFreight)}
                                        </strong>
                                    </span>
                                ) : null}
                            </div>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setGoods((curr) => [
                                        ...curr,
                                        emptyPartloadBiltyGoods(),
                                    ])
                                }
                            >
                                + Add Goods Row
                            </Button>
                        </div>
                    </PartloadBiltyFormSection>

                    {/* 3. Charges & Total */}
                    <PartloadBiltyFormSection
                        step={3}
                        title="Charges & Total"
                        accent="charges"
                    >
                        <div className="grid gap-4 lg:grid-cols-12">
                            <div className="space-y-2 lg:col-span-7">
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1">
                                        <Label>Total Freight</Label>
                                        <Input
                                            value={
                                                mayViewFreight
                                                    ? formatFixed(
                                                          summary.totalFreight,
                                                          2,
                                                      )
                                                    : '—'
                                            }
                                            readOnly
                                            disabled
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="bilty_charge">
                                            Bilty Charge
                                        </Label>
                                        <NumericInput
                                            id="bilty_charge"
                                            decimals={2}
                                            className={numericInputClass}
                                            value={biltyCharge}
                                            onChange={setBiltyCharge}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="surcharge">
                                            Surcharge
                                        </Label>
                                        <NumericInput
                                            id="surcharge"
                                            decimals={2}
                                            className={numericInputClass}
                                            value={surcharge}
                                            onChange={setSurcharge}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="handling_charge">
                                            Handling Charge
                                        </Label>
                                        <NumericInput
                                            id="handling_charge"
                                            decimals={2}
                                            className={numericInputClass}
                                            value={handlingCharge}
                                            onChange={setHandlingCharge}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cartage">Cartage</Label>
                                        <NumericInput
                                            id="cartage"
                                            decimals={2}
                                            className={numericInputClass}
                                            value={cartage}
                                            onChange={handleCartageChange}
                                        />
                                    </div>
                                    {cartageAmount > 0 ? (
                                        <>
                                            <div className="space-y-1">
                                                <Label
                                                    htmlFor="cartage_type"
                                                    required
                                                >
                                                    Cartage Mode
                                                </Label>
                                                <select
                                                    id="cartage_type"
                                                    className={fieldClass}
                                                    value={cartageType}
                                                    onChange={(e) => {
                                                        const next =
                                                            e.target.value;
                                                        setCartageType(next);
                                                        if (next !== 'Due') {
                                                            setCartageAccountId(
                                                                '',
                                                            );
                                                        }
                                                    }}
                                                >
                                                    <option value="">
                                                        Select
                                                    </option>
                                                    <option value="Cash">
                                                        Cash
                                                    </option>
                                                    <option value="Due">
                                                        Due
                                                    </option>
                                                </select>
                                                <InputError
                                                    message={
                                                        errors.cartage_type
                                                    }
                                                />
                                            </div>
                                            {cartageType === 'Due' &&
                                            bankCashAccounts.length > 0 ? (
                                                <div className="space-y-1">
                                                    <SearchableBankCashSelect
                                                        id="cartage_account_id"
                                                        name="cartage_account_id"
                                                        label="Cartage account"
                                                        accounts={
                                                            bankCashAccounts
                                                        }
                                                        value={cartageAccountId}
                                                        onValueChange={
                                                            setCartageAccountId
                                                        }
                                                        required
                                                        error={
                                                            errors.cartage_account_id
                                                        }
                                                        placeholder="Search and select account..."
                                                    />
                                                </div>
                                            ) : null}
                                        </>
                                    ) : null}
                                    <div className="space-y-1">
                                        <Label htmlFor="risk_dd_charge">
                                            Risk / Door Delivery
                                        </Label>
                                        <NumericInput
                                            id="risk_dd_charge"
                                            decimals={2}
                                            className={numericInputClass}
                                            value={riskDdCharge}
                                            onChange={setRiskDdCharge}
                                        />
                                    </div>
                                </div>
                                <InputError
                                    message={errors.additional_charges}
                                />

                                <PartloadBiltySubPanel
                                    title="Addon Charges"
                                    action={
                                        <button
                                            type="button"
                                            className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                            onClick={() =>
                                                setAddonCharges((curr) => [
                                                    ...curr,
                                                    {
                                                        description: '',
                                                        amount: '',
                                                    },
                                                ])
                                            }
                                        >
                                            + Add
                                        </button>
                                    }
                                >
                                    {addonCharges.length === 0 ? (
                                        <p className="text-xs text-muted-foreground">
                                            No addon charges added.
                                        </p>
                                    ) : (
                                        <div className="space-y-2">
                                            {addonCharges.map((row, idx) => (
                                                <div
                                                    key={idx}
                                                    className="flex gap-2"
                                                >
                                                    <Input
                                                        value={row.description}
                                                        onChange={(e) =>
                                                            setAddonCharges(
                                                                (curr) =>
                                                                    curr.map(
                                                                        (
                                                                            item,
                                                                            i,
                                                                        ) =>
                                                                            i ===
                                                                            idx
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
                                                        placeholder="Particulars"
                                                    />
                                                    <NumericInput
                                                        decimals={2}
                                                        className="w-36"
                                                        value={row.amount}
                                                        onChange={(value) =>
                                                            setAddonCharges(
                                                                (curr) =>
                                                                    curr.map(
                                                                        (
                                                                            item,
                                                                            i,
                                                                        ) =>
                                                                            i ===
                                                                            idx
                                                                                ? {
                                                                                      ...item,
                                                                                      amount: value,
                                                                                  }
                                                                                : item,
                                                                    ),
                                                            )
                                                        }
                                                    />
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="destructive"
                                                        onClick={() =>
                                                            setAddonCharges(
                                                                (curr) =>
                                                                    curr.filter(
                                                                        (
                                                                            _,
                                                                            i,
                                                                        ) =>
                                                                            i !==
                                                                            idx,
                                                                    ),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </Button>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </PartloadBiltySubPanel>
                            </div>

                            <div className="space-y-3 rounded-lg border bg-muted/20 p-4 lg:col-span-5">
                                {gstLiabilityApplicable ? (
                                    <div className="space-y-1">
                                        <Label htmlFor="gst_liability_by">
                                            GST Liability By
                                        </Label>
                                        <select
                                            id="gst_liability_by"
                                            className={fieldClass}
                                            value={gstLiabilityBy}
                                            onChange={(e) =>
                                                setGstLiabilityBy(
                                                    e.target.value,
                                                )
                                            }
                                        >
                                            {gstLiabilityOptions.map((opt) => (
                                                <option
                                                    key={opt.value}
                                                    value={opt.value}
                                                >
                                                    {opt.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                ) : null}
                                <GstPayableByFields
                                    applicable={gstPayableByApplicable}
                                    options={gstPayableByOptions}
                                    selection={gstPayableBySelection}
                                    partyId={gstPayableByPartyId}
                                    searchUrl={urls.parties_options}
                                    errors={errors}
                                    onSelectionChange={(next) => {
                                        setGstPayableBySelection(next);
                                        if (next !== 'other') {
                                            setGstPayableByPartyId('');
                                            setGstPayableByParty(null);
                                        }
                                    }}
                                    onPartyChange={setGstPayableByPartyId}
                                    onPartySelected={setGstPayableByParty}
                                />
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">
                                        GST ({summary.gstRate}%)
                                    </span>
                                    <span>
                                        {mayViewFreight
                                            ? formatAmount(summary.gstAmount)
                                            : '—'}
                                    </span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">
                                        Sub Total
                                    </span>
                                    <span>
                                        {mayViewFreight
                                            ? formatAmount(summary.subTotal)
                                            : '—'}
                                    </span>
                                </div>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    <div className="space-y-1">
                                        <Label htmlFor="less_advance_received">
                                            Less Advance Received
                                        </Label>
                                        <NumericInput
                                            id="less_advance_received"
                                            decimals={2}
                                            value={lessAdvanceReceived}
                                            onChange={(v) => {
                                                setLessAdvanceReceived(v);
                                                if (
                                                    !v ||
                                                    (parseNumeric(v) ?? 0) <= 0
                                                ) {
                                                    setAdvancePaymentMode('');
                                                }
                                            }}
                                        />
                                        <InputError
                                            message={
                                                errors.less_advance_received
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="advance_payment_mode"
                                            required={summary.advance > 0}
                                        >
                                            Advance Mode
                                        </Label>
                                        <select
                                            id="advance_payment_mode"
                                            className={fieldClass}
                                            value={advancePaymentMode}
                                            onChange={(e) =>
                                                setAdvancePaymentMode(
                                                    e.target.value,
                                                )
                                            }
                                            disabled={summary.advance <= 0}
                                        >
                                            <option value="">None</option>
                                            <option value="cash">Cash</option>
                                            <option value="bank">Bank</option>
                                        </select>
                                        <InputError
                                            message={
                                                errors.advance_payment_mode
                                            }
                                        />
                                    </div>
                                </div>
                                <div className="flex items-center justify-between border-t pt-3">
                                    <span className="text-sm font-semibold">
                                        TOTAL AMOUNT
                                    </span>
                                    <span className="text-xl font-bold text-[#2FB36F]">
                                        {mayViewFreight
                                            ? formatAmount(summary.totalAmount)
                                            : '—'}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </PartloadBiltyFormSection>

                    {/* 4. Additional Details */}
                    <PartloadBiltyFormSection
                        step={4}
                        title="Additional Details"
                        accent="shipment"
                    >
                        <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                            <div className="space-y-1">
                                <Label htmlFor="external_gr_number">
                                    Private Marka
                                </Label>
                                <Input
                                    id="external_gr_number"
                                    value={externalGrNumber}
                                    onChange={(e) =>
                                        setExternalGrNumber(e.target.value)
                                    }
                                    placeholder="Optional"
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="delivery_at">Delivery At</Label>
                                <Input
                                    id="delivery_at"
                                    value={deliveryAt}
                                    onChange={(e) =>
                                        setDeliveryAt(e.target.value)
                                    }
                                    placeholder="Door delivery / location"
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="weight_actual_kg">
                                    Weight Actual (KG)
                                </Label>
                                <Input
                                    id="weight_actual_kg"
                                    value={formatWeightKg(
                                        summary.totalActualKg,
                                    )}
                                    readOnly
                                    disabled
                                    className="h-9 tabular-nums"
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="goods_value">
                                    Declared Value
                                </Label>
                                <NumericInput
                                    id="goods_value"
                                    decimals={2}
                                    className={numericInputClass}
                                    value={goodsValue}
                                    onChange={setGoodsValue}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="client_invoice_number">
                                    Invoice No.
                                </Label>
                                <Input
                                    id="client_invoice_number"
                                    value={clientInvoiceNumber}
                                    onChange={(e) =>
                                        setClientInvoiceNumber(e.target.value)
                                    }
                                    placeholder="Optional"
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="client_reference_number">
                                    Client Reference Number
                                </Label>
                                <Input
                                    id="client_reference_number"
                                    value={clientReferenceNumber}
                                    onChange={(e) =>
                                        setClientReferenceNumber(e.target.value)
                                    }
                                    placeholder="Optional"
                                    maxLength={100}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="lc_number">LC Number</Label>
                                <Input
                                    id="lc_number"
                                    value={lcNumber}
                                    onChange={(e) =>
                                        setLcNumber(e.target.value)
                                    }
                                    placeholder="Optional"
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="lc_date">LC Date</Label>
                                <Input
                                    id="lc_date"
                                    type="date"
                                    value={lcDate}
                                    onChange={(e) => setLcDate(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="seal_number">Seal Number</Label>
                                <Input
                                    id="seal_number"
                                    value={sealNumber}
                                    onChange={(e) =>
                                        setSealNumber(e.target.value)
                                    }
                                    placeholder="Optional"
                                />
                            </div>
                        </div>
                    </PartloadBiltyFormSection>

                    {/* 5. E-Way Bills */}
                    <PartloadBiltyFormSection
                        step={5}
                        title="E-Way Bills"
                        accent="shipment"
                    >
                        <PartloadBiltySubPanel
                            title="E-Way Bills"
                            action={
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setEwayBills((curr) => [
                                            ...curr,
                                            {
                                                ewb_number: '',
                                                ewb_date: '',
                                                valid_until: '',
                                            },
                                        ])
                                    }
                                >
                                    + Add E-Way Bill
                                </Button>
                            }
                        >
                            {ewayBills.length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    No E-Way Bills added yet.
                                </p>
                            ) : (
                                <div className="space-y-3">
                                    {ewayBills.map((ewb, idx) => (
                                        <PartloadEwayBillRow
                                            key={idx}
                                            row={ewb}
                                            index={idx}
                                            onChange={(patch) =>
                                                setEwayBills((curr) =>
                                                    curr.map((item, i) =>
                                                        i === idx
                                                            ? {
                                                                  ...item,
                                                                  ...patch,
                                                              }
                                                            : item,
                                                    ),
                                                )
                                            }
                                            onRemove={() =>
                                                setEwayBills((curr) =>
                                                    curr.filter(
                                                        (_, i) => i !== idx,
                                                    ),
                                                )
                                            }
                                        />
                                    ))}
                                </div>
                            )}
                        </PartloadBiltySubPanel>
                    </PartloadBiltyFormSection>

                    <PartloadBiltyFormActions>
                        <CreateFormDraftClearButton
                            enabled={mode === 'create'}
                            disabled={submitting}
                            onClear={draft.clearDraftAndReload}
                        />
                        <Button variant="outline" asChild>
                            <Link href={urls.index}>Cancel</Link>
                        </Button>
                        <Button
                            type="submit"
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                            disabled={submitting}
                        >
                            {mode === 'create'
                                ? 'Review & Save Bilty'
                                : 'Review & Update Bilty'}
                        </Button>
                    </PartloadBiltyFormActions>
                </form>
            </PartloadBiltyFormPage>

            <PartloadBiltyConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={biltyReview}
                declaredValueWarning={
                    declaredBelowTotal
                        ? `Declared value (${formatAmount(declaredNum)}) is less than the Total Amount (${formatAmount(summary.totalAmount)}).`
                        : null
                }
                acknowledged={ackDeclaredBelowTotal}
                onAcknowledgedChange={setAckDeclaredBelowTotal}
                processing={submitting}
                errors={confirmErrors}
                onConfirm={() => submitPayload(false)}
                secondaryAction={{
                    label: 'Save & Print',
                    onClick: () => submitPayload(true),
                }}
            />

            {catalogueSheetTarget !== null ? (
                <QuickCreateCatalogueSheet
                    open
                    onOpenChange={(open) => {
                        if (!open) {
                            setCatalogueSheetTarget(null);
                        }
                    }}
                    title={
                        catalogueSheetTarget.type === 'goods_type'
                            ? 'Goods Type'
                            : 'Package Type'
                    }
                    storeUrl={
                        catalogueSheetTarget.type === 'goods_type'
                            ? (urls.goods_types_store ?? '')
                            : (urls.package_types_store ?? '')
                    }
                    usesHsn={catalogueSheetTarget.type === 'goods_type'}
                    onCreated={(item: QuickCreatedCatalogueItem) => {
                        if (catalogueSheetTarget.type === 'goods_type') {
                            setGoodsTypes((curr) => [...curr, item]);
                            updateGoodsRow(
                                catalogueSheetTarget.rowIndex,
                                {
                                    goods_type_id: item.id,
                                    hsn_code: item.hsn_code ?? '',
                                },
                                'other',
                            );
                        } else {
                            setPackageTypes((curr) => [...curr, item]);
                            updateGoodsRow(
                                catalogueSheetTarget.rowIndex,
                                { package_type_id: item.id },
                                'other',
                            );
                        }
                        setCatalogueSheetTarget(null);
                    }}
                />
            ) : null}
        </>
    );
}
