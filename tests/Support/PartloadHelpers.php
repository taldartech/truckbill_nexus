<?php

use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Str;

require_once __DIR__.'/AccountingHttpHelpers.php';
require_once __DIR__.'/OwnFleetTripHelpers.php';

if (! function_exists('partloadGrantPermissions')) {
    function partloadGrantPermissions(): void
    {
        tripGrantMany('customer.admin', [
            PermissionCodes::LR_VIEW,
            PermissionCodes::LR_CREATE,
            PermissionCodes::PARTLOAD_CHALLAN_VIEW,
            PermissionCodes::PARTLOAD_CHALLAN_CREATE,
            PermissionCodes::PARTLOAD_CHALLAN_DISPATCH,
            PermissionCodes::PARTLOAD_CHALLAN_CANCEL,
            PermissionCodes::PARTLOAD_INWARD_VIEW,
            PermissionCodes::PARTLOAD_INWARD_CREATE,
            PermissionCodes::PARTLOAD_DR_VIEW,
            PermissionCodes::PARTLOAD_DR_CREATE,
            PermissionCodes::PARTLOAD_DR_EDIT,
            PermissionCodes::PARTLOAD_DR_DELETE,
        ]);
    }
}

if (! function_exists('partloadWorkspace')) {
    /**
     * @param  list<string>  $addonCodes
     * @return array<string, mixed>
     */
    function partloadWorkspace(array $addonCodes = []): array
    {
        // Callers that pass only ['accounting'] still need Challan/Inward for Partload operational fixtures.
        $addons = array_values(array_unique(array_merge(['challan_main_challan', 'inward_dr'], $addonCodes)));
        $ctx = tripWorkspace([SubscriptionModule::Partload->value], $addons);
        partloadGrantPermissions();

        $customer = app(PartyService::class)->create(
            actor: $ctx['owner'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Partload Customer '.Str::lower(Str::random(4)),
                'contact_number' => '9800099001',
                'state' => 'MH',
                'city' => 'Mumbai',
                'is_gst_applicable' => false,
            ],
            roles: [
                ['role' => PartyRoleType::Customer->value],
                ['role' => PartyRoleType::Consignor->value],
                ['role' => PartyRoleType::Consignee->value],
            ],
            remark: 'Partload customer',
        );

        $transporter = app(PartyService::class)->create(
            actor: $ctx['owner'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Partload Transporter '.Str::lower(Str::random(4)),
                'contact_number' => '9800099002',
                'pan' => 'AABCT9002E',
                'state' => 'MH',
                'city' => 'Mumbai',
                'is_gst_applicable' => false,
            ],
            roles: payeeRolesFor([
                'pan' => 'AABCT9002E',
                'pan_status' => 'active',
                'declaration' => true,
                'tds_percentage' => '1.00',
                'goods_vehicles_count' => 2,
            ]),
            remark: 'Partload transporter',
        );

        $ctx['vehicle']->forceFill([
            'ownership' => VehicleOwnership::Market,
            'owner_party_id' => $transporter->id,
            'truck_type_id' => null,
            'tyre_layout_id' => null,
            'primary_driver_party_id' => null,
        ])->save();

        $ctx['customer'] = $customer;
        $ctx['transporter'] = $transporter;

        return $ctx;
    }
}

if (! function_exists('partloadCreateBilty')) {
    function partloadCreateBilty(array $ctx, PartloadFreightPaymentTerm $term = PartloadFreightPaymentTerm::ToPay): LorryReceipt
    {
        $freight = $term === PartloadFreightPaymentTerm::Foc ? 0 : 1500;

        return app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
            'workflow_context' => LrWorkflowContext::Partload->value,
            'lr_date' => tripCompanyToday($ctx),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $ctx['customer']->id,
            'consignor_party_id' => $ctx['customer']->id,
            'consignee_party_id' => $ctx['customer']->id,
            'freight_payment_term' => $term->value,
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Partload cartons',
                'package_count' => 5,
                'actual_weight' => 1000,
                'charged_weight' => 1000,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => $freight,
                'freight_amount' => $freight,
            ]],
        ]);
    }
}

if (! function_exists('partloadMoveChallanInProgress')) {
    /**
     * Legacy Main Challan save moves a Created Challan to In Progress so it can be inwarded.
     *
     * @param  array<string, mixed>  $ctx
     */
    function partloadMoveChallanInProgress(array $ctx, PartloadChallan $challan): PartloadChallan
    {
        $fresh = $challan->fresh() ?? $challan;
        if ($fresh->status === PartloadChallanStatus::InProgress) {
            return $fresh;
        }

        $company = Company::query()->findOrFail($fresh->company_id);
        $branch = Branch::query()->findOrFail($fresh->branch_id);

        app(PartloadMainChallanService::class)->create(
            $company,
            $branch,
            $ctx['member'],
            [
                'from_station_id' => $fresh->from_station_id,
                'to_station_id' => $fresh->to_station_id,
                'vehicle_id' => $fresh->vehicle_id,
                'driver_party_id' => $fresh->driver_party_id,
                'partload_challan_ids' => [$fresh->id],
            ],
        );

        return $fresh->fresh() ?? $fresh;
    }
}

if (! function_exists('partloadDeliveryInwardLine')) {
    /**
     * Receive a Bilty through a Main Challan so a Delivery Receipt has a delivery-disposition GR line.
     *
     * @param  array<string, mixed>  $ctx
     */
    function partloadDeliveryInwardLine(array $ctx, LorryReceipt $lr): PartloadInwardLine
    {
        $lr->loadMissing(['goodsRows.goodsType', 'billingCustomer']);
        $goodsRow = $lr->goodsRows->whereNull('deleted_at')->sortBy('position')->first();
        if ($goodsRow === null) {
            throw new RuntimeException('Partload Bilty is missing goods rows.');
        }

        $packages = max((float) $goodsRow->package_count, 0.001);
        $weight = max((float) ($goodsRow->charged_weight ?? $goodsRow->actual_weight), 0.001);
        $freight = max((float) $lr->freight_total, 0.01);
        // External GR basis only supports Paid / To Pay. Non-collectable bilty terms map to Paid
        // so Delivery Receipt does not re-collect freight.
        $basis = match ($lr->freight_payment_term) {
            PartloadFreightPaymentTerm::ToPay => 'To Pay',
            default => 'Paid',
        };

        // External Inward requires Consignor/Consignee/Transporter roles; unified print fixtures
        // may only attach Customer to the billing party used on the source Bilty.
        partloadEnsurePartyHasRole($lr->company_id, (string) $lr->consignor_party_id, PartyRoleType::Consignor);
        partloadEnsurePartyHasRole($lr->company_id, (string) $lr->consignee_party_id, PartyRoleType::Consignee);

        $inward = app(PartloadInwardService::class)->createExternal($ctx['company'], $ctx['branch'], $ctx['member'], [
            'challan_number' => 'TEST-IN-'.Str::upper(Str::random(4)),
            'challan_date' => tripCompanyToday($ctx),
            'from_station_id' => $lr->from_station_id,
            'to_station_id' => $lr->to_station_id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $ctx['primaryDriver']->id,
            'lines' => [[
                'gr_number' => $lr->lr_number,
                'gr_date' => $lr->lr_date?->toDateString() ?? tripCompanyToday($ctx),
                'from_station_id' => $lr->from_station_id,
                'to_station_id' => $lr->to_station_id,
                'consignor_party_id' => $lr->consignor_party_id,
                'consignee_party_id' => $lr->consignee_party_id,
                'goods_type_id' => $goodsRow->goods_type_id,
                'packages' => $packages,
                'weight_kg' => $weight,
                'basis_of_booking' => $basis,
                'freight' => $freight,
                'private_marka' => filled($lr->reference_by) ? trim((string) $lr->reference_by) : null,
                'agent_party_id' => partloadExternalAgentPartyId($ctx, $lr),
            ]],
        ]);

        return $inward->lines->firstOrFail();
    }
}

if (! function_exists('partloadEnsurePartyHasRole')) {
    function partloadEnsurePartyHasRole(string $companyId, string $partyId, PartyRoleType $role): void
    {
        $existing = PartyRole::withTrashed()
            ->where('company_id', $companyId)
            ->where('party_id', $partyId)
            ->where('role', $role->value)
            ->first();

        if ($existing === null) {
            PartyRole::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $companyId,
                'party_id' => $partyId,
                'role' => $role->value,
            ]);

            return;
        }

        if ($existing->trashed() || $existing->deactivated_at !== null) {
            $existing->forceFill([
                'deleted_at' => null,
                'deactivated_at' => null,
            ])->save();
        }
    }
}

if (! function_exists('partloadExternalAgentPartyId')) {
    /**
     * Prefer an explicit transporter party; otherwise ensure billing/consignor has Transporter role.
     *
     * @param  array<string, mixed>  $ctx
     */
    function partloadExternalAgentPartyId(array $ctx, LorryReceipt $lr): string
    {
        if (isset($ctx['transporter']) && $ctx['transporter'] instanceof Party) {
            return (string) $ctx['transporter']->id;
        }

        $agentId = (string) ($lr->billing_customer_party_id ?: $lr->consignor_party_id);
        partloadEnsurePartyHasRole($lr->company_id, $agentId, PartyRoleType::Transporter);

        return $agentId;
    }
}

if (! function_exists('partloadCreateExternalInward')) {
    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $overrides
     */
    function partloadCreateExternalInward(array $ctx, array $overrides = []): PartloadInwardRegister
    {
        $forwardStation = $overrides['forward_station'] ?? Station::factory()->create([
            'owner_user_id' => $ctx['company']->owner_user_id,
            'name' => 'Forward Hub '.Str::lower(Str::random(3)),
            'city' => 'Pune',
            'state' => 'MH',
            'is_active' => true,
        ]);

        $payload = array_merge([
            'challan_number' => 'EXT-'.Str::upper(Str::random(4)),
            'challan_date' => tripCompanyToday($ctx),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $ctx['primaryDriver']->id,
            'lines' => [
                [
                    'gr_number' => 'GR-D-'.Str::upper(Str::random(4)),
                    'gr_date' => tripCompanyToday($ctx),
                    'from_station_id' => $ctx['fromStation']->id,
                    'to_station_id' => $ctx['toStation']->id,
                    'consignor_party_id' => $ctx['customer']->id,
                    'consignee_party_id' => $ctx['customer']->id,
                    'goods_type_id' => $ctx['goodsType']->id,
                    'packages' => 5,
                    'weight_kg' => 100,
                    'basis_of_booking' => 'To Pay',
                    'freight' => 500,
                    'agent_party_id' => $ctx['transporter']->id,
                ],
                [
                    'gr_number' => 'GR-F-'.Str::upper(Str::random(4)),
                    'gr_date' => tripCompanyToday($ctx),
                    'from_station_id' => $ctx['fromStation']->id,
                    'to_station_id' => $forwardStation->id,
                    'consignor_party_id' => $ctx['customer']->id,
                    'consignee_party_id' => $ctx['customer']->id,
                    'goods_type_id' => $ctx['goodsType']->id,
                    'packages' => 10,
                    'weight_kg' => 200,
                    'basis_of_booking' => 'Paid',
                    'freight' => 1200,
                    'agent_party_id' => $ctx['transporter']->id,
                ],
            ],
        ], $overrides);

        return app(PartloadInwardService::class)->createExternal(
            $ctx['company'],
            $ctx['branch'],
            $ctx['member'],
            $payload,
        );
    }
}

if (! function_exists('partloadActAsBranch')) {
    /**
     * Branch-panel HTTP auth for Partload LegacyParity and Feature tests.
     *
     * Delegates to {@see accountingActAs()} so customer web-session claiming happens on the
     * actual HTTP request session id (not a pre-request id that diverges under the test kernel).
     *
     * @param  array<string, mixed>  $ctx
     */
    function partloadActAsBranch(array $ctx, User $actor): void
    {
        accountingActAs($ctx, $actor);
    }
}
