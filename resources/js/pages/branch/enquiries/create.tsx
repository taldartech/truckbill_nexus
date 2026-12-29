import { Form, Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, MapPin, Package, Save } from 'lucide-react';
import { type ReactNode, useEffect, useMemo, useRef, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationRoute,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import { FormSection } from '@/components/form-section';
import { StateCityFields } from '@/components/geography/state-city-fields';
import InputError from '@/components/input-error';
import { GoodsHsnField } from '@/components/bilty/goods-hsn-field';
import { QuickCreateCatalogueSheet } from '@/components/masters/quick-create-catalogue-sheet';
import { PageShell } from '@/components/page-shell';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import { formatWeightMt } from '@/lib/display-format';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
    namedFormText,
    snapshotNamedForm,
    type NamedFormFields,
} from '@/lib/create-form-draft';
import {
    fetchSelectedPartyOption,
    findOptionById,
} from '@/lib/create-form-draft-options';
import { readCanQuickCreateGeography } from '@/lib/geography-permissions';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

const ENQUIRY_FORM_ID = 'enquiry-create-form';

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    customers: PartyOption[];
    consignors: PartyOption[];
    consignees: PartyOption[];
    goods_types: { id: string; name: string; hsn_code?: string | null }[];
    vehicle_types: { id: string; name: string }[];
    urls: {
        index: string;
        store: string;
        parties_create?: string;
        parties_store?: string;
        parties_options?: string;
        goods_types_store?: string;
        truck_types_store?: string;
    };
};

export default function BranchEnquiryCreate({
    company,
    branch,
    customers,
    consignors,
    consignees,
    goods_types,
    vehicle_types,
    urls,
}: Props) {
    const { errors } = usePage<{ errors?: Record<string, string> }>().props;
    const canQuickCreateGeo = readCanQuickCreateGeography(usePage().props);
    const restored = useRestoredCreateFormDraft<EnquiryCreateDraft>(
        true,
        CREATE_FORM_KEYS.enquiries,
    );

    const submitAllowed = useRef(false);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [review, setReview] = useState<EnquiryReview | null>(null);

    const [customerPartyId, setCustomerPartyId] = useState(
        restored?.customerPartyId ?? '',
    );
    const [consignorPartyId, setConsignorPartyId] = useState(
        restored?.consignorPartyId ?? '',
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        restored?.consigneePartyId ?? '',
    );
    const [consignorParty, setConsignorParty] = useState<PartyOption | null>(
        () => findOptionById(consignors, consignorPartyId),
    );
    const [consigneeParty, setConsigneeParty] = useState<PartyOption | null>(
        () => findOptionById(consignees, consigneePartyId),
    );
    const [goodsTypeId, setGoodsTypeId] = useState(restored?.goodsTypeId ?? '');
    const [extraGoodsTypes, setExtraGoodsTypes] = useState<ComboboxOption[]>(
        [],
    );
    const [goodsHsnById, setGoodsHsnById] = useState<Record<string, string>>(
        () =>
            Object.fromEntries(
                goods_types
                    .filter((row) => Boolean(row.hsn_code))
                    .map((row) => [row.id, row.hsn_code ?? '']),
            ),
    );
    const [extraVehicleTypes, setExtraVehicleTypes] = useState<
        ComboboxOption[]
    >([]);
    const [goodsQuickCreateOpen, setGoodsQuickCreateOpen] = useState(false);
    const [vehicleQuickCreateOpen, setVehicleQuickCreateOpen] = useState(false);

    const [fromRoute, setFromRoute] = useState<RouteSelection>(
        mergeCreateFormDraft(EMPTY_ROUTE, {
            state_id: restored?.fromRoute?.state_id ?? '',
            city_id: restored?.fromRoute?.city_id ?? '',
        }),
    );
    const [toRoute, setToRoute] = useState<RouteSelection>(
        mergeCreateFormDraft(EMPTY_ROUTE, {
            state_id: restored?.toRoute?.state_id ?? '',
            city_id: restored?.toRoute?.city_id ?? '',
        }),
    );

    useEffect(() => {
        const hydrate = (
            partyId: string,
            current: PartyOption | null,
            list: PartyOption[],
            apply: (party: PartyOption | null) => void,
        ): void => {
            if (partyId === '') {
                apply(null);
                return;
            }
            if (current?.id === partyId) {
                return;
            }
            const found = findOptionById(list, partyId);
            if (found) {
                apply(found);
                return;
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
            consignors,
            setConsignorParty,
        );
        hydrate(
            consigneePartyId,
            consigneeParty,
            consignees,
            setConsigneeParty,
        );
        // Restore consignor/consignee labels from stored IDs.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [consigneePartyId, consignorPartyId]);
    const draft = useCreateFormDraftAutosave({
        enabled: true,
        formKey: CREATE_FORM_KEYS.enquiries,
        formId: ENQUIRY_FORM_ID,
        watch: {
            customerPartyId,
            consignorPartyId,
            consigneePartyId,
            goodsTypeId,
            fromRoute,
            toRoute,
        },
        getSnapshot: () =>
            ({
                fields: snapshotNamedForm(ENQUIRY_FORM_ID),
                customerPartyId,
                consignorPartyId,
                consigneePartyId,
                goodsTypeId,
                fromRoute: {
                    state_id: fromRoute.state_id,
                    city_id: fromRoute.city_id,
                },
                toRoute: {
                    state_id: toRoute.state_id,
                    city_id: toRoute.city_id,
                },
            }) satisfies EnquiryCreateDraft,
    });

    const goodsComboboxOptions = useMemo(
        () => [
            ...goods_types.map((row) => ({ id: row.id, label: row.name })),
            ...extraGoodsTypes,
        ],
        [extraGoodsTypes, goods_types],
    );

    const vehicleComboboxOptions = useMemo(
        () => [
            ...vehicle_types.map((row) => ({ id: row.id, label: row.name })),
            ...extraVehicleTypes,
        ],
        [extraVehicleTypes, vehicle_types],
    );

    const originLocation =
        errors?.from_state_id || errors?.from_city_id
            ? null
            : partyMasterLocation(consignorParty);
    const destinationLocation =
        errors?.to_state_id || errors?.to_city_id
            ? null
            : partyMasterLocation(consigneeParty);

    const selectConsignor = (party: PartyOption | null) => {
        setConsignorPartyId(party?.id ?? '');
        setConsignorParty(party);
        setFromRoute(EMPTY_ROUTE);
    };

    const selectConsignee = (party: PartyOption | null) => {
        setConsigneePartyId(party?.id ?? '');
        setConsigneeParty(party);
        setToRoute(EMPTY_ROUTE);
    };

    const labelForGoods = (id: string) =>
        goodsComboboxOptions.find((row) => row.id === id)?.label ?? '—';

    const labelForVehicle = (id: string) =>
        vehicleComboboxOptions.find((row) => row.id === id)?.label ?? '—';

    const labelForParty = (id: string, options: PartyOption[]) =>
        options.find((row) => row.id === id)?.short_name ||
        options.find((row) => row.id === id)?.name ||
        '—';

    const routeReviewValue = (location: string | null, route: RouteSelection) =>
        location ??
        ([route.city, route.state].filter((part) => part !== '').join(', ') ||
            '—');

    const openConfirmation = (form: HTMLFormElement) => {
        const data = new FormData(form);

        const text = (key: string): string => {
            const value = data.get(key);

            return typeof value === 'string' ? value.trim() : '';
        };
        const pickupDate = text('expected_loading_date');

        setReview({
            goodsType: labelForGoods(text('goods_type_id')),
            weight: formatWeightMt(text('weight_mt')),
            vehicleType: labelForVehicle(text('vehicle_type_id')),
            pickupDate: pickupDate ? formatDisplayDate(pickupDate) : '—',
            partyName: text('party_name') || '—',
            customer: customerPartyId
                ? labelForParty(customerPartyId, customers)
                : '—',
            consignor:
                consignorParty?.short_name || consignorParty?.name || '—',
            consignee:
                consigneeParty?.short_name || consigneeParty?.name || '—',
            from: routeReviewValue(originLocation, fromRoute),
            to: routeReviewValue(destinationLocation, toRoute),
            notes: text('instructions'),
        });
        setConfirmOpen(true);
    };

    const handleBeforeSubmit = (): boolean => {
        if (!submitAllowed.current) {
            const form = document.getElementById('enquiry-create-form');
            if (form instanceof HTMLFormElement) {
                openConfirmation(form);
            }
            return false;
        }
        submitAllowed.current = false;
        return true;
    };

    const handleConfirm = () => {
        submitAllowed.current = true;
        const form = document.getElementById(
            'enquiry-create-form',
        ) as HTMLFormElement | null;
        form?.requestSubmit();
    };

    return (
        <>
            <Head title={`Create enquiry · ${branch.name}`} />
            <PageShell
                compact
                title="Create enquiry"
                description={`${company.name} · ${branch.name}`}
                actions={
                    <AppIconAction
                        icon={ArrowLeft}
                        label="Back to enquiries"
                        href={urls.index}
                        variant="outline"
                    />
                }
            >
                <Form
                    id="enquiry-create-form"
                    action={urls.store}
                    method="post"
                    className="space-y-3"
                    onBefore={handleBeforeSubmit}
                    onSuccess={() => {
                        draft.markSubmittedSuccessfully();
                        setConfirmOpen(false);
                    }}
                >
                    {({ processing, errors: formErrors }) => (
                        <>
                            <FormSection
                                title="Enquiry information"
                                description="Goods, weight, vehicle, and pickup date."
                                compact
                                columns={1}
                            >
                                <div className="grid items-start gap-2.5 sm:grid-cols-2 lg:grid-cols-12">
                                    <div className="lg:col-span-4">
                                        <SearchableCombobox
                                            id="goods_type_id"
                                            name="goods_type_id"
                                            label="Goods type"
                                            options={goodsComboboxOptions}
                                            value={goodsTypeId}
                                            required
                                            error={errors?.goods_type_id}
                                            addAction={
                                                urls.goods_types_store
                                                    ? {
                                                          label: '+ Add',
                                                          onClick: () =>
                                                              setGoodsQuickCreateOpen(
                                                                  true,
                                                              ),
                                                      }
                                                    : undefined
                                            }
                                            onValueChange={(id) =>
                                                setGoodsTypeId(id)
                                            }
                                        />
                                    </div>
                                    <div className="lg:col-span-2">
                                        <GoodsHsnField
                                            id="enquiry_goods_hsn"
                                            hsnCode={goodsHsnById[goodsTypeId]}
                                        />
                                    </div>
                                    <div className="space-y-2 lg:col-span-2">
                                        <div className="flex min-h-5 items-center">
                                            <Label htmlFor="weight_mt" required>
                                                Weight (MT)
                                            </Label>
                                        </div>
                                        <NumericInput
                                            decimals={3}
                                            min={0}
                                            id="weight_mt"
                                            name="weight_mt"
                                            required
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'weight_mt',
                                            )}
                                        />
                                        <InputError
                                            message={errors?.weight_mt}
                                        />
                                    </div>
                                    <div className="lg:col-span-4">
                                        <SearchableCombobox
                                            id="vehicle_type_id"
                                            name="vehicle_type_id"
                                            label="Vehicle type"
                                            options={vehicleComboboxOptions}
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'vehicle_type_id',
                                            )}
                                            required
                                            error={errors?.vehicle_type_id}
                                            addAction={
                                                urls.truck_types_store
                                                    ? {
                                                          label: '+ Add',
                                                          onClick: () =>
                                                              setVehicleQuickCreateOpen(
                                                                  true,
                                                              ),
                                                      }
                                                    : undefined
                                            }
                                        />
                                    </div>
                                    <div className="space-y-2 lg:col-span-2">
                                        <div className="flex min-h-5 items-center">
                                            <Label htmlFor="expected_loading_date">
                                                Pickup date
                                            </Label>
                                        </div>
                                        <Input
                                            id="expected_loading_date"
                                            name="expected_loading_date"
                                            type="date"
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'expected_loading_date',
                                            )}
                                        />
                                        <InputError
                                            message={
                                                errors?.expected_loading_date
                                            }
                                        />
                                    </div>
                                </div>
                            </FormSection>

                            <FormSection
                                title="Party and route information"
                                description="Party, consignor/consignee, and from/to geography."
                                compact
                                columns={1}
                            >
                                <div className="grid items-start gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                                    <div className="space-y-2">
                                        <div className="flex min-h-5 items-center">
                                            <Label htmlFor="party_name">
                                                Party name
                                            </Label>
                                        </div>
                                        <Input
                                            id="party_name"
                                            name="party_name"
                                            placeholder="Free-text party when not in master"
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'party_name',
                                            )}
                                        />
                                        <InputError
                                            message={errors?.party_name}
                                        />
                                    </div>
                                    <SearchablePartySelect
                                        id="customer_party_id"
                                        name="customer_party_id"
                                        label="Customer"
                                        options={customers}
                                        searchUrl={urls.parties_options}
                                        role="customer"
                                        value={customerPartyId}
                                        onValueChange={setCustomerPartyId}
                                        createStoreUrl={urls.parties_store}
                                        createHref={urls.parties_create}
                                        createLabel="Add"
                                        createRole="customer"
                                        error={errors?.customer_party_id}
                                    />
                                    <SearchablePartySelect
                                        id="consignor_party_id"
                                        name="consignor_party_id"
                                        label="Consignor"
                                        options={consignors}
                                        searchUrl={urls.parties_options}
                                        role="customer"
                                        value={consignorPartyId}
                                        onPartyChange={selectConsignor}
                                        createStoreUrl={urls.parties_store}
                                        createHref={urls.parties_create}
                                        createLabel="Add"
                                        createRole="customer"
                                        error={errors?.consignor_party_id}
                                    />
                                    <SearchablePartySelect
                                        id="consignee_party_id"
                                        name="consignee_party_id"
                                        label="Consignee"
                                        options={consignees}
                                        searchUrl={urls.parties_options}
                                        role="customer"
                                        value={consigneePartyId}
                                        onPartyChange={selectConsignee}
                                        createStoreUrl={urls.parties_store}
                                        createHref={urls.parties_create}
                                        createLabel="Add"
                                        createRole="customer"
                                        error={errors?.consignee_party_id}
                                    />
                                </div>

                                <div className="grid items-start gap-2.5 lg:grid-cols-2">
                                    <RouteEndpoint
                                        title="From"
                                        source="consignor"
                                        location={originLocation}
                                    >
                                        <StateCityFields
                                            fieldPrefix="from_"
                                            valueMode="ids"
                                            required
                                            compact
                                            stateId={fromRoute.state_id}
                                            cityId={fromRoute.city_id}
                                            stateName={fromRoute.state}
                                            cityName={fromRoute.city}
                                            canQuickCreate={canQuickCreateGeo}
                                            stateError={errors?.from_state_id}
                                            cityError={errors?.from_city_id}
                                            onChange={setFromRoute}
                                        />
                                    </RouteEndpoint>
                                    <RouteEndpoint
                                        title="To"
                                        source="consignee"
                                        location={destinationLocation}
                                    >
                                        <StateCityFields
                                            fieldPrefix="to_"
                                            valueMode="ids"
                                            required
                                            compact
                                            stateId={toRoute.state_id}
                                            cityId={toRoute.city_id}
                                            stateName={toRoute.state}
                                            cityName={toRoute.city}
                                            canQuickCreate={canQuickCreateGeo}
                                            stateError={errors?.to_state_id}
                                            cityError={errors?.to_city_id}
                                            onChange={setToRoute}
                                        />
                                    </RouteEndpoint>
                                </div>
                            </FormSection>

                            <FormSection
                                title="Notes & Special Requirements"
                                compact
                                columns={2}
                            >
                                <div className="space-y-1.5">
                                    <Label htmlFor="instructions">
                                        Notes / Instructions
                                    </Label>
                                    <textarea
                                        id="instructions"
                                        name="instructions"
                                        rows={2}
                                        defaultValue={namedFormText(
                                            restored?.fields,
                                            'instructions',
                                        )}
                                        placeholder="Optional instructions or notes…"
                                        className="min-h-14 w-full rounded-md border border-input bg-background px-3 py-1.5 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                    />
                                    <InputError
                                        message={errors?.instructions}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="special_requirements">
                                        Special Requirements
                                    </Label>
                                    <textarea
                                        id="special_requirements"
                                        name="special_requirements"
                                        rows={2}
                                        defaultValue={namedFormText(
                                            restored?.fields,
                                            'special_requirements',
                                        )}
                                        placeholder="Tarpaulin, side loading, escort, etc.…"
                                        className="min-h-14 w-full rounded-md border border-input bg-background px-3 py-1.5 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                    />
                                    <InputError
                                        message={errors?.special_requirements}
                                    />
                                </div>
                            </FormSection>

                            <div className="flex flex-wrap gap-2.5 pt-0.5">
                                <CreateFormDraftClearButton
                                    enabled
                                    disabled={processing}
                                    onClear={draft.clearDraftAndReload}
                                />
                                <Button
                                    type="submit"
                                    variant="primary"
                                    size="sm"
                                    disabled={processing}
                                    className="h-9 gap-2 px-4"
                                >
                                    <Save className="size-4" />
                                    {processing ? 'Saving…' : 'Save enquiry'}
                                </Button>
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="h-9 px-4"
                                >
                                    <Link href={urls.index}>Cancel</Link>
                                </Button>
                            </div>

                            {review ? (
                                <EnquiryCreateConfirmationDialog
                                    open={confirmOpen}
                                    onOpenChange={setConfirmOpen}
                                    review={review}
                                    processing={processing}
                                    errors={Object.values(formErrors)}
                                    onConfirm={handleConfirm}
                                />
                            ) : null}
                        </>
                    )}
                </Form>
            </PageShell>

            {urls.goods_types_store ? (
                <QuickCreateCatalogueSheet
                    open={goodsQuickCreateOpen}
                    onOpenChange={setGoodsQuickCreateOpen}
                    title="Goods Type"
                    storeUrl={urls.goods_types_store}
                    usesHsn
                    onCreated={(item) => {
                        const option = { id: item.id, label: item.name };
                        setExtraGoodsTypes((current) => [...current, option]);
                        setGoodsTypeId(item.id);
                        if (item.hsn_code) {
                            setGoodsHsnById((current) => ({
                                ...current,
                                [item.id]: item.hsn_code ?? '',
                            }));
                        }
                    }}
                />
            ) : null}

            {urls.truck_types_store ? (
                <QuickCreateCatalogueSheet
                    open={vehicleQuickCreateOpen}
                    onOpenChange={setVehicleQuickCreateOpen}
                    title="Vehicle Type"
                    storeUrl={urls.truck_types_store}
                    onCreated={(item) => {
                        const option = { id: item.id, label: item.name };
                        setExtraVehicleTypes((current) => [...current, option]);
                    }}
                />
            ) : null}
        </>
    );
}

type EnquiryReview = {
    goodsType: string;
    weight: string;
    vehicleType: string;
    pickupDate: string;
    partyName: string;
    customer: string;
    consignor: string;
    consignee: string;
    from: string;
    to: string;
    notes: string;
};

function EnquiryCreateConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors,
    onConfirm,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: EnquiryReview;
    processing: boolean;
    errors: string[];
    onConfirm: () => void;
}) {
    return (
        <ConfirmationDialog
            open={open}
            onOpenChange={onOpenChange}
            tone="create"
            size="large"
            title="Confirm New Enquiry"
            description="Review the enquiry before saving. Back to Edit keeps every entered value."
            processing={processing}
            error={
                errors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The enquiry"
                        errors={errors}
                    />
                ) : undefined
            }
            onConfirm={onConfirm}
        >
            <div className="grid gap-3 lg:grid-cols-2">
                <ConfirmationSection
                    title="Enquiry"
                    icon={Package}
                    tone="business"
                >
                    <ConfirmationInfoGrid
                        columns={2}
                        items={[
                            { label: 'Goods Type', value: review.goodsType },
                            { label: 'Weight', value: review.weight },
                            {
                                label: 'Vehicle Type',
                                value: review.vehicleType,
                            },
                            { label: 'Pickup Date', value: review.pickupDate },
                        ]}
                    />
                </ConfirmationSection>
                <ConfirmationSection
                    title="Parties & Route"
                    icon={MapPin}
                    tone="route"
                >
                    <ConfirmationInfoGrid
                        columns={2}
                        items={[
                            { label: 'Party Name', value: review.partyName },
                            { label: 'Customer', value: review.customer },
                            { label: 'Consignor', value: review.consignor },
                            { label: 'Consignee', value: review.consignee },
                        ]}
                    />
                    <ConfirmationRoute from={review.from} to={review.to} />
                </ConfirmationSection>
            </div>
            {review.notes ? (
                <ConfirmationInfoGrid
                    columns={1}
                    items={[{ label: 'Notes', value: review.notes }]}
                />
            ) : null}
        </ConfirmationDialog>
    );
}

type RouteSelection = {
    state_id: string;
    city_id: string;
    state: string;
    city: string;
};

type EnquiryCreateDraft = {
    fields: NamedFormFields;
    customerPartyId: string;
    consignorPartyId: string;
    consigneePartyId: string;
    goodsTypeId: string;
    fromRoute: Pick<RouteSelection, 'state_id' | 'city_id'>;
    toRoute: Pick<RouteSelection, 'state_id' | 'city_id'>;
};

const EMPTY_ROUTE: RouteSelection = {
    state_id: '',
    city_id: '',
    state: '',
    city: '',
};

/** Display label for a party's master location, or null when the route must be entered. */
function partyMasterLocation(party: PartyOption | null): string | null {
    if (!party?.state_id || !party.city_id || !party.city || !party.state) {
        return null;
    }

    return `${party.city}, ${party.state}`;
}

function RouteEndpoint({
    title,
    source,
    location,
    children,
}: {
    title: string;
    source: 'consignor' | 'consignee';
    location: string | null;
    children: ReactNode;
}) {
    return (
        <div
            className="space-y-1.5 rounded-lg border border-border/80 bg-muted/20 p-2.5"
            data-testid={`enquiry-route-${source}`}
        >
            <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                {title}
            </p>
            {location ? (
                <p className="text-sm text-muted-foreground">
                    <span className="font-medium text-foreground">
                        {location}
                    </span>{' '}
                    · from {source}
                </p>
            ) : (
                children
            )}
        </div>
    );
}
