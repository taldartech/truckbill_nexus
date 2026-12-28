<?php

namespace App\Http\Controllers\Branch\Concerns;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\GstPayableBySelection;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Support\FreightRateTypeCatalog;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyGoodsDescription;
use App\Domains\Print\BiltyGoodsHsn;
use App\Domains\Print\BiltyGstPayableBy;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateResolver;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\LrAdditionalCharge;
use App\Models\LrEwayBill;
use App\Models\LrGoodsRow;
use App\Models\OwnerCatalogueItem;
use App\Models\OwnerTyreLayout;
use App\Models\Station;
use App\Models\User;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Validation\Rule;

/**
 * Master options and quick-create URLs shared by the single Bilty form and the Linked Bilty form.
 */
trait PresentsBiltyForm
{
    /**
     * @param  list<VehicleOwnership>|null  $vehicleOwnerships  null omits vehicles (Partload form)
     * @return array<string, mixed>
     */
    protected function biltyFormOptions(
        Company $company,
        Branch $branch,
        ?array $vehicleOwnerships,
        bool $canCreateMasters = false,
    ): array {
        $partyOptions = app(PartyOptionQuery::class);
        $capabilities = app(CompanyCapabilityResolver::class);

        $stations = Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(300)
            ->get(['id', 'name', 'city', 'state']);

        $vehicles = $vehicleOwnerships === null ? [] : app(VehicleOptionQuery::class)->forBranch(
            company: $company,
            branch: $branch,
            limit: 200,
            ownerships: $vehicleOwnerships !== [] ? $vehicleOwnerships : null,
            withTripEligibility: in_array(VehicleOwnership::Own, $vehicleOwnerships, true),
        );

        return [
            'rateTypeOptions' => FreightRateTypeCatalog::inertiaOptions(),
            'consignors' => $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 300),
            'consignees' => $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 300),
            'billingCustomers' => $partyOptions->forRoles($company, $branch, PartyRoleType::Customer, 300),
            'stations' => $stations->map(fn (Station $station): array => [
                'id' => $station->id,
                'name' => $station->name,
                'city' => $station->city,
                'state' => $station->state,
            ])->values()->all(),
            'goodsTypes' => $this->catalogueOptions($company, OwnerCatalogueType::GoodsType),
            'gstPayableBy' => [
                'applicable' => app(BiltyGstPayableBy::class)->isApplicable($company, $branch),
                'options' => GstPayableBySelection::formOptions(),
            ],
            'packageTypes' => $this->catalogueOptions($company, OwnerCatalogueType::PackageType),
            'vehicles' => $vehicles,
            'drivers' => $capabilities->allowsRead($company, CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE)
                ? $partyOptions->forRoles($company, $branch, PartyRoleType::Driver, 300)
                : [],
            'bankCashAccounts' => ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TRIPS)
                || $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR))
                ? BankCashAccount::query()
                    ->where('company_id', $company->id)
                    ->where(function ($query) use ($branch): void {
                        $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
                    })
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->get(['id', 'name', 'account_kind'])
                    ->map(fn (BankCashAccount $acc): array => [
                        'id' => (string) $acc->id,
                        'name' => (string) $acc->name,
                        'account_type' => (string) $acc->account_kind,
                    ])->values()->all()
                : [],
            'vehicleQuickCreate' => $this->vehicleQuickCreateOptions($company, $branch, $canCreateMasters),
        ];
    }

    /**
     * Master option and quick-create endpoints the Bilty forms call.
     *
     * @return array<string, string|null>
     */
    protected function biltyMasterUrls(User $actor, Company $company, Branch $branch, CompanyAccessService $access, PermissionAuthorizer $authorizer): array
    {
        $capabilities = app(CompanyCapabilityResolver::class);
        $canCreateMaster = $this->masterPermissions($actor, $company, $branch, $access, $authorizer)['can_create'];
        $canCreateParty = $canCreateMaster && $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES);
        $canCreateVehicle = $canCreateMaster && $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_VEHICLES);

        return [
            'parties_options' => route('branch.parties.options', absolute: false),
            'parties_tds_for_payee' => route('branch.parties.tds-for-payee', absolute: false),
            'parties_create' => $canCreateParty ? route('branch.parties.create', absolute: false) : null,
            'parties_store' => $canCreateParty ? route('branch.parties.store', absolute: false) : null,
            'vehicles_options' => route('branch.vehicles.options', absolute: false),
            'vehicles_create' => $canCreateVehicle ? route('branch.vehicles.create', absolute: false) : null,
            'vehicles_store' => $canCreateVehicle ? route('branch.vehicles.store', absolute: false) : null,
            'goods_types_store' => $canCreateMaster && $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_GOODS_TYPES)
                ? route('branch.goods-types.store', absolute: false)
                : null,
            'package_types_store' => $canCreateMaster && $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_PACKAGE_TYPES)
                ? route('branch.package-types.store', absolute: false)
                : null,
            'stations_store' => $canCreateMaster && $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_STATIONS)
                ? route('branch.stations.store', absolute: false)
                : null,
        ];
    }

    /**
     * @return list<array{id: string, name: string, hsn_code?: string|null}>
     */
    private function catalogueOptions(Company $company, OwnerCatalogueType $type): array
    {
        $columns = $type === OwnerCatalogueType::GoodsType ? ['id', 'name', 'hsn_code'] : ['id', 'name'];

        return array_values(OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(200)
            ->get($columns)
            ->map(function (OwnerCatalogueItem $item) use ($type): array {
                $option = ['id' => (string) $item->id, 'name' => (string) $item->name];
                if ($type === OwnerCatalogueType::GoodsType) {
                    $option['hsn_code'] = $item->hsn_code;
                }

                return $option;
            })
            ->all());
    }

    /**
     * Catalogue / driver / ownership options for inline Vehicle quick create on Bilty.
     *
     * @return array{
     *     ownershipOptions: list<array{value: string, label: string}>,
     *     truckTypesAvailable: bool,
     *     truckTypes: list<array{id: string, name: string}>,
     *     tyreLayouts: list<array{id: string, name: string}>,
     *     drivers: list<array{id: string, name: string, driver_type?: mixed}>,
     *     truckTypesStoreUrl: ?string,
     *     tyreLayoutsStoreUrl: ?string
     * }
     */
    protected function vehicleQuickCreateOptions(Company $company, Branch $branch, bool $canCreateMasters = false): array
    {
        $capabilities = app(CompanyCapabilityResolver::class);
        $allowedOwnerships = $capabilities->allowedVehicleOwnerships($company);
        $allowsOwn = in_array(VehicleOwnership::Own, $allowedOwnerships, true);
        $truckTypesAvailable = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TRUCK_TYPES);

        $tyreLayouts = $allowsOwn
            ? OwnerTyreLayout::query()
                ->where('owner_user_id', $company->owner_user_id)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name'])
            : collect();

        $drivers = $capabilities->allowsRead($company, CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE)
            ? app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::Driver, 100)
            : [];

        return [
            'ownershipOptions' => array_values(collect($allowedOwnerships)->map(fn (VehicleOwnership $ownership): array => [
                'value' => $ownership->value,
                'label' => $ownership->label(),
            ])->all()),
            'truckTypesAvailable' => $truckTypesAvailable,
            'truckTypes' => $truckTypesAvailable ? $this->catalogueOptions($company, OwnerCatalogueType::TruckType) : [],
            'tyreLayouts' => array_values($tyreLayouts->map(fn (OwnerTyreLayout $item): array => [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
            ])->all()),
            'drivers' => array_values(collect($drivers)->map(fn (array $driver): array => [
                'id' => (string) $driver['id'],
                'name' => (string) $driver['name'],
                'driver_type' => $driver['driver_type'] ?? null,
            ])->all()),
            'truckTypesStoreUrl' => $canCreateMasters && $capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRUCK_TYPES)
                ? route('branch.truck-types.store', absolute: false)
                : null,
            'tyreLayoutsStoreUrl' => $canCreateMasters && $allowsOwn
                ? route('branch.tyre-layouts.store', absolute: false)
                : null,
        ];
    }

    /**
     * Common goods / e-way bill / charges / shipment validation rules shared by FTL and Partload Bilty controllers.
     *
     * @return array<string, mixed>
     */
    protected function biltyCorePayloadRules(bool $forUpdate = false): array
    {
        $rules = [
            'billing_customer_party_id' => ['required', 'uuid'],
            'lr_date' => ['nullable', 'date'],
            'from_station_id' => ['nullable', 'uuid'],
            'to_station_id' => ['nullable', 'uuid'],
            'consignor_party_id' => ['nullable', 'uuid'],
            'consignee_party_id' => ['nullable', 'uuid'],
            'goods_value' => ['nullable', 'numeric', 'min:0'],
            'external_gr_number' => ['nullable', 'string', 'max:100'],
            'client_invoice_number' => ['nullable', 'string', 'max:100'],
            'client_reference_number' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9\/\-]*$/'],
            'lc_number' => ['nullable', 'string', 'max:100'],
            'lc_date' => ['nullable', 'date'],
            'seal_number' => ['nullable', 'string', 'max:100'],
            'reference_by' => ['nullable', 'string', 'max:255'],
            'reference_by_party_id' => ['nullable', 'uuid'],
            'goods' => ['required', 'array', 'min:1'],
            'goods.*.id' => ['nullable', 'uuid'],
            'goods.*.goods_type_id' => ['nullable', 'uuid'],
            'gst_payable_by_selection' => ['nullable', 'string', Rule::enum(GstPayableBySelection::class)],
            'gst_payable_by_party_id' => ['nullable', 'uuid'],
            'goods.*.package_type_id' => ['nullable', 'uuid'],
            'goods.*.goods_description' => ['nullable', 'string', 'max:255'],
            'goods.*.package_count' => ['nullable', 'required_if:goods.*.freight_rate_type,'.FreightRateType::PerPackageUnit->value, 'integer', 'min:1'],
            'goods.*.actual_weight' => ['required', 'numeric', 'gt:0'],
            'goods.*.charged_weight' => ['required', 'numeric', 'gt:0'],
            'goods.*.freight_rate_type' => ['required', Rule::enum(FreightRateType::class)],
            'goods.*.rate_semantics' => ['nullable', 'string', Rule::in(['weight_kg', 'weight_mt'])],
            'goods.*.freight_rate' => ['required', 'numeric', 'gt:0'],
            'goods.*.goods_value' => ['nullable', 'numeric', 'min:0'],
            'eway_bills' => ['nullable', 'array'],
            'eway_bills.*.ewb_number' => ['required', 'string', 'max:64'],
            'eway_bills.*.ewb_date' => ['nullable', 'date'],
            'eway_bills.*.valid_until' => ['required', 'date'],
            'additional_charges' => ['nullable', 'array'],
            'additional_charges.*.description' => ['required', 'string', 'max:255'],
            'additional_charges.*.amount' => ['required', 'numeric', 'gt:0'],
        ];

        if (! $forUpdate) {
            $rules['number_mode'] = ['nullable', Rule::in(['auto', 'manual'])];
            $rules['lr_number'] = ['nullable', 'string', 'max:64'];
        }

        return $rules;
    }

    /**
     * Partload Bilty: billing customer is derived server-side when omitted.
     *
     * @return array<string, mixed>
     */
    protected function partloadBiltyCorePayloadRules(bool $forUpdate = false): array
    {
        $rules = $this->biltyCorePayloadRules($forUpdate);
        $rules['billing_customer_party_id'] = ['nullable', 'uuid'];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function biltyValidationMessages(): array
    {
        return [
            'goods.*.package_count.required_if' => 'Enter the No. of Units — it is required when the Rate Type is Per Unit.',
            'goods.*.package_count.integer' => 'No. of Units must be a whole number.',
            'goods.*.package_count.min' => 'No. of Units must be at least 1.',
            'client_reference_number.regex' => 'Client Reference Number may contain letters, numbers, hyphens, and slashes only.',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $tripPlanning
     * @return array<string, mixed>
     */
    protected function serializeBiltyDetail(
        LorryReceipt $lr,
        FreightAmountPresentation $freightPresentation,
        bool $maySeeFreight,
        ?array $tripPlanning = null,
    ): array {
        return [
            'id' => $lr->id,
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'workflow_context' => $lr->workflow_context->value,
            'status' => $lr->status->value,
            'status_label' => $lr->status->label(),
            'from_text' => $lr->from_text,
            'to_text' => $lr->to_text,
            'from_station_id' => $lr->from_station_id,
            'to_station_id' => $lr->to_station_id,
            'from_station_name' => $lr->fromStation?->name,
            'to_station_name' => $lr->toStation?->name,
            'consignor_party_id' => $lr->consignor_party_id,
            'consignee_party_id' => $lr->consignee_party_id,
            'vehicle_id' => $lr->vehicle_id,
            'driver_party_id' => $lr->driver_party_id,
            'driver_name' => $lr->driver?->name,
            'intended_payee_type' => $lr->intended_payee_type,
            'intended_payee_party_id' => $lr->intended_payee_party_id,
            'intended_payee_party_name' => $lr->intendedPayee?->name,
            'intended_payee_contact_number' => $lr->intendedPayee?->contact_number,
            'billing_customer_party_id' => $lr->billing_customer_party_id,
            'billing_customer_name' => $lr->billingCustomer?->name,
            'billing_customer_gstin' => $lr->billingCustomer?->gstin,
            'cartage_type' => $lr->cartage_type,
            'cartage_account_id' => $lr->cartage_account_id,
            'cartage_account_name' => filled($lr->cartage_account_id)
                ? BankCashAccount::query()->whereKey($lr->cartage_account_id)->value('name')
                : null,
            'consignor_name' => $lr->consignor?->name,
            'consignor_address' => $lr->consignor?->address,
            'consignor_city' => $lr->consignor?->city,
            'consignor_state' => $lr->consignor?->state,
            'consignor_contact_number' => $lr->consignor?->contact_number,
            'consignor_gstin' => $lr->consignor?->gstin,
            'consignee_name' => $lr->consignee?->name,
            'consignee_address' => $lr->consignee?->address,
            'consignee_city' => $lr->consignee?->city,
            'consignee_state' => $lr->consignee?->state,
            'consignee_contact_number' => $lr->consignee?->contact_number,
            'consignee_gstin' => $lr->consignee?->gstin,
            'vehicle_registration' => $lr->vehicle?->registration_number,
            'trip_id' => $lr->trip_id,
            'trip_sequence_no' => $lr->trip_sequence_no,
            'trip_pickup_code' => $lr->trip_pickup_code,
            'trip_drop_code' => $lr->trip_drop_code,
            'trip_planning' => $tripPlanning,
            'goods_value' => $lr->goods_value,
            'external_gr_number' => $lr->external_gr_number,
            'client_invoice_number' => $lr->client_invoice_number,
            'client_reference_number' => $lr->client_reference_number,
            'lc_number' => $lr->lc_number,
            'lc_date' => $lr->lc_date?->toDateString(),
            'seal_number' => $lr->seal_number,
            'reference_by' => $lr->reference_by,
            'reference_by_party_id' => $lr->reference_by_party_id,
            'reference_by_party_name' => $lr->referenceByParty?->name,
            'freight_total' => $freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
            'additional_charges_total' => $freightPresentation->presentAmount($lr->additional_charges_total, $maySeeFreight),
            'freight_payment_term' => $lr->freight_payment_term?->value,
            'freight_payment_term_label' => $lr->freight_payment_term?->label(),
            'gst_liability_by' => $lr->gst_liability_by,
            'gst_payable_by_selection' => $lr->gst_payable_by_selection,
            'gst_payable_by_party_id' => $lr->gst_payable_by_party_id,
            'gst_payable_by_party_name' => $lr->gst_payable_by_party_name,
            'gst_payable_by_tax_liability' => $lr->gst_payable_by_tax_liability,
            'gst_payable_by' => $this->resolvedGstPayableBy($lr),
            'less_advance_received' => $freightPresentation->presentAmount($lr->less_advance_received, $maySeeFreight),
            'advance_payment_mode' => $lr->advance_payment_mode,
            'delivered_at' => $lr->delivered_at?->toIso8601String(),
            'cancelled_at' => $lr->cancelled_at?->toIso8601String(),
            'cancellation_remark' => $lr->cancellation_remark,
            'goods' => $lr->goodsRows->map(function (LrGoodsRow $row) use ($freightPresentation, $maySeeFreight, $lr): array {
                $typeName = $row->goodsType?->name;
                $description = $lr->workflow_context === LrWorkflowContext::OwnFleet
                    ? OwnFleetBiltyGoodsDescription::sanitize(
                        $row->goods_description !== null ? (string) $row->goods_description : null,
                    )
                    : $row->goods_description;
                $goodsLabel = $lr->workflow_context === LrWorkflowContext::OwnFleet
                    ? OwnFleetBiltyGoodsDescription::label(
                        $row->goods_description !== null ? (string) $row->goods_description : null,
                        $typeName,
                    )
                    : (filled($description) ? (string) $description : ($typeName ?? 'Goods'));

                return [
                    'id' => $row->id,
                    'position' => $row->position,
                    'goods_type_id' => $row->goods_type_id,
                    'package_type_id' => $row->package_type_id,
                    'goods_type_name' => $typeName,
                    'package_type_name' => $row->packageType?->name,
                    'goods_description' => $description,
                    'goods_label' => BiltyGoodsHsn::appendToDescription($goodsLabel, $row->hsn_code),
                    'hsn_code' => $row->hsn_code,
                    'package_count' => $row->package_count,
                    'actual_weight' => $row->actual_weight,
                    'charged_weight' => $row->charged_weight,
                    'freight_rate_type' => $row->freight_rate_type->value,
                    'rate_semantics' => $row->rate_semantics->value,
                    'freight_rate' => $freightPresentation->presentRate($row->freight_rate, $maySeeFreight),
                    'freight_amount' => $freightPresentation->presentAmount($row->freight_amount, $maySeeFreight),
                    'goods_value' => $row->goods_value,
                ];
            })->values()->all(),
            'eway_bills' => $lr->ewayBills->map(function (LrEwayBill $bill): array {
                return [
                    'id' => $bill->id,
                    'ewb_number' => $bill->ewb_number,
                    'ewb_date' => $bill->ewb_date?->toDateString(),
                    'valid_until' => $bill->valid_until?->toDateString(),
                    'valid_until_formatted' => $bill->valid_until?->format('d-M-Y'),
                ];
            })->values()->all(),
            'additional_charges' => $lr->additionalCharges->map(function (LrAdditionalCharge $charge) use ($freightPresentation, $maySeeFreight): array {
                return [
                    'id' => $charge->id,
                    'description' => $charge->description,
                    'amount' => $freightPresentation->presentAmount($charge->amount, $maySeeFreight),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function biltyPrintShellData(
        LorryReceipt $lr,
        Company $company,
        Branch $branch,
        bool $maySeeFreight,
    ): array {
        $effectiveGst = app(EffectiveGstConfigurationResolver::class)->resolve($company, $branch);
        $gstRatePercent = DecimalMoney::normalize($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0, 4);
        $exemptionLimit = DecimalMoney::normalize($effectiveGst->gstExemptionLimit, 2);
        $subtotalAmount = bcadd(
            DecimalMoney::normalize($lr->freight_total, 2),
            DecimalMoney::normalize($lr->additional_charges_total, 2),
            2,
        );
        $gstSummary = BiltyPrintConfig::calculatePrintGstSummary(
            subtotalAmount: $subtotalAmount,
            gstRatePercent: $gstRatePercent,
            exemptionLimit: $exemptionLimit,
            gstLiabilityBy: $lr->gst_liability_by,
        );
        $resolved = app(PrintTemplateResolver::class)->resolve(
            $company,
            $branch,
            PrintDocumentType::forLrWorkflowContext($lr->workflow_context),
        );
        $printConfig = is_array($branch->bilty_print_config) ? $branch->bilty_print_config : null;
        $copies = BiltyPrintConfig::resolvePrintCopies(
            $printConfig,
            $resolved['copies_source'],
            $resolved['enabled_copies'],
            $lr->freight_payment_term,
        );
        if (! $maySeeFreight) {
            $copies = array_map(
                fn (array $copy): array => [...$copy, 'show_amount' => false],
                $copies,
            );
        }
        if ($copies === []) {
            $copies = [[
                'key' => 'office',
                'label' => 'Office Copy',
                'show_amount' => $maySeeFreight && BiltyPrintConfig::shouldShowAmount($printConfig, $lr->freight_payment_term),
                'payment_stamp' => BiltyPrintConfig::paymentStampLabel($printConfig, $lr->freight_payment_term),
            ]];
        }

        return [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'gstin' => $company->gstin,
                'pan' => $company->pan,
                'registered_address' => $company->registered_address,
                'city' => $company->city,
                'state' => $company->state,
                'pin' => $company->pin,
                'mobile' => $company->mobile,
                'logo_url' => ($resolved['options']['show_company_logo'] || $resolved['options']['show_logo_watermark']) && $company->logo_file_id !== null
                    ? route('branch.company.logo', absolute: false)
                    : null,
                'signature_url' => $company->signature_file_id !== null
                    ? route('branch.company.signature', absolute: false)
                    : null,
                'branches' => $company->branches()
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->limit(4)
                    ->get(['name', 'address', 'contact_number'])
                    ->map(fn (Branch $b): array => [
                        'name' => $b->name,
                        'address' => $b->address,
                        'contact_number' => $b->contact_number,
                    ])
                    ->values()
                    ->all(),
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'address' => $branch->address,
                'gstin' => $effectiveGst->gstin ?? $branch->gstin,
                'contact_number' => $branch->contact_number,
            ],
            'copies' => $copies,
            'gstSummary' => $maySeeFreight ? $gstSummary : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolvedGstPayableBy(LorryReceipt $lr): ?array
    {
        $lr->loadMissing(['company', 'branch', 'gstPayableByParty', 'billingCustomer', 'consignor', 'consignee']);
        if ($lr->company === null || $lr->branch === null) {
            return null;
        }

        return app(BiltyGstPayableBy::class)->resolve($lr, $lr->company, $lr->branch);
    }
}
