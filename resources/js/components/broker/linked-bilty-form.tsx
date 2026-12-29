import { Head, Link, router, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { GoodsHsnField } from '@/components/bilty/goods-hsn-field';
import {
    GstPayableByFields,
    gstPayableByLabel,
} from '@/components/bilty/gst-payable-by-fields';
import {
    LinkedBiltyConfirmationDialog,
    type LinkedBiltyReview,
} from '@/components/broker/linked-bilty-confirmation-dialog';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { ConfirmationInfoGrid } from '@/components/form-confirmation/confirmation-layout';
import { normalizeComparable } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import InputError from '@/components/input-error';
import { PayeeConfirmationDialog } from '@/components/lorry-receipts/payee-confirmation-dialog';
import { usePayeeTdsPreview } from '@/components/lorry-receipts/use-payee-tds-preview';
import {
    QuickCreateCatalogueSheet,
    type QuickCreatedCatalogueItem,
} from '@/components/masters/quick-create-catalogue-sheet';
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
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import {
    computeFreightPreview,
    emptyBiltyGoods,
    isUnitsRequired,
    packageCountError,
    goodsRowsToPayload,
    mapGoodsFromReceipt,
    masterHsnCode,
    partyLocationText,
    syncGoodsRow,
    type BiltyGoodsFieldSource,
    type BiltyGoodsRow,
    type PersistedBiltyGoodsRow,
} from '@/lib/bilty-goods';
import {
    FREIGHT_RATE_TYPE_OPTIONS,
    freightRateTypeLabel,
} from '@/lib/freight-rate-type-options';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import {
    fetchSelectedPartyOption,
    fetchSelectedVehicleOption,
} from '@/lib/create-form-draft-options';
import { formatInr } from '@/lib/money';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import { parseNumeric } from '@/lib/operational-weight';
import {
    LrfActions,
    LrfDriverTdsSummary,
    LrfOwnerDeclarationWarning,
    isOwnerDeclarationNotSubmitted,
    LrfInnerPanel,
    LrfPage,
    LrfPayPills,
    LrfReceiptCard,
    LrfSection,
    LrfSummaryMetrics,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import {
    formatQuantity,
    formatRate,
    formatWeightMt,
} from '@/lib/display-format';

type NamedOption = { id: string; name: string; hsn_code?: string | null };
type PayeeType = 'owner' | 'agency' | '';

type StationOption = {
    id: string;
    name: string;
    city?: string | null;
    state?: string | null;
};

type MemberValues = {
    lorry_receipt_id: string | null;
    lr_number: string | null;
    billing_customer_party_id: string | null;
    consignor_party_id: string | null;
    consignee_party_id: string | null;
    from_station_id?: string | null;
    to_station_id?: string | null;
    from_text: string | null;
    to_text: string | null;
    external_gr_number: string | null;
    client_invoice_number: string | null;
    client_reference_number: string | null;
    lc_number: string | null;
    lc_date: string | null;
    seal_number: string | null;
    gst_payable_by_selection?: string | null;
    gst_payable_by_party_id?: string | null;
    gst_payable_by_party_name?: string | null;
    goods: PersistedBiltyGoodsRow[];
};

export type LinkedBiltyFormValues = {
    lr_date: string | null;
    vehicle_id: string | null;
    vehicle: {
        id: string;
        registration_number: string;
        ownership: string;
        owner_party_id: string | null;
        owner_name: string | null;
        primary_driver_name?: string | null;
    } | null;
    payee_party: {
        id: string;
        name: string;
        contact_number: string | null;
    } | null;
    intended_payee_type: string | null;
    intended_payee_party_id: string | null;
    reference_by_party_id: string | null;
    reference_by: string | null;
    driver_name?: string | null;
    remarks: string | null;
    lrs: MemberValues[];
};

export type LinkedBiltyFormProps = {
    mode: 'create' | 'edit';
    formOptions: {
        consignors: PartyOption[];
        consignees: PartyOption[];
        billingCustomers?: PartyOption[];
        stations?: StationOption[];
        goodsTypes: NamedOption[];
        gstPayableBy?: {
            applicable: boolean;
            options: Array<{ value: string; label: string }>;
        };
        vehicles?: VehicleSelectOption[];
    };
    permissions: {
        can_view_freight: boolean;
        can_quick_create_catalogues?: boolean;
    };
    limits: { min_members: number; max_members: number };
    today: string;
    group: {
        id: string;
        group_number: string;
        vehicle_registration: string | null;
        payee_locked_reason: string | null;
    } | null;
    values: LinkedBiltyFormValues | null;
    editBlockReason: string | null;
    urls: {
        index: string;
        submit: string;
        cancel: string;
        parties_options?: string | null;
        parties_tds_for_payee?: string | null;
        parties_create?: string | null;
        parties_store?: string | null;
        vehicles_options?: string | null;
        vehicles_create?: string | null;
        vehicles_store?: string | null;
        goods_types_store?: string | null;
        stations_store?: string | null;
    };
};

type CardState = {
    key: string;
    lorry_receipt_id: string | null;
    lr_number: string;
    external_gr_number: string;
    client_invoice_number: string;
    client_reference_number: string;
    lc_number: string;
    lc_date: string;
    seal_number: string;
    billing_customer_party_id: string;
    gst_payable_by_selection: string;
    gst_payable_by_party_id: string;
    gst_payable_by_party_name: string;
    consignor_party_id: string;
    consignee_party_id: string;
    from_station_id: string;
    to_station_id: string;
    from_text: string;
    to_text: string;
    goods: BiltyGoodsRow[];
    chargedTouched: boolean[];
};

type LinkedBiltyCreateDraft = {
    lrDate: string;
    vehicleId: string;
    payeeType: PayeeType;
    payeePartyId: string;
    referenceByPartyId: string;
    referenceBy: string;
    remarks: string;
    cards: Array<
        Omit<CardState, 'gst_payable_by_party_name'> & {
            gst_payable_by_party_name?: string;
        }
    >;
};

const PAY_TO_LABEL: Record<string, string> = {
    owner: 'Truck Owner',
    agency: 'Agency',
};

function newKey(): string {
    return typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random()}`;
}

function emptyCard(): CardState {
    return {
        key: newKey(),
        lorry_receipt_id: null,
        lr_number: '',
        external_gr_number: '',
        client_invoice_number: '',
        client_reference_number: '',
        lc_number: '',
        lc_date: '',
        seal_number: '',
        billing_customer_party_id: '',
        gst_payable_by_selection: 'automatic',
        gst_payable_by_party_id: '',
        gst_payable_by_party_name: '',
        consignor_party_id: '',
        consignee_party_id: '',
        from_station_id: '',
        to_station_id: '',
        from_text: '',
        to_text: '',
        goods: [emptyBiltyGoods()],
        chargedTouched: [false],
    };
}

function cardFromValues(member: MemberValues): CardState {
    const goods = mapGoodsFromReceipt(member.goods);

    return {
        key: member.lorry_receipt_id ?? newKey(),
        lorry_receipt_id: member.lorry_receipt_id,
        lr_number: member.lr_number ?? '',
        external_gr_number: member.external_gr_number ?? '',
        client_invoice_number: member.client_invoice_number ?? '',
        client_reference_number: member.client_reference_number ?? '',
        lc_number: member.lc_number ?? '',
        lc_date: member.lc_date ?? '',
        seal_number: member.seal_number ?? '',
        billing_customer_party_id: member.billing_customer_party_id ?? '',
        gst_payable_by_selection:
            member.gst_payable_by_selection || 'automatic',
        gst_payable_by_party_id: member.gst_payable_by_party_id ?? '',
        gst_payable_by_party_name: member.gst_payable_by_party_name ?? '',
        consignor_party_id: member.consignor_party_id ?? '',
        consignee_party_id: member.consignee_party_id ?? '',
        from_station_id: member.from_station_id ?? '',
        to_station_id: member.to_station_id ?? '',
        from_text: member.from_text ?? '',
        to_text: member.to_text ?? '',
        goods,
        chargedTouched: goods.map(
            (row) =>
                row.charged_weight !== '' &&
                row.actual_weight !== '' &&
                row.charged_weight !== row.actual_weight,
        ),
    };
}

function sumBy<T>(rows: T[], pick: (row: T) => number | null): number {
    return rows.reduce((total, row) => total + (pick(row) ?? 0), 0);
}

function cardFreight(card: CardState): number {
    return sumBy(card.goods, computeFreightPreview);
}

function goodsSummaryText(
    goods: BiltyGoodsRow[],
    goodsTypes: NamedOption[],
): string {
    return goods
        .map((row, index) =>
            [
                goodsTypes.find((option) => option.id === row.goods_type_id)
                    ?.name ?? `Goods ${index + 1}`,
                `Units ${row.package_count ? formatQuantity(row.package_count) : '—'}`,
                `Actual ${formatWeightMt(row.actual_weight)}`,
                `Charged ${formatWeightMt(row.charged_weight)}`,
                `Rate ${formatRate(row.freight_rate)} (${freightRateTypeLabel(row.freight_rate_type)})`,
                row.goods_description ? `Desc ${row.goods_description}` : null,
                row.hsn_code?.trim() ? `HSN ${row.hsn_code.trim()}` : null,
            ]
                .filter((part): part is string => part !== null)
                .join(' · '),
        )
        .join(' | ');
}

function pushChange(
    changes: ChangeReview[],
    label: string,
    previousRaw: string,
    nextRaw: string,
    group: string,
): void {
    const previous = normalizeComparable(previousRaw);
    const next = normalizeComparable(nextRaw);
    if (previous === next) {
        return;
    }
    changes.push({
        label,
        previous: previous || '—',
        next: next || '—',
        changeType:
            previous === '' ? 'added' : next === '' ? 'removed' : 'modified',
        group,
    });
}

export function LinkedBiltyForm({
    mode,
    formOptions,
    permissions,
    limits,
    today,
    group,
    values,
    editBlockReason,
    urls,
}: LinkedBiltyFormProps) {
    const isEdit = mode === 'edit';
    const serverErrors = (usePage().props.errors ?? {}) as Record<
        string,
        string | undefined
    >;
    const restored = useRestoredCreateFormDraft<LinkedBiltyCreateDraft>(
        !isEdit,
        CREATE_FORM_KEYS.linkedBilties,
    );
    const initialCards = useMemo(
        () =>
            restored?.cards?.length
                ? mergeCreateFormDraft(
                      Array.from({ length: limits.min_members }, emptyCard),
                      restored.cards,
                  )
                : values?.lrs.length
                  ? values.lrs.map(cardFromValues)
                  : Array.from({ length: limits.min_members }, emptyCard),
        // Initial snapshot only; later prop refreshes must not reset operator edits.
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [],
    );
    const initialVehicle: VehicleSelectOption | null = values?.vehicle
        ? { ...values.vehicle, label: values.vehicle.registration_number }
        : ((formOptions.vehicles ?? []).find(
              (option) =>
                  option.id === (restored?.vehicleId ?? values?.vehicle_id),
          ) ?? null);

    const [lrDate, setLrDate] = useState(
        restored?.lrDate ?? values?.lr_date ?? today,
    );
    const [vehicleId, setVehicleId] = useState(
        restored?.vehicleId ?? values?.vehicle_id ?? '',
    );
    const [vehicle, setVehicle] = useState<VehicleSelectOption | null>(
        initialVehicle,
    );
    const [payeeType, setPayeeType] = useState<PayeeType>(
        restored?.payeeType ??
            (values?.intended_payee_type as PayeeType | null) ??
            '',
    );
    const [payeePartyId, setPayeePartyId] = useState(
        restored?.payeePartyId ?? values?.intended_payee_party_id ?? '',
    );
    const [agencyParty, setAgencyParty] = useState<PartyOption | null>(
        values?.payee_party && values.intended_payee_type === 'agency'
            ? values.payee_party
            : restored?.payeePartyId
              ? {
                    id: restored.payeePartyId,
                    name: 'Selected party',
                }
              : null,
    );
    const [referenceByPartyId, setReferenceByPartyId] = useState(
        restored?.referenceByPartyId ?? values?.reference_by_party_id ?? '',
    );
    const [referenceBy, setReferenceBy] = useState(
        restored?.referenceBy ?? values?.reference_by ?? '',
    );
    const [remarks, setRemarks] = useState(
        restored?.remarks ?? values?.remarks ?? '',
    );
    const [editRemark, setEditRemark] = useState('');
    const [cards, setCards] = useState<CardState[]>(initialCards);
    const [goodsTypes, setGoodsTypes] = useState(formOptions.goodsTypes);
    const [stations, setStations] = useState<StationOption[]>(
        formOptions.stations ?? [],
    );
    const [stationTarget, setStationTarget] = useState<{
        card: number;
        field: 'from_station_id' | 'to_station_id';
    } | null>(null);
    const [pendingVehicleSwitch, setPendingVehicleSwitch] = useState<{
        nextId: string;
        option: VehicleSelectOption | null;
    } | null>(null);
    const [partyNames, setPartyNames] = useState<Record<string, string>>(() => {
        const names: Record<string, string> = {};
        for (const party of [
            ...formOptions.consignors,
            ...formOptions.consignees,
            ...(formOptions.billingCustomers ?? []),
        ]) {
            names[party.id] = party.name;
        }
        if (values?.payee_party) {
            names[values.payee_party.id] = values.payee_party.name;
        }

        return names;
    });
    const referenceByOptions = useMemo(() => {
        const base = formOptions.billingCustomers ?? [];
        if (
            referenceByPartyId !== '' &&
            !base.some((party) => party.id === referenceByPartyId)
        ) {
            const selectedName = partyNames[referenceByPartyId];
            if (selectedName) {
                return [
                    { id: referenceByPartyId, name: selectedName },
                    ...base,
                ];
            }
        }

        return base;
    }, [formOptions.billingCustomers, partyNames, referenceByPartyId]);

    useEffect(() => {
        if (isEdit || vehicleId === '' || vehicle?.id === vehicleId) {
            return;
        }

        const local = (formOptions.vehicles ?? []).find(
            (option) => option.id === vehicleId,
        );
        if (local) {
            setVehicle(local);
            return;
        }

        let cancelled = false;
        void fetchSelectedVehicleOption(urls.vehicles_options, vehicleId).then(
            (option) => {
                if (!cancelled && option) {
                    setVehicle(option);
                }
            },
        );

        return () => {
            cancelled = true;
        };
    }, [
        formOptions.vehicles,
        isEdit,
        urls.vehicles_options,
        vehicle?.id,
        vehicleId,
    ]);

    useEffect(() => {
        if (isEdit || payeeType !== 'agency' || payeePartyId === '') {
            return;
        }
        if (
            agencyParty?.id === payeePartyId &&
            agencyParty.name !== 'Selected party'
        ) {
            return;
        }

        let cancelled = false;
        void fetchSelectedPartyOption(
            urls.parties_options,
            payeePartyId,
            'customer',
        ).then((party) => {
            if (!cancelled && party) {
                setAgencyParty(party);
                setPartyNames((current) =>
                    current[party.id] === party.name
                        ? current
                        : { ...current, [party.id]: party.name },
                );
            }
        });

        return () => {
            cancelled = true;
        };
    }, [
        agencyParty?.id,
        agencyParty?.name,
        isEdit,
        payeePartyId,
        payeeType,
        urls.parties_options,
    ]);

    useEffect(() => {
        if (isEdit) {
            return;
        }

        const missingIds = [
            ...new Set(
                cards.flatMap((card) =>
                    [
                        card.billing_customer_party_id,
                        card.consignor_party_id,
                        card.consignee_party_id,
                        card.gst_payable_by_party_id,
                        referenceByPartyId,
                    ].filter(
                        (id) =>
                            id !== '' &&
                            !partyNames[id] &&
                            !requestedPartyIds.current.has(id),
                    ),
                ),
            ),
        ];
        missingIds.forEach((partyId) => {
            requestedPartyIds.current.add(partyId);
        });
        if (missingIds.length === 0) {
            const namedCards = cards.map((card) => {
                const gstName =
                    card.gst_payable_by_party_id === ''
                        ? ''
                        : (partyNames[card.gst_payable_by_party_id] ??
                          card.gst_payable_by_party_name);
                return gstName === card.gst_payable_by_party_name
                    ? card
                    : { ...card, gst_payable_by_party_name: gstName };
            });
            if (
                namedCards.some(
                    (card, index) =>
                        card.gst_payable_by_party_name !==
                        cards[index]?.gst_payable_by_party_name,
                )
            ) {
                setCards(namedCards);
            }
            return;
        }

        let cancelled = false;
        void Promise.all(
            missingIds.map((partyId) =>
                fetchSelectedPartyOption(
                    urls.parties_options,
                    partyId,
                    'customer',
                ),
            ),
        ).then((parties) => {
            if (cancelled) {
                return;
            }
            setPartyNames((current) => {
                const next = { ...current };
                for (const party of parties) {
                    if (party) {
                        next[party.id] = party.name;
                    }
                }
                return next;
            });
        });

        return () => {
            cancelled = true;
        };
        // Restore party labels from stored IDs after draft load.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cards, isEdit, partyNames, referenceByPartyId, urls.parties_options]);

    const [catalogueTarget, setCatalogueTarget] = useState<{
        card: number;
        row: number;
    } | null>(null);
    const [payeeConfirmOpen, setPayeeConfirmOpen] = useState(false);
    const [showClientErrors, setShowClientErrors] = useState(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [processing, setProcessing] = useState(false);
    const creationKey = useRef(newKey());
    const requestedPartyIds = useRef(new Set<string>());

    const payeeLocked = isEdit && group?.payee_locked_reason != null;
    const ownerPartyId = vehicle?.owner_party_id ?? '';
    const resolvedPayeePartyId =
        payeeType === 'owner' ? ownerPartyId : payeePartyId;
    const payeeName =
        payeeType === 'owner'
            ? (vehicle?.owner_name ?? '—')
            : (agencyParty?.name ?? partyNames[payeePartyId] ?? '—');
    const {
        preview: tdsMeta,
        tdsLabel,
        refresh: refreshPayeeTds,
    } = usePayeeTdsPreview(
        urls.parties_tds_for_payee,
        resolvedPayeePartyId || null,
    );
    const payeeKey =
        vehicleId !== '' && payeeType !== '' && resolvedPayeePartyId !== ''
            ? `${payeeType}:${resolvedPayeePartyId}`
            : null;
    const [confirmedPayeeKey, setConfirmedPayeeKey] = useState<string | null>(
        isEdit ? payeeKey : null,
    );
    const draft = useCreateFormDraftAutosave({
        enabled: !isEdit,
        formKey: CREATE_FORM_KEYS.linkedBilties,
        formId: 'linked-bilty-form',
        watch: {
            lrDate,
            vehicleId,
            payeeType,
            payeePartyId,
            referenceByPartyId,
            referenceBy,
            remarks,
            cards,
        },
        getSnapshot: () =>
            ({
                lrDate,
                vehicleId,
                payeeType,
                payeePartyId,
                referenceByPartyId,
                referenceBy,
                remarks,
                cards: cards.map(
                    ({
                        gst_payable_by_party_name: _gstPayableByPartyName,
                        ...card
                    }) => card,
                ),
            }) satisfies LinkedBiltyCreateDraft,
    });

    const rememberParty = (party: PartyOption | null) => {
        if (party) {
            setPartyNames((current) =>
                current[party.id] === party.name
                    ? current
                    : { ...current, [party.id]: party.name },
            );
        }
    };

    useEffect(() => {
        if (
            isEdit ||
            vehicleId === '' ||
            ownerPartyId !== '' ||
            payeeType === 'agency'
        ) {
            return;
        }
        setPayeeType('agency');
        setPayeePartyId('');
    }, [isEdit, ownerPartyId, payeeType, vehicleId]);

    useEffect(() => {
        if (
            payeeLocked ||
            payeeKey === null ||
            payeeKey === confirmedPayeeKey ||
            payeeConfirmOpen
        ) {
            return;
        }
        setPayeeConfirmOpen(true);
    }, [confirmedPayeeKey, payeeConfirmOpen, payeeKey, payeeLocked]);

    const updateCard = (index: number, patch: Partial<CardState>) => {
        setCards((current) =>
            current.map((card, position) =>
                position === index ? { ...card, ...patch } : card,
            ),
        );
    };

    const applyGoodsField = (
        cardIndex: number,
        rowIndex: number,
        patch: Partial<BiltyGoodsRow>,
        source: BiltyGoodsFieldSource,
    ) => {
        setCards((current) =>
            current.map((card, position) => {
                if (position !== cardIndex) {
                    return card;
                }
                const chargedTouched = [...card.chargedTouched];
                if (source === 'charged_weight') {
                    chargedTouched[rowIndex] = true;
                } else if (source === 'match_actual') {
                    chargedTouched[rowIndex] = false;
                }

                return {
                    ...card,
                    chargedTouched,
                    goods: card.goods.map((row, index) =>
                        index === rowIndex
                            ? syncGoodsRow(
                                  row,
                                  patch,
                                  source,
                                  chargedTouched[rowIndex] === true,
                              )
                            : row,
                    ),
                };
            }),
        );
    };

    const addGoodsRow = (cardIndex: number) => {
        const card = cards[cardIndex];
        updateCard(cardIndex, {
            goods: [...card.goods, emptyBiltyGoods()],
            chargedTouched: [...card.chargedTouched, false],
        });
    };

    const removeGoodsRow = (cardIndex: number, rowIndex: number) => {
        const card = cards[cardIndex];
        updateCard(cardIndex, {
            goods: card.goods.filter((_, index) => index !== rowIndex),
            chargedTouched: card.chargedTouched.filter(
                (_, index) => index !== rowIndex,
            ),
        });
    };

    const clientErrors = useMemo(() => {
        const errors: Record<string, string> = {};
        if (lrDate === '') {
            errors.lr_date = 'Select the Bilty Date.';
        }
        if (!isEdit && vehicleId === '') {
            errors.vehicle_id = 'Select the Market Vehicle.';
        }
        if (vehicleId !== '' && !payeeLocked) {
            if (payeeType === '') {
                errors.intended_payee_type = 'Select Pay To.';
            } else if (payeeType === 'agency' && payeePartyId === '') {
                errors.intended_payee_party_id = 'Select the Agency.';
            } else if (payeeType === 'owner' && ownerPartyId === '') {
                errors.intended_payee_type =
                    'This truck has no owner on record. Pay the Agency instead.';
            }
        }
        if (isEdit && editRemark.trim().length < 3) {
            errors.edit_remark =
                'Enter the reason for editing these Linked Bilties.';
        }
        cards.forEach((card, index) => {
            const prefix = `lrs.${index}`;
            if (card.billing_customer_party_id === '') {
                errors[`${prefix}.billing_customer_party_id`] =
                    'Select the Customer.';
            }
            if (card.consignor_party_id === '') {
                errors[`${prefix}.consignor_party_id`] =
                    'Select the Consignor.';
            }
            if (card.consignee_party_id === '') {
                errors[`${prefix}.consignee_party_id`] =
                    'Select the Consignee.';
            }
            if (card.goods.length === 0) {
                errors[`${prefix}.goods`] = 'Add at least one goods row.';
            }
            card.goods.forEach((row, rowIndex) => {
                const rowPrefix = `${prefix}.goods.${rowIndex}`;
                const unitsError = packageCountError(row);
                if (unitsError !== null) {
                    errors[`${rowPrefix}.package_count`] = unitsError;
                }
                if ((parseNumeric(row.actual_weight) ?? 0) <= 0) {
                    errors[`${rowPrefix}.actual_weight`] =
                        'Enter the Actual Weight.';
                }
                if ((parseNumeric(row.charged_weight) ?? 0) <= 0) {
                    errors[`${rowPrefix}.charged_weight`] =
                        'Enter the Charged Weight.';
                }
                if ((parseNumeric(row.freight_rate) ?? 0) <= 0) {
                    errors[`${rowPrefix}.freight_rate`] =
                        'Rate must be greater than zero.';
                }
            });
        });

        return errors;
    }, [
        cards,
        editRemark,
        isEdit,
        lrDate,
        ownerPartyId,
        payeeLocked,
        payeePartyId,
        payeeType,
        vehicleId,
    ]);

    const errorFor = (key: string): string | undefined =>
        serverErrors[key] ?? (showClientErrors ? clientErrors[key] : undefined);

    const cardHasErrors = (index: number): boolean =>
        Object.keys({
            ...serverErrors,
            ...(showClientErrors ? clientErrors : {}),
        }).some((key) => key.startsWith(`lrs.${index}.`));

    const totals = useMemo(() => {
        const allGoods = cards.flatMap((card) => card.goods);

        return {
            units: sumBy(allGoods, (row) => parseNumeric(row.package_count)),
            actual: sumBy(allGoods, (row) => parseNumeric(row.actual_weight)),
            charged: sumBy(allGoods, (row) => parseNumeric(row.charged_weight)),
            freight: sumBy(cards, cardFreight),
        };
    }, [cards]);

    const partyName = (id: string): string =>
        id === '' ? '—' : (partyNames[id] ?? '—');
    const stationName = (id: string): string => {
        if (id === '') {
            return '';
        }

        return stations.find((station) => station.id === id)?.name ?? '';
    };
    const referenceLabel =
        referenceByPartyId !== ''
            ? partyName(referenceByPartyId)
            : referenceBy || '—';

    const reviewChanges = useMemo((): ChangeReview[] => {
        if (!isEdit || values === null) {
            return [];
        }
        const changes: ChangeReview[] = [];
        const shared = 'Shared Transport Details';
        pushChange(changes, 'Bilty Date', values.lr_date ?? '', lrDate, shared);
        pushChange(
            changes,
            'Pay To',
            PAY_TO_LABEL[values.intended_payee_type ?? ''] ?? '',
            PAY_TO_LABEL[payeeType] ?? '',
            shared,
        );
        pushChange(
            changes,
            'Payee',
            values.payee_party?.name ?? '',
            payeeName === '—' ? '' : payeeName,
            shared,
        );
        pushChange(
            changes,
            'Reference By',
            values.reference_by_party_id
                ? partyName(values.reference_by_party_id)
                : (values.reference_by ?? ''),
            referenceLabel === '—' ? '' : referenceLabel,
            shared,
        );
        pushChange(changes, 'Remarks', values.remarks ?? '', remarks, shared);
        cards.forEach((card, index) => {
            const original = values.lrs[index];
            if (!original) {
                return;
            }
            const section = `Linked Bilty ${index + 1} (${card.lr_number || '—'})`;
            pushChange(
                changes,
                'Customer',
                partyName(original.billing_customer_party_id ?? ''),
                partyName(card.billing_customer_party_id),
                section,
            );
            if (formOptions.gstPayableBy?.applicable) {
                pushChange(
                    changes,
                    'GST Payable By',
                    gstPayableByLabel(
                        original.gst_payable_by_selection || 'automatic',
                        original.gst_payable_by_party_name,
                        formOptions.gstPayableBy.options,
                    ),
                    gstPayableByLabel(
                        card.gst_payable_by_selection,
                        card.gst_payable_by_party_name,
                        formOptions.gstPayableBy.options,
                    ),
                    section,
                );
            }
            pushChange(
                changes,
                'Consignor',
                partyName(original.consignor_party_id ?? ''),
                partyName(card.consignor_party_id),
                section,
            );
            pushChange(
                changes,
                'Consignee',
                partyName(original.consignee_party_id ?? ''),
                partyName(card.consignee_party_id),
                section,
            );
            pushChange(
                changes,
                'Loading Station',
                stationName(original.from_station_id ?? ''),
                stationName(card.from_station_id),
                section,
            );
            pushChange(
                changes,
                'Unloading Station',
                stationName(original.to_station_id ?? ''),
                stationName(card.to_station_id),
                section,
            );
            pushChange(
                changes,
                'From',
                original.from_text ?? '',
                card.from_text,
                section,
            );
            pushChange(
                changes,
                'To',
                original.to_text ?? '',
                card.to_text,
                section,
            );
            pushChange(
                changes,
                'External GR No',
                original.external_gr_number ?? '',
                card.external_gr_number,
                section,
            );
            pushChange(
                changes,
                'Invoice No',
                original.client_invoice_number ?? '',
                card.client_invoice_number,
                section,
            );
            pushChange(
                changes,
                'Client Reference Number',
                original.client_reference_number ?? '',
                card.client_reference_number,
                section,
            );
            pushChange(
                changes,
                'LC Number',
                original.lc_number ?? '',
                card.lc_number,
                section,
            );
            pushChange(
                changes,
                'LC Date',
                original.lc_date ?? '',
                card.lc_date,
                section,
            );
            pushChange(
                changes,
                'Seal Number',
                original.seal_number ?? '',
                card.seal_number,
                section,
            );
            pushChange(
                changes,
                'Goods',
                goodsSummaryText(
                    mapGoodsFromReceipt(original.goods),
                    goodsTypes,
                ),
                goodsSummaryText(card.goods, goodsTypes),
                section,
            );
        });

        return changes;
        // partyName/referenceLabel/payeeName derive from the listed state.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cards, isEdit, lrDate, payeeType, payeeName, remarks, values]);

    const goodsNames = (goods: BiltyGoodsRow[]): string =>
        [
            ...new Set(
                goods.map(
                    (row) =>
                        goodsTypes.find(
                            (option) => option.id === row.goods_type_id,
                        )?.name ?? 'Goods',
                ),
            ),
        ].join(', ');

    const review: LinkedBiltyReview = {
        mode,
        groupNumber: group?.group_number ?? null,
        shared: {
            biltyDate: lrDate,
            truck:
                vehicle?.registration_number ??
                group?.vehicle_registration ??
                null,
            driver: vehicle?.primary_driver_name ?? values?.driver_name ?? null,
            payTo: PAY_TO_LABEL[payeeType] ?? null,
            payee: payeeName === '—' ? null : payeeName,
            tdsPercent: tdsMeta?.applicable_percent ?? null,
            referenceBy: referenceLabel === '—' ? null : referenceLabel,
            remarks: remarks.trim() || null,
        },
        members: cards.map((card) => ({
            key: card.key,
            biltyNumber: card.lr_number.trim() || 'Auto',
            customer: partyName(card.billing_customer_party_id),
            consignor: partyName(card.consignor_party_id),
            consignee: partyName(card.consignee_party_id),
            from: card.from_text || '—',
            to: card.to_text || '—',
            goods: goodsNames(card.goods),
            units: sumBy(card.goods, (row) => parseNumeric(row.package_count)),
            actualWeightMt: sumBy(card.goods, (row) =>
                parseNumeric(row.actual_weight),
            ),
            chargedWeightMt: sumBy(card.goods, (row) =>
                parseNumeric(row.charged_weight),
            ),
            freight: permissions.can_view_freight ? cardFreight(card) : null,
        })),
        totals: {
            units: totals.units,
            actualWeightMt: totals.actual,
            chargedWeightMt: totals.charged,
            freight: permissions.can_view_freight ? totals.freight : null,
        },
        changes: reviewChanges,
        editRemark: editRemark.trim(),
    };

    const openReview = () => {
        setShowClientErrors(true);
        if (
            payeeKey !== null &&
            payeeKey !== confirmedPayeeKey &&
            !payeeLocked
        ) {
            setPayeeConfirmOpen(true);
            return;
        }
        if (Object.keys(clientErrors).length > 0) {
            return;
        }
        setConfirmErrors([]);
        setConfirmOpen(true);
    };

    const truckSelected = isEdit || vehicleId !== '';

    const applyVehicleSelection = (
        next: string,
        option: VehicleSelectOption | null,
    ) => {
        setVehicleId(next);
        setVehicle(option);
        setPayeeType('');
        setPayeePartyId('');
        setAgencyParty(null);
        setConfirmedPayeeKey(null);
    };

    const hasMeaningfulDraft = () =>
        referenceByPartyId !== '' ||
        referenceBy.trim() !== '' ||
        remarks.trim() !== '' ||
        cards.some(
            (card) =>
                card.lr_number.trim() !== '' ||
                card.external_gr_number.trim() !== '' ||
                card.client_invoice_number.trim() !== '' ||
                card.client_reference_number.trim() !== '' ||
                card.lc_number.trim() !== '' ||
                card.lc_date.trim() !== '' ||
                card.seal_number.trim() !== '' ||
                card.billing_customer_party_id !== '' ||
                card.consignor_party_id !== '' ||
                card.consignee_party_id !== '' ||
                card.from_station_id !== '' ||
                card.to_station_id !== '' ||
                card.from_text.trim() !== '' ||
                card.to_text.trim() !== '' ||
                card.goods.some(
                    (row) =>
                        row.goods_type_id !== '' ||
                        row.goods_description.trim() !== '' ||
                        row.actual_weight !== '' ||
                        row.charged_weight !== '' ||
                        (parseNumeric(row.freight_rate) ?? 0) > 0,
                ),
        );

    const handleVehicleSelection = (
        next: string,
        option: VehicleSelectOption | null,
    ) => {
        if (next === vehicleId) {
            return;
        }
        if (!isEdit && vehicleId !== '' && hasMeaningfulDraft()) {
            setPendingVehicleSwitch({ nextId: next, option });
            return;
        }
        applyVehicleSelection(next, option);
    };

    const submit = () => {
        const payload = {
            lr_date: lrDate,
            ...(isEdit
                ? { edit_remark: editRemark.trim() }
                : {
                      vehicle_id: vehicleId,
                      creation_idempotency_key: creationKey.current,
                  }),
            intended_payee_type: payeeType,
            intended_payee_party_id: resolvedPayeePartyId,
            reference_by_party_id: referenceByPartyId,
            reference_by:
                referenceByPartyId !== ''
                    ? partyName(referenceByPartyId)
                    : referenceBy,
            driver_name:
                vehicle?.primary_driver_name ?? values?.driver_name ?? '',
            remarks,
            lrs: cards.map((card) => ({
                ...(isEdit
                    ? { lorry_receipt_id: card.lorry_receipt_id }
                    : card.lr_number.trim() !== ''
                      ? { lr_number: card.lr_number.trim() }
                      : {}),
                billing_customer_party_id: card.billing_customer_party_id,
                gst_payable_by_selection: formOptions.gstPayableBy?.applicable
                    ? card.gst_payable_by_selection
                    : null,
                gst_payable_by_party_id:
                    formOptions.gstPayableBy?.applicable &&
                    card.gst_payable_by_selection === 'other'
                        ? card.gst_payable_by_party_id || null
                        : null,
                consignor_party_id: card.consignor_party_id,
                consignee_party_id: card.consignee_party_id,
                from_station_id: card.from_station_id || null,
                to_station_id: card.to_station_id || null,
                from_text: card.from_text,
                to_text: card.to_text,
                external_gr_number: card.external_gr_number,
                client_invoice_number: card.client_invoice_number,
                client_reference_number:
                    card.client_reference_number.trim() || null,
                lc_number: card.lc_number.trim() || null,
                lc_date: card.lc_date.trim() || null,
                seal_number: card.seal_number.trim() || null,
                goods: goodsRowsToPayload(card.goods),
            })),
        };

        router.visit(urls.submit, {
            method: isEdit ? 'put' : 'post',
            data: payload,
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setProcessing(true);
                setConfirmErrors([]);
            },
            onFinish: () => setProcessing(false),
            onSuccess: () => {
                draft.markSubmittedSuccessfully();
                setConfirmOpen(false);
            },
            onError: (errors) =>
                setConfirmErrors([...new Set(Object.values(errors))]),
        });
    };

    const title = isEdit
        ? `Edit Linked Bilty ${group?.group_number ?? ''}`
        : 'Add Linked Bilty';
    const goodsTypeOptions: ComboboxOption[] = goodsTypes.map((option) => ({
        id: option.id,
        label: option.name,
    }));
    const stationOptions: ComboboxOption[] = stations.map((option) => ({
        id: option.id,
        label: option.name,
    }));
    const canAddCard = !isEdit && cards.length < limits.max_members;

    if (isEdit && editBlockReason) {
        return (
            <>
                <Head title={title} />
                <LrfPage title={title} backHref={urls.cancel}>
                    <p
                        role="alert"
                        className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-sm text-amber-950"
                    >
                        {editBlockReason}
                    </p>
                </LrfPage>
            </>
        );
    }

    return (
        <>
            <Head title={title} />
            <LrfPage title={title} backHref={urls.cancel}>
                <form
                    id="linked-bilty-form"
                    noValidate
                    data-testid="linked-bilty-form"
                    onSubmit={(event) => {
                        event.preventDefault();
                        openReview();
                    }}
                >
                    {!truckSelected ? (
                        <>
                            <LrfSection
                                step={1}
                                title="Select Market Vehicle"
                                tone="receipt"
                            >
                                <div className="max-w-md space-y-2">
                                    <SearchableVehicleSelect
                                        id="vehicle_id"
                                        name="vehicle_id"
                                        label="Market Vehicle"
                                        options={formOptions.vehicles ?? []}
                                        searchUrl={urls.vehicles_options}
                                        ownership="market"
                                        value={vehicleId}
                                        onValueChange={handleVehicleSelection}
                                        required
                                        createStoreUrl={urls.vehicles_store}
                                        createHref={urls.vehicles_create}
                                        createLabel="Add"
                                        partiesOptionsUrl={urls.parties_options}
                                        partiesStoreUrl={urls.parties_store}
                                        defaultOwnership="market"
                                        allowOwnQuickCreate={false}
                                        allowMarketQuickCreate
                                        emptyMessage="No Market vehicles in this branch."
                                        error={errorFor('vehicle_id')}
                                    />
                                </div>
                            </LrfSection>
                            <LrfActions>
                                <Button
                                    variant="outline"
                                    asChild
                                    className="lrf-btn lrf-btn--outline"
                                >
                                    <Link href={urls.cancel}>Cancel</Link>
                                </Button>
                            </LrfActions>
                        </>
                    ) : (
                        <>
                            <LrfSection
                                step={1}
                                title="Shared Transport Details"
                                tone="receipt"
                            >
                                <div className="lrf-receipt-grid">
                                    <LrfReceiptCard title="Bilty Information">
                                        <div className="lrf-receipt-card__row grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <Label
                                                    htmlFor="lr_date"
                                                    required
                                                >
                                                    Bilty Date
                                                </Label>
                                                <Input
                                                    id="lr_date"
                                                    type="date"
                                                    required
                                                    value={lrDate}
                                                    onChange={(event) =>
                                                        setLrDate(
                                                            event.target.value,
                                                        )
                                                    }
                                                />
                                                <InputError
                                                    message={errorFor(
                                                        'lr_date',
                                                    )}
                                                />
                                            </div>
                                            <div className="space-y-1.5">
                                                <SearchablePartySelect
                                                    id="reference_by_party_id"
                                                    name="reference_by_party_id"
                                                    label="Reference By"
                                                    options={referenceByOptions}
                                                    value={referenceByPartyId}
                                                    onValueChange={(next) => {
                                                        setReferenceByPartyId(
                                                            next,
                                                        );
                                                        if (next === '') {
                                                            setReferenceBy('');
                                                        }
                                                    }}
                                                    onPartyChange={
                                                        rememberParty
                                                    }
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
                                                        reference: {referenceBy}
                                                    </p>
                                                ) : null}
                                            </div>
                                        </div>
                                        <div className="lrf-receipt-card__row space-y-1.5">
                                            <Label htmlFor="linked_remarks">
                                                Remarks
                                            </Label>
                                            <Input
                                                id="linked_remarks"
                                                value={remarks}
                                                maxLength={2000}
                                                onChange={(event) =>
                                                    setRemarks(
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                    </LrfReceiptCard>

                                    <LrfReceiptCard title="Vehicle & Payee">
                                        <div className="lrf-receipt-card__row grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1.5">
                                                <SearchableVehicleSelect
                                                    id="vehicle_id"
                                                    name="vehicle_id"
                                                    label="Market Vehicle"
                                                    options={
                                                        initialVehicle
                                                            ? [initialVehicle]
                                                            : (formOptions.vehicles ??
                                                              [])
                                                    }
                                                    searchUrl={
                                                        urls.vehicles_options
                                                    }
                                                    ownership="market"
                                                    value={vehicleId}
                                                    onValueChange={
                                                        handleVehicleSelection
                                                    }
                                                    required={!isEdit}
                                                    disabled={isEdit}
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
                                                    defaultOwnership="market"
                                                    allowOwnQuickCreate={false}
                                                    allowMarketQuickCreate
                                                    emptyMessage="No Market vehicles in this branch."
                                                    error={errorFor(
                                                        'vehicle_id',
                                                    )}
                                                />
                                            </div>
                                            {vehicleId !== '' ? (
                                                <div className="space-y-1.5">
                                                    <Label
                                                        required={!payeeLocked}
                                                    >
                                                        Pay To
                                                    </Label>
                                                    <LrfPayPills
                                                        value={payeeType}
                                                        disabled={payeeLocked}
                                                        ownerUnavailable={
                                                            ownerPartyId === ''
                                                        }
                                                        onChange={(next) => {
                                                            setConfirmedPayeeKey(
                                                                null,
                                                            );
                                                            setPayeeType(next);
                                                            if (
                                                                next ===
                                                                'agency'
                                                            ) {
                                                                setPayeePartyId(
                                                                    '',
                                                                );
                                                                setAgencyParty(
                                                                    null,
                                                                );
                                                            }
                                                        }}
                                                    />
                                                    {ownerPartyId === '' ? (
                                                        <p className="text-xs text-muted-foreground">
                                                            This truck has no
                                                            owner on record, so
                                                            payment goes to an
                                                            Agency.
                                                        </p>
                                                    ) : null}
                                                    {payeeLocked ? (
                                                        <p className="text-xs text-muted-foreground">
                                                            {
                                                                group?.payee_locked_reason
                                                            }
                                                        </p>
                                                    ) : null}
                                                    <InputError
                                                        message={errorFor(
                                                            'intended_payee_type',
                                                        )}
                                                    />
                                                </div>
                                            ) : null}
                                        </div>

                                        <div className="lrf-receipt-card__row space-y-3">
                                            {vehicleId !== '' &&
                                            payeeType !== '' ? (
                                                <div className="grid gap-3 sm:grid-cols-2">
                                                    <div className="space-y-1.5">
                                                        {payeeType ===
                                                        'owner' ? (
                                                            <>
                                                                <Label>
                                                                    Truck Owner
                                                                </Label>
                                                                <div className="flex min-h-9 items-center rounded-md border border-input bg-muted/20 px-3 text-sm font-medium">
                                                                    {vehicle?.owner_name ??
                                                                        '—'}
                                                                </div>
                                                            </>
                                                        ) : (
                                                            <SearchablePartySelect
                                                                id="intended_payee_party_id"
                                                                name="intended_payee_party_id"
                                                                label="Agency"
                                                                options={
                                                                    agencyParty
                                                                        ? [
                                                                              agencyParty,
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
                                                                    payeePartyId
                                                                }
                                                                onValueChange={(
                                                                    next,
                                                                ) => {
                                                                    setConfirmedPayeeKey(
                                                                        null,
                                                                    );
                                                                    setPayeePartyId(
                                                                        next,
                                                                    );
                                                                }}
                                                                onPartyChange={(
                                                                    party,
                                                                ) => {
                                                                    setAgencyParty(
                                                                        party,
                                                                    );
                                                                    rememberParty(
                                                                        party,
                                                                    );
                                                                }}
                                                                required
                                                                disabled={
                                                                    payeeLocked
                                                                }
                                                                emptyMessage="Search transporter agency…"
                                                                error={errorFor(
                                                                    'intended_payee_party_id',
                                                                )}
                                                            />
                                                        )}
                                                    </div>
                                                    <div className="space-y-1.5">
                                                        <Label>
                                                            Driver / TDS
                                                        </Label>
                                                        <LrfDriverTdsSummary
                                                            driverName={
                                                                vehicle?.primary_driver_name
                                                            }
                                                            tdsLabel={tdsLabel}
                                                        />
                                                    </div>
                                                </div>
                                            ) : null}

                                            <LrfOwnerDeclarationWarning
                                                visible={isOwnerDeclarationNotSubmitted(
                                                    {
                                                        payeeType,
                                                        ownerPartyId,
                                                        vehicleFlag:
                                                            vehicle?.owner_declaration_missing,
                                                        meta: tdsMeta,
                                                    },
                                                )}
                                            />
                                        </div>
                                    </LrfReceiptCard>
                                </div>
                            </LrfSection>

                            <LrfSection
                                step={2}
                                title="Linked Bilties"
                                tone="route"
                                headRight={
                                    canAddCard ? (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            data-testid="linked-bilty-add-card"
                                            onClick={() =>
                                                setCards((current) => [
                                                    ...current,
                                                    emptyCard(),
                                                ])
                                            }
                                        >
                                            <Plus
                                                className="size-4"
                                                aria-hidden
                                            />
                                            Add Linked Bilty
                                        </Button>
                                    ) : null
                                }
                            >
                                <InputError message={errorFor('lrs')} />
                                <div className="space-y-4">
                                    {cards.map((card, cardIndex) => (
                                        <LinkedBiltyCard
                                            key={card.key}
                                            index={cardIndex}
                                            card={card}
                                            isEdit={isEdit}
                                            hasErrors={cardHasErrors(cardIndex)}
                                            canRemove={
                                                !isEdit &&
                                                cards.length >
                                                    limits.min_members
                                            }
                                            mayViewFreight={
                                                permissions.can_view_freight
                                            }
                                            formOptions={formOptions}
                                            goodsTypeOptions={goodsTypeOptions}
                                            goodsTypes={goodsTypes}
                                            stationOptions={stationOptions}
                                            canQuickCreateGoods={Boolean(
                                                permissions.can_quick_create_catalogues &&
                                                urls.goods_types_store,
                                            )}
                                            canQuickCreateStation={Boolean(
                                                permissions.can_quick_create_catalogues &&
                                                urls.stations_store,
                                            )}
                                            urls={urls}
                                            errorFor={errorFor}
                                            onChange={(patch) =>
                                                updateCard(cardIndex, patch)
                                            }
                                            onPartyChange={rememberParty}
                                            onRemove={() =>
                                                setCards((current) =>
                                                    current.filter(
                                                        (_, position) =>
                                                            position !==
                                                            cardIndex,
                                                    ),
                                                )
                                            }
                                            onGoodsField={(
                                                rowIndex,
                                                patch,
                                                source,
                                            ) =>
                                                applyGoodsField(
                                                    cardIndex,
                                                    rowIndex,
                                                    patch,
                                                    source,
                                                )
                                            }
                                            onAddGoods={() =>
                                                addGoodsRow(cardIndex)
                                            }
                                            onRemoveGoods={(rowIndex) =>
                                                removeGoodsRow(
                                                    cardIndex,
                                                    rowIndex,
                                                )
                                            }
                                            onQuickCreateGoods={(rowIndex) =>
                                                setCatalogueTarget({
                                                    card: cardIndex,
                                                    row: rowIndex,
                                                })
                                            }
                                            onQuickCreateStation={(field) =>
                                                setStationTarget({
                                                    card: cardIndex,
                                                    field,
                                                })
                                            }
                                        />
                                    ))}
                                </div>
                            </LrfSection>

                            <LrfSection
                                step={3}
                                title="Consolidated Summary"
                                tone="goods"
                            >
                                <LrfSummaryMetrics
                                    items={[
                                        {
                                            name: 'Linked Bilties',
                                            value: String(cards.length),
                                        },
                                        {
                                            name: 'Total Units',
                                            value: formatQuantity(totals.units),
                                        },
                                        {
                                            name: 'Actual Weight',
                                            value: formatWeightMt(
                                                totals.actual,
                                            ),
                                        },
                                        {
                                            name: 'Charged Weight',
                                            value: formatWeightMt(
                                                totals.charged,
                                            ),
                                        },
                                        ...(permissions.can_view_freight
                                            ? [
                                                  {
                                                      name: 'Total Freight',
                                                      value: formatInr(
                                                          totals.freight,
                                                      ),
                                                      hero: true,
                                                  },
                                              ]
                                            : []),
                                    ]}
                                />
                                {isEdit ? (
                                    <div className="mt-4 space-y-1.5">
                                        <Label htmlFor="edit_remark" required>
                                            Edit Remark
                                        </Label>
                                        <Input
                                            id="edit_remark"
                                            required
                                            maxLength={500}
                                            value={editRemark}
                                            placeholder="Why are these Linked Bilties being changed?"
                                            onChange={(event) =>
                                                setEditRemark(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errorFor('edit_remark')}
                                        />
                                    </div>
                                ) : null}
                            </LrfSection>

                            <LrfActions>
                                <CreateFormDraftClearButton
                                    enabled={!isEdit}
                                    disabled={processing}
                                    onClear={draft.clearDraftAndReload}
                                />
                                <Button
                                    variant="outline"
                                    asChild
                                    className="lrf-btn lrf-btn--outline"
                                >
                                    <Link href={urls.cancel}>Cancel</Link>
                                </Button>
                                <Button
                                    type="submit"
                                    className="lrf-btn lrf-btn--brand"
                                    disabled={processing}
                                >
                                    {isEdit
                                        ? 'Save Linked Bilties'
                                        : 'Save Linked Bilty'}
                                </Button>
                            </LrfActions>
                        </>
                    )}
                </form>

                {payeeKey !== null &&
                (payeeType === 'owner' || payeeType === 'agency') ? (
                    <PayeeConfirmationDialog
                        open={payeeConfirmOpen}
                        onOpenChange={(next) => {
                            if (!next) {
                                setPayeeType(
                                    ownerPartyId === '' ? 'agency' : '',
                                );
                                setPayeePartyId('');
                                setAgencyParty(null);
                                setConfirmedPayeeKey(null);
                                setPayeeConfirmOpen(false);
                            } else {
                                setPayeeConfirmOpen(true);
                            }
                        }}
                        truckNumber={vehicle?.registration_number ?? '—'}
                        payToType={payeeType}
                        payeeName={payeeName}
                        payeeContact={
                            payeeType === 'agency'
                                ? (agencyParty?.contact_number ?? null)
                                : null
                        }
                        payee={tdsMeta?.payee ?? null}
                        tdsRateLabel={tdsLabel}
                        declarationReceived={
                            tdsMeta?.declaration_received ?? null
                        }
                        partyEditUrl={tdsMeta?.party_edit_url ?? null}
                        onRefreshPayee={refreshPayeeTds}
                        onConfirm={() => {
                            setConfirmedPayeeKey(payeeKey);
                            setPayeeConfirmOpen(false);
                        }}
                        onCancel={() => {
                            setPayeeType(ownerPartyId === '' ? 'agency' : '');
                            setPayeePartyId('');
                            setAgencyParty(null);
                            setConfirmedPayeeKey(null);
                            setPayeeConfirmOpen(false);
                        }}
                    />
                ) : null}

                <LinkedBiltyConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    review={review}
                    processing={processing}
                    errors={confirmErrors}
                    onConfirm={submit}
                />

                {catalogueTarget && urls.goods_types_store ? (
                    <QuickCreateCatalogueSheet
                        open
                        onOpenChange={(open) => {
                            if (!open) {
                                setCatalogueTarget(null);
                            }
                        }}
                        title="Goods Type"
                        storeUrl={urls.goods_types_store}
                        usesHsn
                        onCreated={(item: QuickCreatedCatalogueItem) => {
                            setGoodsTypes((current) =>
                                current.some((entry) => entry.id === item.id)
                                    ? current
                                    : [
                                          ...current,
                                          {
                                              id: item.id,
                                              name: item.name,
                                              hsn_code: item.hsn_code ?? null,
                                          },
                                      ],
                            );
                            applyGoodsField(
                                catalogueTarget.card,
                                catalogueTarget.row,
                                {
                                    goods_type_id: item.id,
                                    hsn_code: item.hsn_code ?? '',
                                },
                                'other',
                            );
                            setCatalogueTarget(null);
                        }}
                    />
                ) : null}
                {stationTarget && urls.stations_store ? (
                    <QuickCreateStationSheet
                        open
                        onOpenChange={(open) => {
                            if (!open) {
                                setStationTarget(null);
                            }
                        }}
                        storeUrl={urls.stations_store}
                        onCreated={(item: QuickCreatedStation) => {
                            setStations((current) =>
                                current.some((entry) => entry.id === item.id)
                                    ? current
                                    : [
                                          ...current,
                                          { id: item.id, name: item.name },
                                      ],
                            );
                            updateCard(stationTarget.card, {
                                [stationTarget.field]: item.id,
                            });
                            setStationTarget(null);
                        }}
                    />
                ) : null}

                <ConfirmationDialog
                    open={pendingVehicleSwitch !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setPendingVehicleSwitch(null);
                        }
                    }}
                    tone="update"
                    size="compact"
                    title="Change Market Vehicle?"
                    description="Changing the Market Vehicle clears the selected Pay To / Payee confirmation while keeping your entered Linked Bilties."
                    confirmLabel="Change Vehicle"
                    onConfirm={() => {
                        if (pendingVehicleSwitch) {
                            applyVehicleSelection(
                                pendingVehicleSwitch.nextId,
                                pendingVehicleSwitch.option,
                            );
                        }
                        setPendingVehicleSwitch(null);
                    }}
                >
                    <ConfirmationInfoGrid
                        items={[
                            {
                                label: 'Current Vehicle',
                                value: vehicle?.registration_number ?? null,
                            },
                            {
                                label: 'New Vehicle',
                                value:
                                    pendingVehicleSwitch?.option
                                        ?.registration_number ?? null,
                            },
                        ]}
                    />
                </ConfirmationDialog>
            </LrfPage>
        </>
    );
}

type LinkedBiltyCardProps = {
    index: number;
    card: CardState;
    isEdit: boolean;
    hasErrors: boolean;
    canRemove: boolean;
    mayViewFreight: boolean;
    formOptions: LinkedBiltyFormProps['formOptions'];
    goodsTypeOptions: ComboboxOption[];
    goodsTypes: NamedOption[];
    stationOptions: ComboboxOption[];
    canQuickCreateGoods: boolean;
    canQuickCreateStation: boolean;
    urls: LinkedBiltyFormProps['urls'];
    errorFor: (key: string) => string | undefined;
    onChange: (patch: Partial<CardState>) => void;
    onPartyChange: (party: PartyOption | null) => void;
    onRemove: () => void;
    onGoodsField: (
        rowIndex: number,
        patch: Partial<BiltyGoodsRow>,
        source: BiltyGoodsFieldSource,
    ) => void;
    onAddGoods: () => void;
    onRemoveGoods: (rowIndex: number) => void;
    onQuickCreateGoods: (rowIndex: number) => void;
    onQuickCreateStation: (field: 'from_station_id' | 'to_station_id') => void;
};

function LinkedBiltyCard({
    index,
    card,
    isEdit,
    hasErrors,
    canRemove,
    mayViewFreight,
    formOptions,
    goodsTypeOptions,
    goodsTypes,
    stationOptions,
    canQuickCreateGoods,
    canQuickCreateStation,
    urls,
    errorFor,
    onChange,
    onPartyChange,
    onRemove,
    onGoodsField,
    onAddGoods,
    onRemoveGoods,
    onQuickCreateGoods,
    onQuickCreateStation,
}: LinkedBiltyCardProps) {
    const prefix = `lrs.${index}`;
    const idPrefix = `lrs_${index}`;
    const freight = cardFreight(card);

    return (
        <div
            data-testid={`linked-bilty-card-${index}`}
            className={
                hasErrors
                    ? 'rounded-lg border-2 border-destructive/60'
                    : 'rounded-lg'
            }
        >
            <LrfInnerPanel
                title={`Linked Bilty ${index + 1}${card.lr_number ? ` · ${card.lr_number}` : ''}`}
                action={
                    <div className="flex items-center gap-3">
                        {mayViewFreight ? (
                            <span className="text-sm font-semibold tabular-nums">
                                {formatInr(freight)}
                            </span>
                        ) : null}
                        {canRemove ? (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="text-destructive"
                                aria-label={`Remove Linked Bilty ${index + 1}`}
                                onClick={onRemove}
                            >
                                <Trash2 className="size-4" aria-hidden />
                            </Button>
                        ) : null}
                    </div>
                }
            >
                <div className="space-y-4">
                    <div>
                        <h4 className="mb-2 text-xs font-semibold tracking-wide text-slate-500 uppercase">
                            Documents &amp; Customer
                        </h4>
                        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_lr_number`}>
                                    Bilty No
                                </Label>
                                <Input
                                    id={`${idPrefix}_lr_number`}
                                    value={card.lr_number}
                                    disabled={isEdit}
                                    maxLength={64}
                                    placeholder={isEdit ? '' : 'Auto'}
                                    onChange={(event) =>
                                        onChange({
                                            lr_number: event.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={errorFor(`${prefix}.lr_number`)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_external_gr`}>
                                    External GR No
                                </Label>
                                <Input
                                    id={`${idPrefix}_external_gr`}
                                    value={card.external_gr_number}
                                    maxLength={100}
                                    onChange={(event) =>
                                        onChange({
                                            external_gr_number:
                                                event.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={errorFor(
                                        `${prefix}.external_gr_number`,
                                    )}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_invoice`}>
                                    Invoice No
                                </Label>
                                <Input
                                    id={`${idPrefix}_invoice`}
                                    value={card.client_invoice_number}
                                    maxLength={100}
                                    onChange={(event) =>
                                        onChange({
                                            client_invoice_number:
                                                event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_client_reference`}>
                                    Client Reference Number
                                </Label>
                                <Input
                                    id={`${idPrefix}_client_reference`}
                                    value={card.client_reference_number}
                                    maxLength={100}
                                    onChange={(event) =>
                                        onChange({
                                            client_reference_number:
                                                event.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={errorFor(
                                        `${prefix}.client_reference_number`,
                                    )}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_lc_number`}>
                                    LC Number
                                </Label>
                                <Input
                                    id={`${idPrefix}_lc_number`}
                                    value={card.lc_number}
                                    maxLength={100}
                                    onChange={(event) =>
                                        onChange({
                                            lc_number: event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_lc_date`}>
                                    LC Date
                                </Label>
                                <Input
                                    id={`${idPrefix}_lc_date`}
                                    type="date"
                                    value={card.lc_date}
                                    onChange={(event) =>
                                        onChange({
                                            lc_date: event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_seal`}>
                                    Seal Number
                                </Label>
                                <Input
                                    id={`${idPrefix}_seal`}
                                    value={card.seal_number}
                                    maxLength={100}
                                    onChange={(event) =>
                                        onChange({
                                            seal_number: event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <SearchablePartySelect
                                id={`${idPrefix}_customer`}
                                name={`${prefix}.billing_customer_party_id`}
                                label="Customer"
                                options={formOptions.billingCustomers ?? []}
                                searchUrl={urls.parties_options}
                                role="customer"
                                createStoreUrl={urls.parties_store}
                                createHref={urls.parties_create}
                                createLabel="Add"
                                createRole="customer"
                                required
                                value={card.billing_customer_party_id}
                                onValueChange={(next) =>
                                    onChange({
                                        billing_customer_party_id: next,
                                    })
                                }
                                onPartyChange={onPartyChange}
                                emptyMessage="No eligible Customers in this branch."
                                error={errorFor(
                                    `${prefix}.billing_customer_party_id`,
                                )}
                            />
                            <GstPayableByFields
                                applicable={
                                    formOptions.gstPayableBy?.applicable ??
                                    false
                                }
                                options={
                                    formOptions.gstPayableBy?.options ?? [
                                        {
                                            value: 'automatic',
                                            label: 'Automatic',
                                        },
                                        {
                                            value: 'consignor',
                                            label: 'Consignor',
                                        },
                                        {
                                            value: 'consignee',
                                            label: 'Consignee',
                                        },
                                        {
                                            value: 'transport_agency',
                                            label: 'Transport Agency',
                                        },
                                        { value: 'other', label: 'Other' },
                                    ]
                                }
                                selection={card.gst_payable_by_selection}
                                partyId={card.gst_payable_by_party_id}
                                searchUrl={urls.parties_options}
                                idPrefix={`${idPrefix}_gst_payable_by`}
                                selectionName={`${prefix}.gst_payable_by_selection`}
                                partyName={`${prefix}.gst_payable_by_party_id`}
                                errors={{
                                    [`${prefix}.gst_payable_by_selection`]:
                                        errorFor(
                                            `${prefix}.gst_payable_by_selection`,
                                        ) ?? '',
                                    [`${prefix}.gst_payable_by_party_id`]:
                                        errorFor(
                                            `${prefix}.gst_payable_by_party_id`,
                                        ) ?? '',
                                }}
                                onSelectionChange={(next) =>
                                    onChange({
                                        gst_payable_by_selection: next,
                                        gst_payable_by_party_id:
                                            next === 'other'
                                                ? card.gst_payable_by_party_id
                                                : '',
                                        gst_payable_by_party_name:
                                            next === 'other'
                                                ? card.gst_payable_by_party_name
                                                : '',
                                    })
                                }
                                onPartyChange={(next) =>
                                    onChange({
                                        gst_payable_by_party_id: next,
                                    })
                                }
                                onPartySelected={(party) =>
                                    onChange({
                                        gst_payable_by_party_id:
                                            party?.id ?? '',
                                        gst_payable_by_party_name:
                                            party?.name ?? '',
                                    })
                                }
                            />
                        </div>
                    </div>

                    <div>
                        <h4 className="mb-2 text-xs font-semibold tracking-wide text-slate-500 uppercase">
                            Parties &amp; Destination
                        </h4>
                        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                            <SearchablePartySelect
                                id={`${idPrefix}_consignor`}
                                name={`${prefix}.consignor_party_id`}
                                label="Consignor"
                                options={formOptions.consignors}
                                searchUrl={urls.parties_options}
                                role="customer"
                                createStoreUrl={urls.parties_store}
                                createHref={urls.parties_create}
                                createLabel="Add"
                                createRole="customer"
                                required
                                value={card.consignor_party_id}
                                onValueChange={(next) =>
                                    onChange({ consignor_party_id: next })
                                }
                                onPartyChange={(party) => {
                                    onPartyChange(party);
                                    const location = partyLocationText(party);
                                    if (location !== '') {
                                        onChange({ from_text: location });
                                    }
                                }}
                                emptyMessage="No eligible Consignors in this branch."
                                error={errorFor(`${prefix}.consignor_party_id`)}
                            />
                            <SearchablePartySelect
                                id={`${idPrefix}_consignee`}
                                name={`${prefix}.consignee_party_id`}
                                label="Consignee"
                                options={formOptions.consignees}
                                searchUrl={urls.parties_options}
                                role="customer"
                                createStoreUrl={urls.parties_store}
                                createHref={urls.parties_create}
                                createLabel="Add"
                                createRole="customer"
                                required
                                value={card.consignee_party_id}
                                onValueChange={(next) =>
                                    onChange({ consignee_party_id: next })
                                }
                                onPartyChange={(party) => {
                                    onPartyChange(party);
                                    const location = partyLocationText(party);
                                    if (location !== '') {
                                        onChange({ to_text: location });
                                    }
                                }}
                                emptyMessage="No eligible Consignees in this branch."
                                error={errorFor(`${prefix}.consignee_party_id`)}
                            />
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_from`}>
                                    From (City, State)
                                </Label>
                                <Input
                                    id={`${idPrefix}_from`}
                                    value={card.from_text}
                                    maxLength={255}
                                    onChange={(event) =>
                                        onChange({
                                            from_text: event.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={errorFor(`${prefix}.from_text`)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor={`${idPrefix}_to`}>
                                    To (City, State)
                                </Label>
                                <Input
                                    id={`${idPrefix}_to`}
                                    value={card.to_text}
                                    maxLength={255}
                                    onChange={(event) =>
                                        onChange({
                                            to_text: event.target.value,
                                        })
                                    }
                                />
                                <InputError
                                    message={errorFor(`${prefix}.to_text`)}
                                />
                            </div>
                        </div>
                        <div className="mt-3 grid gap-3 md:grid-cols-2">
                            <SearchableCombobox
                                id={`${idPrefix}_from_station_id`}
                                name={`${prefix}.from_station_id`}
                                label="Loading Station (Optional)"
                                options={stationOptions}
                                value={card.from_station_id}
                                onValueChange={(next) =>
                                    onChange({ from_station_id: next })
                                }
                                placeholder="Select loading station..."
                                emptyMessage="No matching stations."
                                addAction={
                                    canQuickCreateStation
                                        ? {
                                              label: 'Add',
                                              onClick: () =>
                                                  onQuickCreateStation(
                                                      'from_station_id',
                                                  ),
                                          }
                                        : undefined
                                }
                                error={errorFor(`${prefix}.from_station_id`)}
                            />
                            <SearchableCombobox
                                id={`${idPrefix}_to_station_id`}
                                name={`${prefix}.to_station_id`}
                                label="Unloading Station (Optional)"
                                options={stationOptions}
                                value={card.to_station_id}
                                onValueChange={(next) =>
                                    onChange({ to_station_id: next })
                                }
                                placeholder="Select unloading station..."
                                emptyMessage="No matching stations."
                                addAction={
                                    canQuickCreateStation
                                        ? {
                                              label: 'Add',
                                              onClick: () =>
                                                  onQuickCreateStation(
                                                      'to_station_id',
                                                  ),
                                          }
                                        : undefined
                                }
                                error={errorFor(`${prefix}.to_station_id`)}
                            />
                        </div>
                    </div>

                    <div>
                        <div className="mb-2 flex items-center justify-between gap-2">
                            <h4 className="text-xs font-semibold tracking-wide text-slate-500 uppercase">
                                Freight Details
                            </h4>
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                onClick={onAddGoods}
                            >
                                Add goods row
                            </Button>
                        </div>
                        <InputError message={errorFor(`${prefix}.goods`)} />
                        <div className="space-y-3">
                            {card.goods.map((row, rowIndex) => (
                                <GoodsRowFields
                                    key={row.id ?? `${card.key}-${rowIndex}`}
                                    idPrefix={`${idPrefix}_goods_${rowIndex}`}
                                    errorPrefix={`${prefix}.goods.${rowIndex}`}
                                    row={row}
                                    mayViewFreight={mayViewFreight}
                                    goodsTypeOptions={goodsTypeOptions}
                                    goodsTypes={goodsTypes}
                                    canRemove={card.goods.length > 1}
                                    onQuickCreateGoods={
                                        canQuickCreateGoods
                                            ? () => onQuickCreateGoods(rowIndex)
                                            : undefined
                                    }
                                    errorFor={errorFor}
                                    onField={(patch, source) =>
                                        onGoodsField(rowIndex, patch, source)
                                    }
                                    onRemove={() => onRemoveGoods(rowIndex)}
                                />
                            ))}
                        </div>
                    </div>
                </div>
            </LrfInnerPanel>
        </div>
    );
}

type GoodsRowFieldsProps = {
    idPrefix: string;
    errorPrefix: string;
    row: BiltyGoodsRow;
    mayViewFreight: boolean;
    goodsTypeOptions: ComboboxOption[];
    goodsTypes: NamedOption[];
    canRemove: boolean;
    onQuickCreateGoods?: () => void;
    errorFor: (key: string) => string | undefined;
    onField: (
        patch: Partial<BiltyGoodsRow>,
        source: BiltyGoodsFieldSource,
    ) => void;
    onRemove: () => void;
};

function GoodsRowFields({
    idPrefix,
    errorPrefix,
    row,
    mayViewFreight,
    goodsTypeOptions,
    goodsTypes,
    canRemove,
    onQuickCreateGoods,
    errorFor,
    onField,
    onRemove,
}: GoodsRowFieldsProps) {
    const freight = computeFreightPreview(row);
    const numberField = (
        field:
            | 'package_count'
            | 'weight_per_unit'
            | 'actual_weight'
            | 'charged_weight'
            | 'goods_value'
            | 'freight_rate',
        label: string,
        options: {
            step: string;
            min?: string;
            required?: boolean;
            source: BiltyGoodsFieldSource;
            labelAction?: React.ReactNode;
            decimals?: number;
            integer?: boolean;
        },
    ) => (
        <div className="space-y-1">
            {options.labelAction ? (
                <div className="flex items-center justify-between gap-2">
                    <Label
                        htmlFor={`${idPrefix}_${field}`}
                        className="text-xs whitespace-nowrap"
                        required={options.required ?? false}
                    >
                        {label}
                    </Label>
                    {options.labelAction}
                </div>
            ) : (
                <Label
                    htmlFor={`${idPrefix}_${field}`}
                    className="text-xs"
                    required={options.required ?? false}
                >
                    {label}
                </Label>
            )}
            <NumericInput
                id={`${idPrefix}_${field}`}
                decimals={options.decimals ?? 2}
                integer={options.integer}
                min={Number(options.min ?? 0)}
                required={options.required}
                className="h-9 text-end tabular-nums"
                value={row[field]}
                onChange={(value) =>
                    onField({ [field]: value }, options.source)
                }
            />
            <InputError message={errorFor(`${errorPrefix}.${field}`)} />
        </div>
    );

    return (
        <div className="space-y-3 rounded-lg border border-border/70 p-3">
            <div className="grid gap-3 md:grid-cols-3 xl:grid-cols-5">
                <SearchableCombobox
                    id={`${idPrefix}_goods_type_id`}
                    name={`${errorPrefix}.goods_type_id`}
                    label="Goods Type"
                    required
                    options={goodsTypeOptions}
                    value={row.goods_type_id}
                    onValueChange={(next) =>
                        onField(
                            {
                                goods_type_id: next,
                                hsn_code: masterHsnCode(goodsTypes, next),
                            },
                            'other',
                        )
                    }
                    clearable
                    placeholder="Select goods type…"
                    emptyMessage="No goods types yet."
                    error={errorFor(`${errorPrefix}.goods_type_id`)}
                    addAction={
                        onQuickCreateGoods
                            ? { label: 'Add', onClick: onQuickCreateGoods }
                            : undefined
                    }
                />
                <GoodsHsnField id={`${idPrefix}_hsn`} hsnCode={row.hsn_code} />
                <div className="space-y-1 xl:col-span-2">
                    <Label
                        htmlFor={`${idPrefix}_description`}
                        className="text-xs"
                    >
                        Description
                    </Label>
                    <Input
                        id={`${idPrefix}_description`}
                        className="h-9"
                        maxLength={255}
                        value={row.goods_description}
                        onChange={(event) =>
                            onField(
                                { goods_description: event.target.value },
                                'other',
                            )
                        }
                    />
                </div>
                {numberField('package_count', 'No. of Units', {
                    step: '1',
                    min: '1',
                    required: isUnitsRequired(row),
                    source: 'package_count',
                    integer: true,
                })}
                {numberField('weight_per_unit', 'Wt./Unit (MT)', {
                    step: '0.001',
                    source: 'weight_per_unit',
                    decimals: 3,
                })}
            </div>
            <div className="grid gap-3 md:grid-cols-3 xl:grid-cols-6">
                {numberField('actual_weight', 'Actual Weight (MT)', {
                    step: '0.001',
                    required: true,
                    source: 'actual_weight',
                    decimals: 3,
                })}
                {numberField('charged_weight', 'Charged Weight (MT)', {
                    step: '0.001',
                    required: true,
                    source: 'charged_weight',
                    decimals: 3,
                    labelAction:
                        row.charged_weight !== row.actual_weight &&
                        row.actual_weight !== '' ? (
                            <button
                                type="button"
                                className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                onClick={() => onField({}, 'match_actual')}
                            >
                                Actual
                            </button>
                        ) : null,
                })}
                {numberField('goods_value', 'Goods Value', {
                    step: '0.01',
                    source: 'other',
                    decimals: 2,
                })}
                <div className="space-y-1">
                    <Label
                        htmlFor={`${idPrefix}_rate_type`}
                        className="text-xs"
                        required
                    >
                        Rate Type
                    </Label>
                    <select
                        id={`${idPrefix}_rate_type`}
                        required
                        className="flex h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm"
                        value={row.freight_rate_type}
                        onChange={(event) =>
                            onField(
                                { freight_rate_type: event.target.value },
                                'other',
                            )
                        }
                    >
                        {FREIGHT_RATE_TYPE_OPTIONS.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                        {FREIGHT_RATE_TYPE_OPTIONS.some(
                            (option) => option.value === row.freight_rate_type,
                        ) ? null : (
                            <option value={row.freight_rate_type}>
                                {freightRateTypeLabel(row.freight_rate_type)}
                            </option>
                        )}
                    </select>
                </div>
                {numberField('freight_rate', 'Rate', {
                    step: '0.01',
                    min: '0.01',
                    required: true,
                    source: 'other',
                    decimals: 2,
                })}
                <div className="space-y-1">
                    <span className="text-xs font-medium">Freight</span>
                    <div className="flex h-9 items-center justify-between gap-2 rounded-md border border-input bg-muted/20 px-3 text-sm font-semibold tabular-nums">
                        <span>
                            {mayViewFreight && freight !== null
                                ? formatInr(freight)
                                : '—'}
                        </span>
                        {canRemove ? (
                            <button
                                type="button"
                                className="text-destructive"
                                aria-label="Remove goods row"
                                onClick={onRemove}
                            >
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        ) : null}
                    </div>
                </div>
            </div>
        </div>
    );
}
