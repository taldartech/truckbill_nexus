import { Head, Link, router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import InputError from '@/components/input-error';
import {
    QuickCreateCatalogueSheet,
    type QuickCreatedCatalogueItem,
} from '@/components/masters/quick-create-catalogue-sheet';
import {
    QuickCreateStationSheet,
    type QuickCreatedStation,
} from '@/components/masters/quick-create-station-sheet';
import {
    PartloadBiltyConfirmationDialog,
    type PartloadBiltyConfirmationReview,
} from '@/components/partload/partload-bilty-confirmation-dialog';
import { QuickAddControl } from '@/components/quick-add-control';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    computeFreightPreview,
    emptyBiltyGoods,
    isUnitsRequired,
    mapGoodsFromReceipt,
    packageCountError,
    syncGoodsRow,
    type BiltyGoodsFieldSource,
    type BiltyGoodsRow,
} from '@/lib/bilty-goods';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatQuantity,
    formatRate,
    formatWeightMt,
} from '@/lib/display-format';
import {
    FREIGHT_RATE_TYPE_OPTIONS,
    freightRateTypeLabel,
} from '@/lib/freight-rate-type-options';
import {
    formatFixed,
    mtToKg,
    normalizeEditableDecimal,
    parseNumeric,
} from '@/lib/operational-weight';
import {
    LrfActions,
    LrfInnerPanel,
    LrfPage,
    LrfPartyCard,
    LrfPartyMetaGrid,
    LrfRouteConnector,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';

type Option = { value: string; label: string };
type NamedOption = {
    id: string;
    name: string;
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
    reference_by?: string | null;
    reference_by_party_id?: string | null;
    reference_by_party_name?: string | null;
    freight_payment_term?: string | null;
    gst_liability_by?: string | null;
    less_advance_received?: string | null;
    advance_payment_mode?: string | null;
    goods: Array<{
        id?: string | null;
        goods_type_id: string | null;
        package_type_id: string | null;
        goods_description: string | null;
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
    formOptions: {
        rateTypeOptions: Option[];
        consignors: PartyOption[];
        consignees: PartyOption[];
        billingCustomers?: PartyOption[];
        stations: NamedOption[];
        goodsTypes: NamedOption[];
        packageTypes: NamedOption[];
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
    { key: 'billingCustomer', label: 'Billing Customer' },
    { key: 'gstLiability', label: 'GST Liability' },
    { key: 'grNumber', label: 'GR No.' },
    { key: 'clientInvoiceNumber', label: 'Client Invoice No.' },
    { key: 'declaredValue', label: 'Declared Value' },
    { key: 'referenceBy', label: 'Reference By' },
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
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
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

export default function PartloadBiltyForm({
    mode,
    bilty,
    formOptions,
    gstSettings,
    paymentTermOptions,
    gstLiabilityOptions,
    permissions,
    urls,
}: PartloadBiltyFormProps) {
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
    const [goodsTypes, setGoodsTypes] = useState<NamedOption[]>(
        formOptions.goodsTypes ?? [],
    );
    const [packageTypes, setPackageTypes] = useState<NamedOption[]>(
        formOptions.packageTypes ?? [],
    );

    const [numberMode, setNumberMode] = useState<'auto' | 'manual'>('auto');
    const [lrNumber, setLrNumber] = useState(bilty?.lr_number ?? '');
    const [lrDate, setLrDate] = useState(
        mode === 'create' ? todayIsoLocal() : (bilty?.lr_date ?? ''),
    );
    const [paymentTerm, setPaymentTerm] = useState(
        bilty?.freight_payment_term ?? 'to_pay',
    );
    const [fromStationId, setFromStationId] = useState(
        bilty?.from_station_id ?? '',
    );
    const [toStationId, setToStationId] = useState(bilty?.to_station_id ?? '');
    const [consignorPartyId, setConsignorPartyId] = useState(
        bilty?.consignor_party_id ?? '',
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        bilty?.consignee_party_id ?? '',
    );
    const [billingCustomerId, setBillingCustomerId] = useState(
        bilty?.billing_customer_party_id ?? '',
    );
    const [billingManuallyEdited, setBillingManuallyEdited] = useState(
        mode === 'edit',
    );

    const [consignorParty, setConsignorParty] = useState<PartyOption | null>(
        () =>
            findParty(formOptions.consignors ?? [], bilty?.consignor_party_id),
    );
    const [consigneeParty, setConsigneeParty] = useState<PartyOption | null>(
        () =>
            findParty(formOptions.consignees ?? [], bilty?.consignee_party_id),
    );
    const [billingParty, setBillingParty] = useState<PartyOption | null>(() =>
        findParty(
            formOptions.billingCustomers ?? [],
            bilty?.billing_customer_party_id,
        ),
    );

    const [goods, setGoods] = useState<BiltyGoodsRow[]>(() =>
        bilty ? mapGoodsFromReceipt(bilty.goods) : [emptyBiltyGoods()],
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

    const [biltyCharge, setBiltyCharge] = useState(initialSplit.biltyCharge);
    const [surcharge, setSurcharge] = useState(initialSplit.surcharge);
    const [handlingCharge, setHandlingCharge] = useState(
        initialSplit.handlingCharge,
    );
    const [riskDdCharge, setRiskDdCharge] = useState(initialSplit.riskDdCharge);
    const [cartage, setCartage] = useState(initialSplit.cartage);
    const [addonCharges, setAddonCharges] = useState<ChargeRow[]>(
        initialSplit.addonCharges,
    );

    const [gstLiabilityBy, setGstLiabilityBy] = useState(
        bilty?.gst_liability_by ?? 'Consignee',
    );
    const [lessAdvanceReceived, setLessAdvanceReceived] = useState(
        bilty?.less_advance_received
            ? normalizeEditableDecimal(bilty.less_advance_received, 2)
            : '',
    );
    const [advancePaymentMode, setAdvancePaymentMode] = useState(
        bilty?.advance_payment_mode ?? '',
    );

    const [externalGrNumber, setExternalGrNumber] = useState(
        bilty?.external_gr_number ?? '',
    );
    const [clientInvoiceNumber, setClientInvoiceNumber] = useState(
        bilty?.client_invoice_number ?? '',
    );
    const [goodsValue, setGoodsValue] = useState(
        bilty?.goods_value
            ? normalizeEditableDecimal(bilty.goods_value, 2)
            : '',
    );
    const [referenceByPartyId, setReferenceByPartyId] = useState(
        bilty?.reference_by_party_id ?? '',
    );
    const [referenceBy, setReferenceBy] = useState(bilty?.reference_by ?? '');
    const [ewayBills, setEwayBills] = useState<EwbRow[]>(() =>
        bilty?.eway_bills?.length
            ? bilty.eway_bills.map((ewb) => ({
                  ewb_number: ewb.ewb_number,
                  ewb_date: ewb.ewb_date ?? '',
                  valid_until: ewb.valid_until ?? '',
              }))
            : [],
    );

    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [biltyReview, setBiltyReview] =
        useState<PartloadBiltyConfirmationReview | null>(null);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [ackDeclaredBelowTotal, setAckDeclaredBelowTotal] = useState(false);

    const [stationSheetTarget, setStationSheetTarget] = useState<
        'from' | 'to' | null
    >(null);
    const [catalogueSheetTarget, setCatalogueSheetTarget] = useState<{
        type: 'goods_type' | 'package_type';
        rowIndex: number;
    } | null>(null);

    // Auto-sync Billing Customer from Consignor (Paid) or Consignee (To Pay / FOC) unless manually chosen.
    useEffect(() => {
        if (billingManuallyEdited) {
            return;
        }
        if (paymentTerm === 'paid' && consignorPartyId) {
            setBillingCustomerId(consignorPartyId);
            setBillingParty(consignorParty);
        } else if (
            (paymentTerm === 'to_pay' || paymentTerm === 'foc') &&
            consigneePartyId
        ) {
            setBillingCustomerId(consigneePartyId);
            setBillingParty(consigneeParty);
        }
    }, [
        billingManuallyEdited,
        consigneeParty,
        consigneePartyId,
        consignorParty,
        consignorPartyId,
        paymentTerm,
    ]);

    const applyPartyChargeDefaults = (party: PartyOption | null) => {
        if (!party) {
            return;
        }
        if (
            biltyCharge === '' &&
            party.default_bilty_charge &&
            parseNumeric(party.default_bilty_charge)
        ) {
            setBiltyCharge(
                normalizeEditableDecimal(party.default_bilty_charge, 2),
            );
        }
        if (
            surcharge === '' &&
            party.default_surcharge &&
            parseNumeric(party.default_surcharge)
        ) {
            setSurcharge(normalizeEditableDecimal(party.default_surcharge, 2));
        }
        if (
            handlingCharge === '' &&
            party.default_handling_charge &&
            parseNumeric(party.default_handling_charge)
        ) {
            setHandlingCharge(
                normalizeEditableDecimal(party.default_handling_charge, 2),
            );
        }
    };

    const summary = useMemo(() => {
        const totalPackages = goods.reduce((sum, row) => {
            const n = parseNumeric(row.package_count);
            return sum + (n ?? 0);
        }, 0);
        const totalActualMt = goods.reduce((sum, row) => {
            const n = parseNumeric(row.actual_weight);
            return sum + (n ?? 0);
        }, 0);
        const totalChargedMt = goods.reduce((sum, row) => {
            const n = parseNumeric(row.charged_weight);
            return sum + (n ?? 0);
        }, 0);
        const totalFreight = goods.reduce((sum, row) => {
            const n = computeFreightPreview(row);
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
            totalActualMt,
            totalChargedMt,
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
                    ? syncGoodsRow(row, patch, source, nextTouched)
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
        if (!billingCustomerId) {
            next.billing_customer_party_id = 'Billing Customer is required.';
        }
        if (summary.advance > 0 && !advancePaymentMode) {
            next.advance_payment_mode =
                'Select Cash or Bank for Less Advance Received.';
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
            if (rate === null || rate <= 0) {
                next[`goods.${index}.freight_rate`] =
                    'Rate must be greater than 0.';
            }
        });

        return next;
    };

    const submitPayload = (saveAndPrint: boolean) => {
        const target = mode === 'create' ? urls.store! : urls.update!;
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
            billing_customer_party_id: billingCustomerId,
            freight_payment_term: paymentTerm,
            gst_liability_by: gstLiabilityBy,
            less_advance_received:
                summary.advance > 0 ? formatFixed(summary.advance, 2) : '0',
            advance_payment_mode:
                summary.advance > 0 ? advancePaymentMode : null,
            goods_value: goodsValue.trim() || null,
            external_gr_number: externalGrNumber.trim() || null,
            client_invoice_number: clientInvoiceNumber.trim() || null,
            reference_by_party_id: referenceByPartyId || null,
            reference_by: referenceBy.trim() || null,
            save_and_print: saveAndPrint,
            goods: goods.map((row) => ({
                goods_type_id: row.goods_type_id || null,
                package_type_id: row.package_type_id || null,
                goods_description: row.goods_description.trim() || null,
                package_count: row.package_count.trim() || null,
                actual_weight: mtToKg(row.actual_weight),
                charged_weight: mtToKg(row.charged_weight),
                freight_rate_type: row.freight_rate_type,
                rate_semantics: 'weight_mt',
                freight_rate: row.freight_rate || '0',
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
            onSuccess: () => setConfirmOpen(false),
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
    const billingPartyName =
        billingParty?.name ??
        findParty(
            [
                ...(formOptions.billingCustomers ?? []),
                ...(formOptions.consignors ?? []),
                ...(formOptions.consignees ?? []),
            ],
            billingCustomerId,
        )?.name ??
        '—';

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
            billingCustomer: billingPartyName,
            gstLiability: gstLiabilityBy,
            grNumber: externalGrNumber.trim(),
            clientInvoiceNumber: clientInvoiceNumber.trim(),
            declaredValue: goodsValue.trim() ? formatAmount(goodsValue) : '',
            referenceBy: referenceBy.trim(),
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
                ? ` @ ${formatRate(row.freight_rate)} = ${amount(computeFreightPreview(row))}`
                : '';
            values[`goods${index}`] =
                `${goodsTypeName(row)} · ${formatQuantity(row.package_count)} units · ${formatWeightMt(row.charged_weight)} · ${freightRateTypeLabel(row.freight_rate_type)}${rate}`;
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

        return diffScalarFields(originalComparable, current, [
            ...BILTY_COMPARISON_FIELDS,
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
                billingCustomer: billingPartyName,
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
            billingCustomer: billingPartyName,
            referenceBy: referenceBy.trim(),
            consignor: consignorParty?.name ?? '—',
            consignee: consigneeParty?.name ?? '—',
            from: fromStationName,
            to: toStationName,
            grNumber: externalGrNumber.trim(),
            clientInvoiceNumber: clientInvoiceNumber.trim(),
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
                actualWeightMt: row.actual_weight,
                chargedWeightMt: row.charged_weight,
                rateType: freightRateTypeLabel(row.freight_rate_type),
                rate: mayViewFreight ? row.freight_rate : null,
                freight: mayViewFreight ? computeFreightPreview(row) : null,
            })),
            totals: {
                units: summary.totalPackages,
                actualMt: summary.totalActualMt,
                chargedMt: summary.totalChargedMt,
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
                      gstLiability: gstLiabilityBy,
                      gstAddedToTotal: gstLiabilityBy === 'Transporter',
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
            <LrfPage
                title={
                    mode === 'create'
                        ? 'Add Partload Bilty'
                        : `Edit Partload Bilty ${bilty?.lr_number ?? ''}`
                }
                subtitle="Booking, parties, goods, charges & shipment"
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
                    {/* 1. Booking */}
                    <LrfSection
                        step={1}
                        title="Booking"
                        description="Payment, route, bilty number & date"
                        tone="receipt"
                    >
                        <div className="grid gap-3 md:grid-cols-3 lg:grid-cols-5">
                            <div className="space-y-1">
                                <Label htmlFor="freight_payment_term">
                                    Payment Term
                                </Label>
                                <select
                                    id="freight_payment_term"
                                    className={fieldClass}
                                    value={paymentTerm}
                                    onChange={(e) =>
                                        setPaymentTerm(e.target.value)
                                    }
                                >
                                    {paymentTermOptions.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor="from_station_id" required>
                                    From Station
                                </Label>
                                <QuickAddControl
                                    canAdd={canQuickCreateStations}
                                    addLabel="Add"
                                    addAriaLabel="Add from station"
                                    onAdd={() => setStationSheetTarget('from')}
                                >
                                    <select
                                        id="from_station_id"
                                        className={fieldClass}
                                        value={fromStationId}
                                        onChange={(e) =>
                                            setFromStationId(e.target.value)
                                        }
                                        required
                                    >
                                        <option value="">Select Station</option>
                                        {stations.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </select>
                                </QuickAddControl>
                                <InputError message={errors.from_station_id} />
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor="to_station_id" required>
                                    To Station
                                </Label>
                                <QuickAddControl
                                    canAdd={canQuickCreateStations}
                                    addLabel="Add"
                                    addAriaLabel="Add to station"
                                    onAdd={() => setStationSheetTarget('to')}
                                >
                                    <select
                                        id="to_station_id"
                                        className={fieldClass}
                                        value={toStationId}
                                        onChange={(e) =>
                                            setToStationId(e.target.value)
                                        }
                                        required
                                    >
                                        <option value="">Select Station</option>
                                        {stations.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </select>
                                </QuickAddControl>
                                <InputError message={errors.to_station_id} />
                            </div>

                            <div className="space-y-1">
                                <Label
                                    htmlFor="lr_number"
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
                                            <option value="auto">Auto</option>
                                            <option value="manual">
                                                Manual
                                            </option>
                                        </select>
                                        {numberMode === 'manual' ? (
                                            <Input
                                                id="lr_number"
                                                value={lrNumber}
                                                onChange={(e) =>
                                                    setLrNumber(e.target.value)
                                                }
                                                placeholder="Enter Bilty#"
                                                required
                                            />
                                        ) : (
                                            <Input
                                                value="Auto"
                                                readOnly
                                                disabled
                                            />
                                        )}
                                    </div>
                                ) : (
                                    <Input
                                        value={bilty?.lr_number ?? ''}
                                        readOnly
                                        disabled
                                    />
                                )}
                                <InputError message={errors.lr_number} />
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor="lr_date">Bilty Date</Label>
                                <Input
                                    id="lr_date"
                                    type="date"
                                    value={lrDate}
                                    onChange={(e) => setLrDate(e.target.value)}
                                />
                                <InputError message={errors.lr_date} />
                            </div>
                        </div>

                        {fromStationId && toStationId ? (
                            <div className="mt-3">
                                <LrfRouteConnector
                                    routeHint={`${fromStationName} → ${toStationName}`}
                                    ready
                                />
                            </div>
                        ) : null}
                    </LrfSection>

                    {/* 2. Parties */}
                    <LrfSection
                        step={2}
                        title="Parties"
                        description="Consignor, consignee & billing customer"
                        tone="route"
                    >
                        <div className="grid items-stretch gap-3 md:grid-cols-3">
                            <LrfPartyCard badgeTone="from">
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
                                    role="consignor"
                                    createStoreUrl={urls.parties_store}
                                    createHref={urls.parties_create}
                                    createLabel="Add"
                                    createRole="consignor"
                                />
                                <InputError
                                    message={errors.consignor_party_id}
                                />
                                <LrfPartyMetaGrid
                                    columns={2}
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
                            </LrfPartyCard>

                            <LrfPartyCard badgeTone="to">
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
                                        applyPartyChargeDefaults(opt);
                                    }}
                                    searchUrl={urls.parties_options}
                                    role="consignee"
                                    createStoreUrl={urls.parties_store}
                                    createHref={urls.parties_create}
                                    createLabel="Add"
                                    createRole="consignee"
                                />
                                <InputError
                                    message={errors.consignee_party_id}
                                />
                                <LrfPartyMetaGrid
                                    columns={2}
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
                            </LrfPartyCard>

                            <LrfPartyCard badgeTone="to">
                                <SearchablePartySelect
                                    id="billing_customer_party_id"
                                    name="billing_customer_party_id"
                                    label="Billing Customer"
                                    required
                                    options={formOptions.billingCustomers ?? []}
                                    value={billingCustomerId}
                                    onValueChange={(id) => {
                                        setBillingManuallyEdited(true);
                                        setBillingCustomerId(id);
                                    }}
                                    onPartyChange={(opt) => {
                                        setBillingParty(opt);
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
                                    message={errors.billing_customer_party_id}
                                />
                                <LrfPartyMetaGrid
                                    columns={2}
                                    items={[
                                        {
                                            label: 'State',
                                            value: billingParty?.state ?? '—',
                                        },
                                        {
                                            label: 'City',
                                            value: billingParty?.city ?? '—',
                                        },
                                        {
                                            label: 'Mobile',
                                            value:
                                                billingParty?.contact_number ??
                                                '—',
                                        },
                                        {
                                            label: 'GSTIN',
                                            value: billingParty?.gstin ?? '—',
                                        },
                                    ]}
                                />
                            </LrfPartyCard>
                        </div>
                    </LrfSection>

                    {/* 3. Goods */}
                    <LrfSection
                        step={3}
                        title="Goods"
                        description="Line items, packing, weight and freight"
                        tone="goods"
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[1360px] table-fixed text-left text-xs">
                                <colgroup>
                                    <col style={{ width: '2.25rem' }} />
                                    <col style={{ width: '14%' }} />
                                    <col style={{ width: '13%' }} />
                                    <col style={{ width: '11%' }} />
                                    <col style={{ width: '5%' }} />
                                    <col style={{ width: '8%' }} />
                                    <col style={{ width: '8.5%' }} />
                                    <col style={{ width: '13.5%' }} />
                                    <col style={{ width: '7%' }} />
                                    <col style={{ width: '8%' }} />
                                    <col style={{ width: '2.75rem' }} />
                                </colgroup>
                                <thead className="border-b text-muted-foreground">
                                    <tr className="whitespace-nowrap">
                                        <th className="px-1.5 py-2">#</th>
                                        <th className="px-1.5 py-2">
                                            Goods Type
                                            <span
                                                data-slot="required-indicator"
                                                className="ml-0.5 text-red-600 dark:text-red-500"
                                                aria-hidden="true"
                                            >
                                                *
                                            </span>
                                        </th>
                                        <th className="px-1.5 py-2">
                                            Package Type
                                        </th>
                                        <th className="px-1.5 py-2">
                                            Description
                                        </th>
                                        <th className="px-1.5 py-2 text-right">
                                            Units
                                            {goods.some((row) =>
                                                isUnitsRequired(row),
                                            ) ? (
                                                <span
                                                    data-slot="required-indicator"
                                                    className="ml-0.5 text-red-600 dark:text-red-500"
                                                    aria-hidden="true"
                                                >
                                                    *
                                                </span>
                                            ) : null}
                                        </th>
                                        <th className="px-1.5 py-2 text-right">
                                            Actual (MT)
                                            <span
                                                data-slot="required-indicator"
                                                className="ml-0.5 text-red-600 dark:text-red-500"
                                                aria-hidden="true"
                                            >
                                                *
                                            </span>
                                        </th>
                                        <th className="px-1.5 py-2 text-right">
                                            Charged (MT)
                                            <span
                                                data-slot="required-indicator"
                                                className="ml-0.5 text-red-600 dark:text-red-500"
                                                aria-hidden="true"
                                            >
                                                *
                                            </span>
                                        </th>
                                        <th className="px-1.5 py-2">
                                            Rate Type
                                            <span
                                                data-slot="required-indicator"
                                                className="ml-0.5 text-red-600 dark:text-red-500"
                                                aria-hidden="true"
                                            >
                                                *
                                            </span>
                                        </th>
                                        <th className="px-1.5 py-2 text-right">
                                            Rate
                                            <span
                                                data-slot="required-indicator"
                                                className="ml-0.5 text-red-600 dark:text-red-500"
                                                aria-hidden="true"
                                            >
                                                *
                                            </span>
                                        </th>
                                        <th className="px-1.5 py-2 text-right">
                                            Freight
                                        </th>
                                        <th className="px-1.5 py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {goods.map((row, index) => {
                                        const preview =
                                            computeFreightPreview(row);
                                        return (
                                            <tr
                                                key={index}
                                                className="border-b align-top"
                                            >
                                                <td className="px-1.5 py-2 pt-3 text-muted-foreground">
                                                    {index + 1}
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <QuickAddControl
                                                        compact
                                                        canAdd={Boolean(
                                                            canQuickCreateCatalogues &&
                                                            urls.goods_types_store,
                                                        )}
                                                        addAriaLabel={`Add goods type row ${index + 1}`}
                                                        onAdd={() =>
                                                            setCatalogueSheetTarget(
                                                                {
                                                                    type: 'goods_type',
                                                                    rowIndex:
                                                                        index,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <select
                                                            name={`goods[${index}][goods_type_id]`}
                                                            aria-label={`Goods type row ${index + 1}`}
                                                            className={
                                                                fieldClass
                                                            }
                                                            value={
                                                                row.goods_type_id
                                                            }
                                                            onChange={(e) =>
                                                                updateGoodsRow(
                                                                    index,
                                                                    {
                                                                        goods_type_id:
                                                                            e
                                                                                .target
                                                                                .value,
                                                                    },
                                                                    'other',
                                                                )
                                                            }
                                                            required
                                                        >
                                                            <option value="">
                                                                Select goods
                                                                type
                                                            </option>
                                                            {goodsTypes.map(
                                                                (g) => (
                                                                    <option
                                                                        key={
                                                                            g.id
                                                                        }
                                                                        value={
                                                                            g.id
                                                                        }
                                                                    >
                                                                        {g.name}
                                                                    </option>
                                                                ),
                                                            )}
                                                        </select>
                                                    </QuickAddControl>
                                                    <InputError
                                                        message={
                                                            errors[
                                                                `goods.${index}.goods_type_id`
                                                            ]
                                                        }
                                                    />
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <QuickAddControl
                                                        compact
                                                        canAdd={Boolean(
                                                            canQuickCreateCatalogues &&
                                                            urls.package_types_store,
                                                        )}
                                                        addAriaLabel={`Add package type row ${index + 1}`}
                                                        onAdd={() =>
                                                            setCatalogueSheetTarget(
                                                                {
                                                                    type: 'package_type',
                                                                    rowIndex:
                                                                        index,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <select
                                                            name={`goods[${index}][package_type_id]`}
                                                            aria-label={`Package type row ${index + 1}`}
                                                            className={
                                                                fieldClass
                                                            }
                                                            value={
                                                                row.package_type_id
                                                            }
                                                            onChange={(e) =>
                                                                updateGoodsRow(
                                                                    index,
                                                                    {
                                                                        package_type_id:
                                                                            e
                                                                                .target
                                                                                .value,
                                                                    },
                                                                    'other',
                                                                )
                                                            }
                                                        >
                                                            <option value="">
                                                                Select packing
                                                            </option>
                                                            {packageTypes.map(
                                                                (p) => (
                                                                    <option
                                                                        key={
                                                                            p.id
                                                                        }
                                                                        value={
                                                                            p.id
                                                                        }
                                                                    >
                                                                        {p.name}
                                                                    </option>
                                                                ),
                                                            )}
                                                        </select>
                                                    </QuickAddControl>
                                                    <InputError
                                                        message={
                                                            errors[
                                                                `goods.${index}.goods_type_id`
                                                            ]
                                                        }
                                                    />
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <Input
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
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <Input
                                                        name={`goods[${index}][package_count]`}
                                                        aria-label={`Units row ${index + 1}`}
                                                        type="number"
                                                        min="1"
                                                        step="1"
                                                        inputMode="numeric"
                                                        className={
                                                            numericInputClass
                                                        }
                                                        required={isUnitsRequired(
                                                            row,
                                                        )}
                                                        value={
                                                            row.package_count
                                                        }
                                                        onChange={(e) =>
                                                            updateGoodsRow(
                                                                index,
                                                                {
                                                                    package_count:
                                                                        e.target
                                                                            .value,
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
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <Input
                                                        name={`goods[${index}][actual_weight]`}
                                                        aria-label={`Actual weight MT row ${index + 1}`}
                                                        type="number"
                                                        min="0"
                                                        step="0.001"
                                                        inputMode="decimal"
                                                        className={
                                                            numericInputClass
                                                        }
                                                        value={
                                                            row.actual_weight
                                                        }
                                                        onChange={(e) =>
                                                            updateGoodsRow(
                                                                index,
                                                                {
                                                                    actual_weight:
                                                                        e.target
                                                                            .value,
                                                                },
                                                                'actual_weight',
                                                            )
                                                        }
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            errors[
                                                                `goods.${index}.actual_weight`
                                                            ]
                                                        }
                                                    />
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <Input
                                                        name={`goods[${index}][charged_weight]`}
                                                        aria-label={`Charged weight MT row ${index + 1}`}
                                                        type="number"
                                                        min="0"
                                                        step="0.001"
                                                        inputMode="decimal"
                                                        className={
                                                            numericInputClass
                                                        }
                                                        value={
                                                            row.charged_weight
                                                        }
                                                        onChange={(e) =>
                                                            updateGoodsRow(
                                                                index,
                                                                {
                                                                    charged_weight:
                                                                        e.target
                                                                            .value,
                                                                },
                                                                'charged_weight',
                                                            )
                                                        }
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            errors[
                                                                `goods.${index}.charged_weight`
                                                            ]
                                                        }
                                                    />
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <select
                                                        name={`goods[${index}][freight_rate_type]`}
                                                        aria-label={`Freight rate type row ${index + 1}`}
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
                                                    >
                                                        {FREIGHT_RATE_TYPE_OPTIONS.map(
                                                            (opt) => (
                                                                <option
                                                                    key={
                                                                        opt.value
                                                                    }
                                                                    value={
                                                                        opt.value
                                                                    }
                                                                >
                                                                    {opt.label}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </td>
                                                <td className="px-1.5 py-2">
                                                    <Input
                                                        name={`goods[${index}][freight_rate]`}
                                                        aria-label={`Freight rate row ${index + 1}`}
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                        inputMode="decimal"
                                                        className={
                                                            numericInputClass
                                                        }
                                                        value={row.freight_rate}
                                                        onChange={(e) =>
                                                            updateGoodsRow(
                                                                index,
                                                                {
                                                                    freight_rate:
                                                                        e.target
                                                                            .value,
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
                                                </td>
                                                <td className="px-1.5 py-2 pt-3 text-right font-semibold tabular-nums">
                                                    {mayViewFreight
                                                        ? formatAmount(
                                                              preview ?? 0,
                                                          )
                                                        : '—'}
                                                </td>
                                                <td className="px-1.5 py-2 pt-2">
                                                    {goods.length > 1 ? (
                                                        <Button
                                                            type="button"
                                                            size="icon"
                                                            variant="ghost"
                                                            className="size-9"
                                                            aria-label={`Remove goods row ${index + 1}`}
                                                            onClick={() =>
                                                                setGoods(
                                                                    (curr) =>
                                                                        curr.filter(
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
                                                            <Trash2 className="size-3.5 text-destructive" />
                                                        </Button>
                                                    ) : null}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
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
                                        {formatWeightMt(summary.totalChargedMt)}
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
                                        emptyBiltyGoods(),
                                    ])
                                }
                            >
                                + Add Goods Row
                            </Button>
                        </div>
                    </LrfSection>

                    {/* 4. Charges & Total */}
                    <LrfSection
                        step={4}
                        title="Charges & Total"
                        description="Freight, extra charges, GST, advance and net amount"
                        tone="goods"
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
                                        <Input
                                            id="bilty_charge"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputMode="decimal"
                                            className={numericInputClass}
                                            value={biltyCharge}
                                            onChange={(e) =>
                                                setBiltyCharge(e.target.value)
                                            }
                                            placeholder="0.00"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="surcharge">
                                            Surcharge
                                        </Label>
                                        <Input
                                            id="surcharge"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputMode="decimal"
                                            className={numericInputClass}
                                            value={surcharge}
                                            onChange={(e) =>
                                                setSurcharge(e.target.value)
                                            }
                                            placeholder="0.00"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="handling_charge">
                                            Handling Charge
                                        </Label>
                                        <Input
                                            id="handling_charge"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputMode="decimal"
                                            className={numericInputClass}
                                            value={handlingCharge}
                                            onChange={(e) =>
                                                setHandlingCharge(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="0.00"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cartage">Cartage</Label>
                                        <Input
                                            id="cartage"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputMode="decimal"
                                            className={numericInputClass}
                                            value={cartage}
                                            onChange={(e) =>
                                                setCartage(e.target.value)
                                            }
                                            placeholder="0.00"
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="risk_dd_charge">
                                            Risk / Door Delivery
                                        </Label>
                                        <Input
                                            id="risk_dd_charge"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputMode="decimal"
                                            className={numericInputClass}
                                            value={riskDdCharge}
                                            onChange={(e) =>
                                                setRiskDdCharge(e.target.value)
                                            }
                                            placeholder="0.00"
                                        />
                                    </div>
                                </div>

                                <LrfInnerPanel
                                    title="Addon Charges"
                                    action={
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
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
                                        </Button>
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
                                                    <Input
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                        className="w-36"
                                                        value={row.amount}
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
                                                                                      amount: e
                                                                                          .target
                                                                                          .value,
                                                                                  }
                                                                                : item,
                                                                    ),
                                                            )
                                                        }
                                                        placeholder="0.00"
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
                                </LrfInnerPanel>
                            </div>

                            <div className="space-y-3 rounded-lg border bg-muted/20 p-4 lg:col-span-5">
                                <div className="space-y-1">
                                    <Label htmlFor="gst_liability_by">
                                        GST Liability By
                                    </Label>
                                    <select
                                        id="gst_liability_by"
                                        className={fieldClass}
                                        value={gstLiabilityBy}
                                        onChange={(e) =>
                                            setGstLiabilityBy(e.target.value)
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
                                        <Input
                                            id="less_advance_received"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            value={lessAdvanceReceived}
                                            onChange={(e) => {
                                                const v = e.target.value;
                                                setLessAdvanceReceived(v);
                                                if (
                                                    !v ||
                                                    (parseNumeric(v) ?? 0) <= 0
                                                ) {
                                                    setAdvancePaymentMode('');
                                                }
                                            }}
                                            placeholder="0.00"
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
                    </LrfSection>

                    {/* 5. Shipment Details */}
                    <LrfSection
                        step={5}
                        title="Shipment Details"
                        description="Marka, invoice, declared value, reference by and e-way bills"
                        tone="optional"
                    >
                        <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                            <div className="space-y-1">
                                <Label htmlFor="external_gr_number">
                                    Private Marka / Ref GR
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
                                <Label htmlFor="goods_value">
                                    Declared Value
                                </Label>
                                <Input
                                    id="goods_value"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    inputMode="decimal"
                                    className={numericInputClass}
                                    value={goodsValue}
                                    onChange={(e) =>
                                        setGoodsValue(e.target.value)
                                    }
                                    placeholder="0.00"
                                />
                            </div>
                            <div className="space-y-1">
                                <SearchablePartySelect
                                    id="reference_by_party_id"
                                    name="reference_by_party_id"
                                    label="Reference By"
                                    options={
                                        bilty?.reference_by_party_id
                                            ? [
                                                  {
                                                      id: bilty.reference_by_party_id,
                                                      name:
                                                          bilty.reference_by_party_name ??
                                                          bilty.reference_by_party_id,
                                                  },
                                              ]
                                            : []
                                    }
                                    value={referenceByPartyId}
                                    onValueChange={(next) => {
                                        setReferenceByPartyId(next);
                                        if (next === '') {
                                            setReferenceBy('');
                                        }
                                    }}
                                    searchUrl={urls.parties_options}
                                    role="general_vendor"
                                    roles={[
                                        'general_vendor',
                                        'customer',
                                        'transporter',
                                    ]}
                                    createStoreUrl={urls.parties_store}
                                    createHref={urls.parties_create}
                                    createLabel="Add"
                                    createRole="customer"
                                />
                            </div>
                        </div>

                        <LrfInnerPanel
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
                                <div className="space-y-2">
                                    {ewayBills.map((ewb, idx) => (
                                        <div
                                            key={idx}
                                            className="grid gap-2 md:grid-cols-4"
                                        >
                                            <Input
                                                value={ewb.ewb_number}
                                                onChange={(e) =>
                                                    setEwayBills((curr) =>
                                                        curr.map((item, i) =>
                                                            i === idx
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
                                                placeholder="E-Way Bill No."
                                            />
                                            <Input
                                                type="date"
                                                value={ewb.ewb_date}
                                                onChange={(e) =>
                                                    setEwayBills((curr) =>
                                                        curr.map((item, i) =>
                                                            i === idx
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
                                            <Input
                                                type="date"
                                                value={ewb.valid_until}
                                                onChange={(e) =>
                                                    setEwayBills((curr) =>
                                                        curr.map((item, i) =>
                                                            i === idx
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
                                            />
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="destructive"
                                                onClick={() =>
                                                    setEwayBills((curr) =>
                                                        curr.filter(
                                                            (_, i) => i !== idx,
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
                        </LrfInnerPanel>
                    </LrfSection>

                    <LrfActions>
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
                    </LrfActions>
                </form>
            </LrfPage>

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

            {/* Quick Create Sheets */}
            {urls.stations_store ? (
                <QuickCreateStationSheet
                    open={stationSheetTarget !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setStationSheetTarget(null);
                        }
                    }}
                    storeUrl={urls.stations_store}
                    onCreated={(created: QuickCreatedStation) => {
                        setStations((curr) => [...curr, created]);
                        if (stationSheetTarget === 'from') {
                            setFromStationId(created.id);
                        } else if (stationSheetTarget === 'to') {
                            setToStationId(created.id);
                        }
                        setStationSheetTarget(null);
                    }}
                />
            ) : null}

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
                    onCreated={(item: QuickCreatedCatalogueItem) => {
                        if (catalogueSheetTarget.type === 'goods_type') {
                            setGoodsTypes((curr) => [...curr, item]);
                            updateGoodsRow(
                                catalogueSheetTarget.rowIndex,
                                { goods_type_id: item.id },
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
