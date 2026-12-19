<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\QuickBilty\Enums\PartloadQuickPath;
use App\Domains\Consignment\Support\FreightRateTypeCatalog;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadMainChallan;
use App\Models\Party;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Weight\OperationalWeight;
use Illuminate\Support\Collection;

/**
 * OwnFleet-style dense detail dashboard: label/value grids, amount tables,
 * invoice TOTAL/PAID/BALANCE cards, and a SUMMARY strip with concrete values.
 */
final class QuickBiltyDetailDashboardBuilder
{
    public function __construct(
        private readonly FtlInvoiceCalculator $ftlCalculator = new FtlInvoiceCalculator,
        private readonly LorryHireCalculationService $hireCalculator = new LorryHireCalculationService,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly PartloadQuickPathResolver $partloadPathResolver = new PartloadQuickPathResolver,
        private readonly TripExpenseService $tripExpenseService = new TripExpenseService,
    ) {}

    /**
     * @return array{
     *     sections: list<array<string, mixed>>,
     *     summary_strip: array{items: list<array{key: string, label: string, amount: string|null, tone: string, hint: string|null}>}
     * }
     */
    public function build(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
    ): array {
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $context = $lr->workflow_context instanceof LrWorkflowContext
            ? $lr->workflow_context
            : LrWorkflowContext::from((string) $lr->workflow_context);

        $lineAmounts = $this->ftlCalculator->lineAmounts([$lr]);
        $line = $lineAmounts[(string) $lr->id] ?? [
            'freight_amount' => (string) ($lr->freight_total ?? '0.00'),
            'charges_amount' => (string) ($lr->additional_charges_total ?? '0.00'),
            'shortage_damage_amount' => '0.00',
            'line_total' => (string) ($lr->freight_total ?? '0.00'),
        ];

        $sections = [];
        $sections[] = $this->biltyInfoSection($actor, $company, $branch, $lr, $line, $maySeeFreight, $context);

        // OwnFleet: prefer stop-wise create details (OwnFleet Quick Search style).
        // Fall back to flat goods / e-way tables when the trip has no stop payload yet.
        $ownFleetStopSection = null;
        if ($context === LrWorkflowContext::OwnFleet
            && $this->allows($actor, $company, $branch, PermissionCodes::TRIP_VIEW)) {
            $trip = $lr->linkedTrip ?? $lr->trip;
            if ($trip instanceof Trip) {
                $ownFleetStopSection = $this->ownFleetStopsSection(
                    $trip,
                    $lr,
                    $maySeeFreight,
                    $this->allows($actor, $company, $branch, PermissionCodes::PLATFORM_VIEW),
                );
                if ($ownFleetStopSection !== null) {
                    $sections[] = $ownFleetStopSection;
                }
                $sections[] = $this->expensesTable($trip, $maySeeFreight);
                $performance = $this->performanceSection($trip, $maySeeFreight);
                if ($performance !== null) {
                    $sections[] = $performance;
                }
            }
        }

        if ($ownFleetStopSection === null) {
            $sections[] = $this->goodsTableSection($lr, $maySeeFreight, $context);
            $sections[] = $this->ewayBillsSection($lr);
        }

        if ($context === LrWorkflowContext::Broker
            && $this->allows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW)
            && $lr->lorryHire !== null) {
            $sections[] = $this->hireInfoSection(
                $lr,
                $maySeeFreight,
                $this->allows($actor, $company, $branch, PermissionCodes::PLATFORM_VIEW),
            );

            if ($this->allows($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_VIEW)) {
                $sections[] = $this->vouchersTable($lr, $maySeeFreight);
            }

            if ($this->allows($actor, $company, $branch, PermissionCodes::BROKER_DELIVERY_VIEW)) {
                array_push($sections, ...$this->deliverySections($actor, $company, $branch, $lr));
            }
        }

        if ($context === LrWorkflowContext::Partload) {
            $partloadSections = $this->partloadSections($actor, $company, $branch, $lr, $maySeeFreight);
            array_push($sections, ...$partloadSections);
        }

        // Invoice totals already appear in the summary strip and connected records —
        // skip a redundant invoice cards section at the end of the dashboard.

        return [
            'sections' => array_values(array_filter($sections)),
            'summary_strip' => [
                'items' => $this->summaryStripItems(
                    $actor,
                    $company,
                    $branch,
                    $lr,
                    $context,
                    $line,
                    $maySeeFreight,
                ),
            ],
        ];
    }

    /**
     * @param  array{freight_amount: string, charges_amount: string, shortage_damage_amount: string, line_total: string}  $line
     * @return array<string, mixed>
     */
    private function biltyInfoSection(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
        array $line,
        bool $maySeeFreight,
        LrWorkflowContext $context,
    ): array {
        $status = $lr->status instanceof LrStatus
            ? $lr->status
            : LrStatus::tryFrom((string) $lr->status);
        $statusLabel = $status === null
            ? (string) $lr->status
            : ($context === LrWorkflowContext::Partload ? $status->partloadLabel() : $status->label());

        $term = $lr->freight_payment_term instanceof PartloadFreightPaymentTerm
            ? $lr->freight_payment_term
            : PartloadFreightPaymentTerm::tryFrom((string) ($lr->freight_payment_term ?? ''));
        $mayOpenMasters = $this->allows($actor, $company, $branch, PermissionCodes::PLATFORM_VIEW);
        $trip = $lr->linkedTrip ?? $lr->trip;
        $vehicle = $lr->vehicle
            ?? $lr->lorryHire?->vehicle
            ?? $trip?->vehicle
            ?? $this->partloadVehicle($lr);
        $driver = $lr->driver
            ?? $trip?->primaryDriver
            ?? $trip?->driver
            ?? $this->partloadDriver($lr);

        $fields = [
            $this->field('Bilty No.', (string) $lr->lr_number, format: 'badge'),
            $this->field('GR Date', $lr->lr_date?->toDateString()),
            $this->field('Business model', match ($context) {
                LrWorkflowContext::OwnFleet => 'OwnFleet',
                LrWorkflowContext::Broker => 'Broker',
                LrWorkflowContext::Partload => 'Partload',
            }),
            $this->field('Status', $statusLabel, format: 'status'),
            $this->partyField('Billing customer', $lr->billingCustomer, $mayOpenMasters),
            $this->partyField('Consignor', $lr->consignor, $mayOpenMasters),
            $this->partyField('Consignee', $lr->consignee, $mayOpenMasters),
            $this->field(
                'Route',
                trim(($lr->from_text ?: $lr->fromStation?->name ?? '—').' → '.($lr->to_text ?: $lr->toStation?->name ?? '—')),
            ),
            $this->vehicleField('Vehicle', $vehicle),
            $this->partyField('Driver', $driver, $mayOpenMasters),
            $this->moneyField('Customer freight', $line['freight_amount'], $maySeeFreight, tone: 'emphasis'),
            $this->moneyField('Additional charges', $line['charges_amount'], $maySeeFreight),
            $this->moneyField('Billable amount', $line['line_total'], $maySeeFreight, tone: 'emphasis'),
        ];

        if ($term !== null) {
            $fields[] = $this->field('Payment term', $term->label());
        }

        if ($lr->less_advance_received !== null && bccomp((string) $lr->less_advance_received, '0', 2) === 1) {
            $fields[] = $this->moneyField('Advance received', (string) $lr->less_advance_received, $maySeeFreight);
        }

        $linkBadge = null;
        $linkHref = null;
        $linkedPanel = null;
        $membership = $lr->linkedBiltyMembership;
        if ($context === LrWorkflowContext::Broker
            && $membership?->group !== null
            && $this->allows($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_VIEW)) {
            $group = $membership->group;
            $members = $group->relationLoaded('members')
                ? $group->members
                : $group->members()->with([
                    'lorryHire',
                    'lorryReceipt.billingCustomer',
                    'lorryReceipt.fromStation',
                    'lorryReceipt.toStation',
                    'lorryReceipt.lorryHire',
                ])->get();
            $linkedCount = $members->count();
            $linkBadge = [
                'label' => 'Linked',
                'count' => $linkedCount,
            ];
            $linkHref = route('branch.broker.linked-bilties.show', [$group], absolute: false);
            $mayViewHire = $this->allows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW);

            $memberRows = [];
            foreach ($members as $member) {
                $memberLr = $member->lorryReceipt;
                if ($memberLr === null || (string) $memberLr->id === (string) $lr->id) {
                    // Current bilty is already fully shown in bilty information above.
                    continue;
                }
                $memberStatus = $memberLr->status instanceof LrStatus
                    ? $memberLr->status
                    : LrStatus::tryFrom((string) ($memberLr->status ?? ''));
                $hire = $member->lorryHire ?? $memberLr->lorryHire;
                $memberRows[] = [
                    'id' => (string) $memberLr->id,
                    'lr_number' => (string) $memberLr->lr_number,
                    'status' => $memberStatus?->label() ?? (string) ($memberLr->status ?? '—'),
                    'customer' => $memberLr->billingCustomer?->name,
                    'route' => trim(
                        ($memberLr->from_text ?: $memberLr->fromStation?->name ?? '—')
                        .' → '
                        .($memberLr->to_text ?: $memberLr->toStation?->name ?? '—'),
                    ),
                    'hire_number' => $hire !== null ? (string) ($hire->hire_number ?? $hire->id) : null,
                    'hire_url' => $hire !== null && $mayViewHire
                        ? route('branch.broker.lorry-hires.show', [$hire], absolute: false)
                        : null,
                    'show_url' => route('branch.quick-bilty-search.show', [$memberLr], absolute: false),
                ];
            }

            $linkedPanel = [
                'title' => 'Linked bilties',
                'group_number' => (string) ($group->group_number ?? $group->id),
                'status' => filled($group->status)
                    ? str_replace('_', ' ', (string) $group->status)
                    : 'Open',
                'members' => $memberRows,
            ];
        }

        return [
            'key' => 'bilty',
            'title' => 'Bilty information',
            'type' => 'info_grid',
            'link_badge' => $linkBadge,
            'link_href' => $linkHref,
            'linked_panel' => $linkedPanel,
            'action' => [
                'label' => 'View',
                'href' => $context === LrWorkflowContext::Partload
                    ? route('branch.partload.bilties.show', [$lr], absolute: false)
                    : route('branch.lorry-receipts.show', [$lr], absolute: false),
                'print_href' => $context === LrWorkflowContext::Partload
                    ? route('branch.partload.bilties.print', [$lr], absolute: false)
                    : route('branch.lorry-receipts.print', [$lr], absolute: false),
            ],
            'fields' => $fields,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function goodsTableSection(
        LorryReceipt $lr,
        bool $maySeeFreight,
        LrWorkflowContext $context,
    ): array {
        $weightUnit = $context === LrWorkflowContext::Partload ? 'KG' : 'MT';
        $weightLabel = 'Actual wt / Charged wt ('.$weightUnit.')';
        $rows = [];
        if ($lr->relationLoaded('goodsRows')) {
            foreach ($lr->goodsRows as $row) {
                $rateType = $row->freight_rate_type instanceof FreightRateType
                    ? $row->freight_rate_type
                    : FreightRateType::tryFrom((string) ($row->freight_rate_type ?? ''));

                $rows[] = [
                    'description' => (string) ($row->goods_description ?: '—'),
                    'packages' => $row->package_count !== null ? (string) $row->package_count : '—',
                    'weight' => $this->formatActualChargedWeight(
                        $row->actual_weight !== null ? (string) $row->actual_weight : null,
                        $row->charged_weight !== null ? (string) $row->charged_weight : null,
                        $context,
                    ),
                    'rate' => $this->formatFreightRate(
                        $row->freight_rate !== null ? (string) $row->freight_rate : null,
                        $rateType,
                        $maySeeFreight,
                    ),
                    'freight' => $this->money($row->freight_amount !== null ? (string) $row->freight_amount : null, $maySeeFreight),
                ];
            }
        }

        return [
            'key' => 'goods',
            'title' => 'Goods',
            'type' => 'table',
            'columns' => [
                ['key' => 'description', 'label' => 'Description', 'align' => 'left'],
                ['key' => 'packages', 'label' => 'Packages', 'align' => 'right'],
                ['key' => 'weight', 'label' => $weightLabel, 'align' => 'right', 'nowrap' => true],
                ['key' => 'rate', 'label' => 'Rate', 'align' => 'right'],
                ['key' => 'freight', 'label' => 'Freight', 'align' => 'right'],
            ],
            'rows' => $rows,
            'empty_text' => 'No goods rows on this bilty.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ewayBillsSection(LorryReceipt $lr): array
    {
        $rows = [];
        if ($lr->relationLoaded('ewayBills')) {
            foreach ($lr->ewayBills as $bill) {
                $rows[] = [
                    'number' => (string) ($bill->ewb_number ?: '—'),
                    'issued' => $bill->ewb_date?->toDateString() ?? '—',
                    'valid_until' => $bill->valid_until?->toDateString() ?? '—',
                ];
            }
        }

        return [
            'key' => 'eway_bills',
            'title' => 'E-way bills',
            'type' => 'table',
            'columns' => [
                ['key' => 'number', 'label' => 'EWB number', 'align' => 'left'],
                ['key' => 'issued', 'label' => 'Issued', 'align' => 'left'],
                ['key' => 'valid_until', 'label' => 'Valid until', 'align' => 'left'],
            ],
            'rows' => $rows,
            'empty_text' => 'No e-way bills recorded for this bilty.',
        ];
    }

    /**
     * OwnFleet Quick Search-style stop cards with create-time bilty fields.
     *
     * @return array<string, mixed>|null
     */
    private function ownFleetStopsSection(
        Trip $trip,
        LorryReceipt $lr,
        bool $maySeeFreight,
        bool $mayOpenMasters,
    ): ?array {
        $tripType = (string) ($trip->trip_type ?? '');
        $isMultiPoint = $tripType === 'multi_point'
            && $trip->relationLoaded('pickups')
            && $trip->pickups->isNotEmpty();

        if ($isMultiPoint) {
            $stops = $this->multiPointStopCards($trip, $lr, $maySeeFreight, $mayOpenMasters);
            if ($stops === []) {
                return null;
            }

            return [
                'key' => 'route_stops',
                'title' => 'Pickups & drops',
                'type' => 'stop_cards',
                'badge' => 'Multi way',
                'badge_tone' => 'amber',
                'route_preview' => $this->multiPointRoutePreview($trip),
                'stops' => $stops,
                'empty_text' => 'No pickups recorded for these bilties.',
            ];
        }

        if (! $trip->relationLoaded('routeLegs') || $trip->routeLegs->isEmpty()) {
            return null;
        }

        $capacityMt = $trip->vehicle?->capacity_mt !== null
            ? (string) $trip->vehicle->capacity_mt
            : null;
        $stops = [];
        $stations = [];

        foreach ($trip->routeLegs as $index => $stop) {
            $from = (string) ($stop->fromStation?->name ?? '—');
            $to = (string) ($stop->toStation?->name ?? '—');
            $stations[] = $from;
            $stations[] = $to;

            $legLr = $stop->lorryReceipt;
            $highlighted = $legLr !== null
                ? (string) $legLr->id === (string) $lr->id
                : (! $stop->is_empty_leg && $trip->lorry_receipt_id !== null
                    && (string) $trip->lorry_receipt_id === (string) $lr->id);
            $billingCustomer = $legLr?->billingCustomer
                ?? ((! $stop->is_empty_leg) ? $lr->billingCustomer : null);
            $freightAmount = (string) ($stop->freight_amount ?? '0.00');
            $advanceSource = $legLr ?? ($highlighted ? $lr : null);
            $advance = $advanceSource?->less_advance_received !== null
                ? (string) $advanceSource->less_advance_received
                : null;
            $balance = $advance !== null
                ? bcsub($freightAmount, $advance, 2)
                : null;
            $load = $this->legLoadMeta(
                $stop->actual_weight !== null ? (string) $stop->actual_weight : null,
                $capacityMt,
                (bool) $stop->is_empty_leg,
            );
            $rateType = $stop->freight_rate_type instanceof FreightRateType
                ? $stop->freight_rate_type
                : FreightRateType::tryFrom((string) ($stop->freight_rate_type ?? ''));
            $goodsLabel = filled($stop->goods_description)
                ? (string) $stop->goods_description
                : ($stop->goodsType?->name);

            $fields = [
                $this->partyField('Customer', $billingCustomer, $mayOpenMasters),
                $this->partyField('Consignor (From)', $stop->consignor, $mayOpenMasters),
                $this->partyField('Consignee (To)', $stop->consignee, $mayOpenMasters),
                $this->field('Pickup date', $stop->pickup_date?->toDateString()),
                $this->field('Goods type', $goodsLabel),
                $this->moneyField('Goods value', $stop->goods_value !== null ? (string) $stop->goods_value : null, $maySeeFreight),
                $this->field('No. of units', $stop->package_count !== null ? (string) $stop->package_count : null),
                $this->field(
                    'Actual wt / Charged wt (MT)',
                    $this->formatActualChargedWeight(
                        $stop->actual_weight !== null ? (string) $stop->actual_weight : null,
                        $stop->charged_weight !== null ? (string) $stop->charged_weight : null,
                        LrWorkflowContext::OwnFleet,
                    ),
                ),
                $this->field(
                    'Rate',
                    $stop->is_empty_leg
                        ? '—'
                        : $this->formatFreightRate(
                            $stop->freight_rate !== null ? (string) $stop->freight_rate : null,
                            $rateType,
                            $maySeeFreight,
                        ),
                ),
                $this->moneyField('Freight', $freightAmount, $maySeeFreight, tone: 'emphasis'),
                $this->field(
                    'Advance / Balance',
                    collect([
                        'Adv: '.($advance !== null ? ($this->money($advance, $maySeeFreight) ?? '—') : '—'),
                        'Bal: '.($balance !== null ? ($this->money($balance, $maySeeFreight) ?? '—') : '—'),
                    ])->implode(' · '),
                ),
                $this->field('Package type', $stop->packageType?->name),
            ];

            $meta = [
                ['label' => 'E-Way Bill', 'value' => filled($stop->ewaybill_no) ? (string) $stop->ewaybill_no : '—'],
                ['label' => 'Expiry', 'value' => $stop->ewaybill_expiry?->toDateString() ?? '—'],
                [
                    'label' => 'KM/LTR',
                    'value' => $stop->expected_mileage_km_per_liter !== null
                        ? rtrim(rtrim(number_format((float) $stop->expected_mileage_km_per_liter, 2, '.', ''), '0'), '.')
                        : '—',
                ],
                [
                    'label' => 'Distance',
                    'value' => $stop->distance_km !== null
                        ? rtrim(rtrim(number_format((float) $stop->distance_km, 1, '.', ''), '0'), '.').' KM'
                        : '—',
                ],
            ];

            $stops[] = [
                'key' => (string) ($stop->id ?? 'leg-'.$index),
                'code' => 'Stop '.($stop->sequence_no ?? ($index + 1)),
                'route' => $from.' → '.$to,
                'highlighted' => $highlighted,
                'load_label' => $load['label'],
                'load_tone' => $load['tone'],
                'freight' => $stop->is_empty_leg || bccomp($freightAmount, '0', 2) !== 1
                    ? null
                    : $this->money($freightAmount, $maySeeFreight),
                'flags' => array_values(array_filter([
                    $stop->is_return_leg ? 'Return' : null,
                    $stop->is_empty_leg ? 'Empty' : null,
                ])),
                'fields' => $fields,
                'meta' => $meta,
                'children' => [],
            ];
        }

        $routeBadge = match ($tripType) {
            'round_trip' => 'Round way',
            default => 'One way',
        };

        return [
            'key' => 'route_stops',
            'title' => 'Route stops',
            'type' => 'stop_cards',
            'badge' => $routeBadge,
            'badge_tone' => 'amber',
            'route_preview' => collect($stations)->filter(fn ($name) => $name !== '—')->unique()->values()->implode(' → ') ?: null,
            'stops' => $stops,
            'empty_text' => 'No route stops recorded.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function multiPointStopCards(
        Trip $trip,
        LorryReceipt $lr,
        bool $maySeeFreight,
        bool $mayOpenMasters,
    ): array {
        $stops = [];

        foreach ($trip->pickups as $pIndex => $pickup) {
            $allocations = $pickup->relationLoaded('allocations')
                ? $pickup->allocations
                : collect();
            $weightKg = $pickup->weight !== null ? (string) $pickup->weight : null;
            $goodsLabel = filled($pickup->goods_description)
                ? (string) $pickup->goods_description
                : ($pickup->goodsType?->name);

            $children = [];
            foreach ($allocations as $aIndex => $alloc) {
                $drop = $alloc->drop;
                $allocLr = $alloc->lorryReceipt;
                $rateType = FreightRateType::tryFrom((string) ($alloc->freight_rate_type ?? ''));
                $freightAmount = (string) ($alloc->freight ?? '0.00');
                $allocGoods = filled($alloc->goods_description)
                    ? (string) $alloc->goods_description
                    : ($alloc->goodsType?->name ?: $goodsLabel);
                $highlighted = $allocLr !== null && (string) $allocLr->id === (string) $lr->id;
                $advance = $allocLr?->less_advance_received !== null
                    ? (string) $allocLr->less_advance_received
                    : null;
                $balance = $advance !== null ? bcsub($freightAmount, $advance, 2) : null;

                $children[] = [
                    'key' => (string) ($alloc->id ?? 'drop-'.$pIndex.'-'.$aIndex),
                    'code' => (string) ($alloc->drop_code ?: ($drop?->drop_code ?: 'Drop '.($aIndex + 1))),
                    'route' => '→ '.((string) ($drop?->station?->name ?? '—')),
                    'highlighted' => $highlighted,
                    'load_label' => null,
                    'load_tone' => null,
                    'freight' => bccomp($freightAmount, '0', 2) === 1
                        ? $this->money($freightAmount, $maySeeFreight)
                        : null,
                    'flags' => [],
                    'fields' => [
                        $this->partyField('Customer', $allocLr?->billingCustomer ?? $lr->billingCustomer, $mayOpenMasters),
                        $this->partyField('Consignee (To)', $drop?->consignee, $mayOpenMasters),
                        $this->field('Goods type', $allocGoods),
                        $this->moneyField('Goods value', $alloc->goods_value !== null ? (string) $alloc->goods_value : null, $maySeeFreight),
                        $this->field('No. of units', $alloc->package_count !== null ? (string) $alloc->package_count : null),
                        $this->field(
                            'Actual wt / Charged wt (MT)',
                            $this->formatActualChargedWeight(
                                $alloc->allocation_weight !== null ? (string) $alloc->allocation_weight : null,
                                $alloc->charged_weight !== null ? (string) $alloc->charged_weight : null,
                                LrWorkflowContext::OwnFleet,
                            ),
                        ),
                        $this->field(
                            'Rate',
                            $this->formatFreightRate(
                                $alloc->rate !== null ? (string) $alloc->rate : null,
                                $rateType,
                                $maySeeFreight,
                            ),
                        ),
                        $this->moneyField('Freight', $freightAmount, $maySeeFreight, tone: 'emphasis'),
                        $this->field(
                            'Advance / Balance',
                            collect([
                                'Adv: '.($advance !== null ? ($this->money($advance, $maySeeFreight) ?? '—') : '—'),
                                'Bal: '.($balance !== null ? ($this->money($balance, $maySeeFreight) ?? '—') : '—'),
                            ])->implode(' · '),
                        ),
                        $this->field('Package type', $alloc->packageType?->name),
                    ],
                    'meta' => [
                        ['label' => 'E-Way Bill', 'value' => filled($alloc->ewb_number) ? (string) $alloc->ewb_number : '—'],
                        ['label' => 'Expiry', 'value' => $alloc->ewb_expiry?->toDateString() ?? '—'],
                        [
                            'label' => 'Distance',
                            'value' => $alloc->distance !== null
                                ? rtrim(rtrim(number_format((float) $alloc->distance, 1, '.', ''), '0'), '.').' KM'
                                : '—',
                        ],
                    ],
                    'children' => [],
                ];
            }

            $stops[] = [
                'key' => (string) ($pickup->id ?? 'pickup-'.$pIndex),
                'code' => (string) ($pickup->pickup_code ?: 'P'.($pIndex + 1)),
                'route' => (string) ($pickup->station?->name ?? '—'),
                'highlighted' => false,
                'load_label' => null,
                'load_tone' => null,
                'freight' => null,
                'flags' => [],
                'fields' => [
                    $this->partyField('Consignor', $pickup->consignor, $mayOpenMasters),
                    $this->field('Pickup date', $pickup->pickup_date?->toDateString()),
                    $this->field('Goods type', $goodsLabel),
                    $this->field(
                        'Weight (MT)',
                        $this->formatOperationalWeight($weightKg, LrWorkflowContext::OwnFleet),
                    ),
                ],
                'meta' => [],
                'children' => $children,
            ];
        }

        return $stops;
    }

    private function multiPointRoutePreview(Trip $trip): ?string
    {
        $names = [];
        foreach ($trip->pickups as $pickup) {
            if (filled($pickup->station?->name)) {
                $names[] = (string) $pickup->station->name;
            }
            if ($pickup->relationLoaded('allocations')) {
                foreach ($pickup->allocations as $alloc) {
                    $dropName = $alloc->drop?->station?->name;
                    if (filled($dropName)) {
                        $names[] = (string) $dropName;
                    }
                }
            }
        }

        return $names === [] ? null : collect($names)->unique()->values()->implode(' → ');
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function legLoadMeta(?string $weightKg, ?string $capacityMt, bool $isEmpty): array
    {
        if ($isEmpty) {
            return ['label' => 'Empty', 'tone' => 'muted'];
        }

        $mt = OperationalWeight::optionalKgToMt($weightKg);
        if ($mt === null || bccomp($mt, '0', 3) !== 1) {
            return ['label' => 'Empty', 'tone' => 'muted'];
        }

        if ($capacityMt === null || bccomp($capacityMt, '0', 3) !== 1) {
            return ['label' => 'Loaded', 'tone' => 'info'];
        }

        $ratio = bcdiv($mt, $capacityMt, 4);
        if (bccomp($ratio, '1.0000', 4) === 1) {
            return ['label' => 'Overload', 'tone' => 'danger'];
        }
        if (bccomp($ratio, '0.8500', 4) >= 0) {
            return ['label' => 'Full Load', 'tone' => 'success'];
        }

        return ['label' => 'Partial Load', 'tone' => 'info'];
    }

    /**
     * @return array<string, mixed>
     */
    private function expensesTable(Trip $trip, bool $maySeeFreight): array
    {
        $rows = [];
        $total = '0.00';
        if ($trip->relationLoaded('expenses')) {
            foreach ($trip->expenses as $expense) {
                $detail = '—';
                if ($expense->is_diesel) {
                    $litres = $expense->diesel_litres !== null ? rtrim(rtrim((string) $expense->diesel_litres, '0'), '.') : null;
                    $rate = $expense->diesel_rate_per_litre !== null ? (string) $expense->diesel_rate_per_litre : null;
                    $parts = array_filter([
                        $litres !== null ? $litres.' Ltr' : null,
                        $rate !== null ? '@ '.$this->money($rate, $maySeeFreight) : null,
                        $expense->diesel_odometer !== null ? '('.(string) $expense->diesel_odometer.' km)' : null,
                    ]);
                    $detail = $parts !== [] ? implode(' ', $parts) : 'Diesel';
                } elseif (filled($expense->remarks)) {
                    $detail = (string) $expense->remarks;
                }

                $amount = (string) ($expense->amount ?? '0.00');
                $total = bcadd($total, $amount, 2);
                $rows[] = [
                    'date' => $expense->expense_date?->toDateString() ?? '—',
                    'category' => (string) ($expense->category?->name ?? ($expense->is_diesel ? 'Diesel' : 'Expense')),
                    'detail' => $detail,
                    'amount' => $this->money($amount, $maySeeFreight),
                ];
            }
        }

        return [
            'key' => 'expenses',
            'title' => 'Expenses',
            'type' => 'table',
            'action' => [
                'label' => 'View',
                'href' => route('branch.trips.expenses', [$trip], absolute: false),
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'align' => 'left'],
                ['key' => 'category', 'label' => 'Type', 'align' => 'left'],
                ['key' => 'detail', 'label' => 'Details', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Amount', 'align' => 'right'],
            ],
            'rows' => $rows,
            'footer' => $rows !== [] ? [
                'label' => 'Total expenses',
                'value' => $this->money($total, $maySeeFreight),
            ] : null,
            'empty_text' => 'No expenses recorded for this bilty.',
        ];
    }

    /**
     * Expected vs actual performance (diesel / distance) — omits freight/profit already in summary.
     *
     * @return array<string, mixed>|null
     */
    private function performanceSection(Trip $trip, bool $maySeeFreight): ?array
    {
        $summary = $this->tripExpenseService->profitSummary($trip);
        if (! ($summary['diesel_expected_vs_actual_available'] ?? false)
            && ($summary['expected_distance'] === null)
            && ($summary['trip_distance'] === null)
            && ($summary['planned_driver_advance'] === null)) {
            return null;
        }

        $fields = [
            $this->field(
                'Distance (expected / actual)',
                $this->pairOrDash(
                    $summary['expected_distance'] !== null ? rtrim(rtrim((string) $summary['expected_distance'], '0'), '.').' KM' : null,
                    $summary['trip_distance'] !== null ? rtrim(rtrim((string) $summary['trip_distance'], '0'), '.').' KM' : null,
                ),
            ),
            $this->field(
                'Diesel L (planned / actual)',
                $this->pairOrDash(
                    $summary['planned_diesel_litres'] !== null ? rtrim(rtrim((string) $summary['planned_diesel_litres'], '0'), '.').' L' : null,
                    $summary['diesel_litres_total'] !== null ? rtrim(rtrim((string) $summary['diesel_litres_total'], '0'), '.').' L' : null,
                ),
            ),
            $this->moneyField('Diesel cost (actual)', $summary['diesel_cost'] ?? null, $maySeeFreight),
            $this->field(
                'Mileage (planned / actual)',
                $this->pairOrDash(
                    $summary['planned_mileage_km_per_liter'] !== null
                        ? rtrim(rtrim((string) $summary['planned_mileage_km_per_liter'], '0'), '.').' km/L'
                        : null,
                    $summary['trip_mileage'] !== null
                        ? rtrim(rtrim((string) $summary['trip_mileage'], '0'), '.').' km/L'
                        : null,
                ),
            ),
            $this->moneyField('Driver advance (planned)', $summary['planned_driver_advance'] ?? null, $maySeeFreight),
        ];

        $fields = array_values(array_filter(
            $fields,
            static fn (array $field): bool => filled($field['value'] ?? null) && ($field['value'] ?? null) !== '—',
        ));

        if ($fields === []) {
            return null;
        }

        return [
            'key' => 'performance',
            'title' => 'Expected vs actual',
            'type' => 'info_grid',
            'fields' => $fields,
        ];
    }

    private function pairOrDash(?string $left, ?string $right): string
    {
        if ($left === null && $right === null) {
            return '—';
        }

        return ($left ?? '—').' / '.($right ?? '—');
    }

    /**
     * @return array<string, mixed>
     */
    private function hireInfoSection(
        LorryReceipt $lr,
        bool $maySeeFreight,
        bool $mayOpenMasters,
    ): array {
        $hire = $lr->lorryHire;
        $hire->loadMissing(['adjustments', 'customAmounts', 'vouchers', 'bookBalanceEntries']);
        $summary = $this->hireCalculator->summarize($hire);

        $fields = [
            $this->field('Hire / memo', (string) ($hire->hire_number ?? $hire->id)),
            $this->field('Status', (string) ($hire->status?->value ?? $hire->status)),
            $this->partyField('Transporter', $hire->transporter, $mayOpenMasters),
            $this->vehicleField('Vehicle', $hire->vehicle),
            $this->moneyField('Freight total', $summary['freight_total'], $maySeeFreight, tone: 'emphasis'),
        ];

        foreach ($this->hireAdditionalChargeFields($hire, $maySeeFreight) as $chargeField) {
            $fields[] = $chargeField;
        }

        $fields[] = $this->moneyField('TDS', $summary['tds_amount'], $maySeeFreight);
        $fields[] = $this->moneyField('Net payable', $summary['net_payable'], $maySeeFreight, tone: 'emphasis');
        $fields[] = $this->moneyField('Paid / reserved', $summary['active_voucher_amount'], $maySeeFreight);
        $fields[] = $this->moneyField('Balance due', $summary['balance_due'], $maySeeFreight, tone: 'warning');

        return [
            'key' => 'hire',
            'title' => 'Lorry hire',
            'type' => 'info_grid',
            'action' => [
                'label' => 'View',
                'href' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                'print_href' => route('branch.broker.lorry-hires.print', [$hire], absolute: false),
            ],
            'fields' => $fields,
        ];
    }

    /**
     * Broker "Additional Charges" group: custom amounts + detention/deviation/etc.
     *
     * @return list<array{label: string, value: string|null, sub: string|null, tone: string|null, format: string|null}>
     */
    private function hireAdditionalChargeFields(LorryHire $hire, bool $maySeeFreight): array
    {
        $fields = [];

        $customTotal = $this->hireCalculator->customAmountsTotal($hire->customAmounts);
        if (bccomp($customTotal, '0', 2) !== 0) {
            $fields[] = $this->moneyField('Custom amounts', $customTotal, $maySeeFreight);
        }

        $labels = [
            BrokerAdjustmentType::Detention->value => 'Detention',
            BrokerAdjustmentType::Deviation->value => 'Deviation',
            BrokerAdjustmentType::MiscExpense->value => 'Misc. expense',
            BrokerAdjustmentType::Shortage->value => 'Shortage',
            BrokerAdjustmentType::Damage->value => 'Damage',
        ];

        foreach ($hire->adjustments as $adjustment) {
            $type = $adjustment->type instanceof BrokerAdjustmentType
                ? $adjustment->type
                : BrokerAdjustmentType::tryFrom((string) $adjustment->type);

            if ($type === null) {
                continue;
            }

            if ($type === BrokerAdjustmentType::UnloadingWeight) {
                $weight = $adjustment->new_weight;
                if ($weight !== null && $weight !== '') {
                    $fields[] = $this->field('Unloading weight', (string) $weight.' MT');
                }

                continue;
            }

            $amount = $adjustment->amount !== null ? (string) $adjustment->amount : null;
            if ($amount === null || bccomp($amount, '0', 2) === 0) {
                continue;
            }

            $fields[] = $this->moneyField(
                $labels[$type->value] ?? ucfirst(str_replace('_', ' ', $type->value)),
                $amount,
                $maySeeFreight,
            );
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function vouchersTable(LorryReceipt $lr, bool $maySeeFreight): array
    {
        $rows = [];
        $hire = $lr->lorryHire;
        if ($hire !== null && $hire->relationLoaded('vouchers')) {
            foreach ($hire->vouchers as $voucher) {
                if ($voucher->deleted_at !== null) {
                    continue;
                }
                $status = $voucher->status instanceof VoucherStatus
                    ? $voucher->status
                    : VoucherStatus::tryFrom((string) ($voucher->status ?? ''));
                $mode = $voucher->payment_mode instanceof VoucherPaymentMode
                    ? $voucher->payment_mode->label()
                    : (string) ($voucher->payment_mode?->value ?? $voucher->payment_mode ?? '—');

                $rows[] = [
                    'number' => (string) ($voucher->voucher_number ?? '—'),
                    'date' => $voucher->voucher_date?->toDateString() ?? '—',
                    'mode' => $mode !== '' ? $mode : '—',
                    'status' => $status?->label() ?? (string) ($voucher->status?->value ?? $voucher->status ?? '—'),
                    'amount' => $this->money($voucher->amount !== null ? (string) $voucher->amount : null, $maySeeFreight),
                    'show_url' => route('branch.broker.vouchers.show', [$voucher], absolute: false),
                ];
            }
        }

        return [
            'key' => 'vouchers',
            'title' => 'Transporter vouchers',
            'type' => 'table',
            'columns' => [
                ['key' => 'number', 'label' => 'Voucher', 'align' => 'left'],
                ['key' => 'date', 'label' => 'Date', 'align' => 'left'],
                ['key' => 'mode', 'label' => 'Mode', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left', 'format' => 'status'],
                ['key' => 'amount', 'label' => 'Amount', 'align' => 'right'],
                ['key' => 'actions', 'label' => '', 'align' => 'right', 'format' => 'action'],
            ],
            'rows' => $rows,
            'empty_text' => 'No vouchers recorded.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deliverySections(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
    ): array {
        $delivery = $lr->delivery;
        $status = $delivery?->status instanceof BrokerDeliveryStatus
            ? $delivery->status
            : BrokerDeliveryStatus::tryFrom((string) ($delivery?->status ?? ''));
        $statusLabel = $status === null
            ? 'Pending'
            : str_replace('_', ' ', ucfirst($status->value));
        $hireUrl = $lr->lorryHire !== null
            && $this->allows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW)
            ? route('branch.broker.lorry-hires.show', [$lr->lorryHire], absolute: false)
            : null;
        $action = $hireUrl !== null
            ? ['label' => 'View', 'href' => $hireUrl]
            : null;

        return [
            [
                'key' => 'memo',
                'title' => 'Memo details',
                'type' => 'info_grid',
                'action' => $action,
                'fields' => [
                    $this->field('Memo no.', $delivery?->memo_number !== null ? (string) $delivery->memo_number : null),
                    $this->field('Memo date', $delivery?->memo_date?->toDateString()),
                    $this->field('Status', $statusLabel, format: 'status'),
                ],
            ],
            [
                'key' => 'delivery',
                'title' => 'Delivery & POD details',
                'type' => 'info_grid',
                'action' => $action,
                'fields' => [
                    $this->field('Delivery date', $delivery?->delivery_date?->toDateString()),
                    $this->field('POD no.', $delivery?->pod_number !== null ? (string) $delivery->pod_number : null),
                    $this->field('Remarks', $delivery?->remarks),
                    $this->field('Status', $statusLabel, format: 'status'),
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function partloadSections(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
        bool $maySeeFreight,
    ): array {
        $analysis = $this->partloadPathResolver->analyze($lr);
        $path = $analysis['path'];
        $sections = [];

        // Challan and Main challan — separate sections on challan paths.
        if ($path->usesChallan()
            && $this->allows($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW)) {
            $challanRows = [];
            $mainRows = [];
            $seenChallans = [];
            $seenMains = [];
            foreach ($lr->relationLoaded('partloadChallanLines') ? $lr->partloadChallanLines : [] as $line) {
                $challan = $line->challan;
                if (! $challan instanceof PartloadChallan || isset($seenChallans[$challan->id])) {
                    continue;
                }
                $challanStatus = $challan->status instanceof PartloadChallanStatus
                    ? $challan->status
                    : PartloadChallanStatus::tryFrom((string) $challan->status);
                if ($challanStatus === PartloadChallanStatus::Cancelled) {
                    continue;
                }
                $seenChallans[$challan->id] = true;
                $challanRows[] = [
                    'number' => (string) ($challan->challan_number ?? '—'),
                    'date' => $challan->challan_date?->toDateString() ?? '—',
                    'status' => $this->partloadChallanQuickStatus($challan, $challanStatus),
                    'truck' => (string) ($challan->vehicle?->registration_number ?? '—'),
                    'driver' => (string) ($challan->driver?->name ?? '—'),
                    'total_charges' => $this->money(
                        $challan->total_amount !== null ? (string) $challan->total_amount : null,
                        $maySeeFreight,
                    ),
                    'show_url' => route('branch.partload.challans.show', [$challan], absolute: false),
                    'print_url' => route('branch.partload.challans.print', [$challan], absolute: false),
                ];

                $main = $challan->mainChallan;
                if ($main instanceof PartloadMainChallan && ! isset($seenMains[$main->id])) {
                    $seenMains[$main->id] = true;
                    $mainRows[] = [
                        'number' => (string) ($main->main_challan_number ?? '—'),
                        'date' => $main->main_challan_date?->toDateString() ?? '—',
                        'status' => $this->partloadMainChallanQuickStatus($main),
                        'truck' => (string) ($main->vehicle?->registration_number ?? '—'),
                        'driver' => (string) ($main->driver?->name ?? '—'),
                        'total_charges' => $this->money(
                            $main->total_amount !== null ? (string) $main->total_amount : null,
                            $maySeeFreight,
                        ),
                        'show_url' => route('branch.partload.main-challans.show', [$main], absolute: false),
                        'print_url' => route('branch.partload.main-challans.print', [$main], absolute: false),
                    ];
                }
            }

            $movementColumns = [
                ['key' => 'date', 'label' => 'Date', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'align' => 'left', 'format' => 'status'],
                ['key' => 'truck', 'label' => 'Truck', 'align' => 'left'],
                ['key' => 'driver', 'label' => 'Driver', 'align' => 'left'],
                ['key' => 'total_charges', 'label' => 'Total charges', 'align' => 'right', 'format' => 'money'],
                ['key' => 'actions', 'label' => '', 'align' => 'right', 'format' => 'action'],
            ];
            $sections[] = [
                'key' => 'partload_challans',
                'title' => 'Challan',
                'type' => 'table',
                'columns' => array_merge(
                    [['key' => 'number', 'label' => 'Challan', 'align' => 'left']],
                    $movementColumns,
                ),
                'rows' => $challanRows,
                'empty_text' => 'No challan linked yet.',
            ];

            if ($mainRows !== []) {
                $sections[] = [
                    'key' => 'partload_main_challans',
                    'title' => 'Main challan',
                    'type' => 'table',
                    'columns' => array_merge(
                        [['key' => 'number', 'label' => 'Main challan', 'align' => 'left']],
                        $movementColumns,
                    ),
                    'rows' => $mainRows,
                    'empty_text' => 'No main challan linked yet.',
                ];
            }
        }

        $biltyChargeSection = $this->partloadBiltyAdditionalChargesSection($lr, $maySeeFreight);
        if ($biltyChargeSection !== null) {
            $sections[] = $biltyChargeSection;
        }

        // Inward — paths 3 and 4.
        if ($path->usesInward()
            && $this->allows($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_VIEW)) {
            $rows = [];
            foreach ($lr->relationLoaded('partloadInwardLines') ? $lr->partloadInwardLines : [] as $line) {
                $register = $line->inwardRegister;
                if ($register === null) {
                    continue;
                }
                $rows[] = [
                    'number' => (string) ($register->inward_number ?? '—'),
                    'status' => (string) ($line->disposition?->value ?? $line->disposition ?? $register->status ?? '—'),
                    'date' => $register->inward_date?->toDateString() ?? '—',
                    'show_url' => route('branch.partload.inwards.show', [$register], absolute: false),
                ];
            }
            $sections[] = [
                'key' => 'partload_inwards',
                'title' => $path === PartloadQuickPath::InwardForward
                    ? 'Inward (forward)'
                    : 'Inward (delivery)',
                'type' => 'table',
                'columns' => [
                    ['key' => 'number', 'label' => 'Inward', 'align' => 'left'],
                    ['key' => 'status', 'label' => 'Disposition', 'align' => 'left'],
                    ['key' => 'date', 'label' => 'Date', 'align' => 'left'],
                    ['key' => 'actions', 'label' => '', 'align' => 'right', 'format' => 'action'],
                ],
                'rows' => $rows,
                'empty_text' => 'No inward registers linked yet.',
            ];
        }

        // Delivery receipt — path 4 (always show on that path, even while pending).
        if ($path->usesDeliveryReceipt()
            && $this->allows($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_VIEW)) {
            $dr = $lr->partloadDeliveryReceipt;
            if ($dr !== null) {
                $sections[] = [
                    'key' => 'partload_dr',
                    'title' => 'Delivery receipt',
                    'type' => 'info_grid',
                    'action' => [
                        'label' => 'View',
                        'href' => route('branch.partload.delivery-receipts.show', [$dr], absolute: false),
                    ],
                    'fields' => [
                        $this->field('DR no.', (string) ($dr->dr_number ?? '—')),
                        $this->field('Status', (string) ($dr->status?->value ?? $dr->status ?? '—')),
                        $this->moneyField(
                            'Final amount',
                            $dr->final_amount !== null ? (string) $dr->final_amount : null,
                            $maySeeFreight,
                            tone: 'emphasis',
                        ),
                    ],
                ];
            } else {
                $sections[] = [
                    'key' => 'partload_dr',
                    'title' => 'Delivery receipt',
                    'type' => 'table',
                    'columns' => [
                        ['key' => 'number', 'label' => 'DR', 'align' => 'left'],
                    ],
                    'rows' => [],
                    'empty_text' => 'Pending delivery — no delivery receipt yet.',
                ];
            }
        }

        return $sections;
    }

    private function partloadChallanQuickStatus(PartloadChallan $challan, ?PartloadChallanStatus $status): string
    {
        if ($status === PartloadChallanStatus::Cancelled) {
            return 'Cancelled';
        }
        if ($challan->dispatched_at === null) {
            return 'Draft';
        }

        return 'Created';
    }

    private function partloadMainChallanQuickStatus(PartloadMainChallan $main): string
    {
        $status = $main->status instanceof PartloadMainChallanStatus
            ? $main->status
            : PartloadMainChallanStatus::tryFrom((string) $main->status);

        return $status?->label() ?? 'Created';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function partloadBiltyAdditionalChargesSection(LorryReceipt $lr, bool $maySeeFreight): ?array
    {
        if (! $lr->relationLoaded('additionalCharges') || $lr->additionalCharges->isEmpty()) {
            return null;
        }

        $rows = [];
        $total = '0.00';
        foreach ($lr->additionalCharges as $charge) {
            $amount = (string) ($charge->amount ?? '0.00');
            $total = bcadd($total, $amount, 2);
            $rows[] = [
                'description' => (string) ($charge->description ?: 'Additional charge'),
                'amount' => $this->money($amount, $maySeeFreight),
            ];
        }

        return [
            'key' => 'partload_bilty_charges',
            'title' => 'Bilty additional charges',
            'type' => 'table',
            'columns' => [
                ['key' => 'description', 'label' => 'Charge', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Amount', 'align' => 'right', 'format' => 'money'],
            ],
            'rows' => $rows,
            'footer' => [
                'label' => 'Additional charges',
                'value' => $this->money($total, $maySeeFreight),
            ],
            'empty_text' => 'No additional charges on this bilty.',
        ];
    }

    /**
     * @param  array{freight_amount: string, charges_amount: string, shortage_damage_amount: string, line_total: string}  $line
     * @return list<array{key: string, label: string, amount: string|null, tone: string, hint: string|null, pending?: string|null, subs?: list<array{label: string, amount: string|null, tone: string}>}>
     */
    private function summaryStripItems(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
        LrWorkflowContext $context,
        array $line,
        bool $maySeeFreight,
    ): array {
        $items = [];

        if ($context === LrWorkflowContext::OwnFleet) {
            $trip = $lr->linkedTrip ?? $lr->trip;
            $expenseTotal = '0.00';
            if ($trip instanceof Trip && $trip->relationLoaded('expenses')) {
                foreach ($trip->expenses as $expense) {
                    $expenseTotal = bcadd($expenseTotal, (string) ($expense->amount ?? '0'), 2);
                }
            }
            $profit = bcsub($line['line_total'], $expenseTotal, 2);
            $items[] = [
                'key' => 'freight',
                'label' => 'Freight total',
                'amount' => $this->money($line['freight_amount'], $maySeeFreight),
                'tone' => 'success',
                'hint' => null,
            ];
            $items[] = [
                'key' => 'expenses',
                'label' => 'Expenses',
                'amount' => $this->money($expenseTotal, $maySeeFreight),
                'tone' => 'danger',
                'hint' => null,
            ];
            $items[] = [
                'key' => 'profit',
                'label' => 'Profit',
                'amount' => $this->money($profit, $maySeeFreight),
                'tone' => bccomp($profit, '0', 2) === -1 ? 'danger' : 'success',
                'hint' => null,
            ];
        }

        if ($context === LrWorkflowContext::Broker) {
            $items[] = [
                'key' => 'freight',
                'label' => 'Customer freight',
                'amount' => $this->money($line['freight_amount'], $maySeeFreight),
                'tone' => 'success',
                'hint' => null,
                'pending' => null,
            ];
            $items[] = [
                'key' => 'charges',
                'label' => 'Additional charges',
                'amount' => $this->money($line['charges_amount'], $maySeeFreight),
                'tone' => 'primary',
                'hint' => null,
                'pending' => null,
            ];

            if ($this->allows($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW)) {
                if ($lr->lorryHire !== null) {
                    $hireSummary = $this->hireCalculator->summarize($lr->lorryHire);
                    $payable = $this->money($hireSummary['remaining_payable'], $maySeeFreight);
                    $paid = $this->money($hireSummary['active_voucher_amount'], $maySeeFreight);
                    $items[] = [
                        'key' => 'transporter',
                        'label' => 'Transporter',
                        'amount' => $payable,
                        'tone' => 'warning',
                        'hint' => null,
                        'pending' => null,
                        'subs' => [
                            ['label' => 'Payable', 'amount' => $payable, 'tone' => 'warning'],
                            ['label' => 'Paid', 'amount' => $paid, 'tone' => 'success'],
                        ],
                    ];
                } else {
                    $items[] = [
                        'key' => 'transporter',
                        'label' => 'Transporter',
                        'amount' => null,
                        'tone' => 'warning',
                        'hint' => null,
                        'pending' => 'Pending lorry hire',
                    ];
                }
            }
        }

        $partloadTerm = $lr->freight_payment_term instanceof PartloadFreightPaymentTerm
            ? $lr->freight_payment_term
            : PartloadFreightPaymentTerm::tryFrom((string) ($lr->freight_payment_term ?? ''));
        $showInvoiceMetric = $context !== LrWorkflowContext::Partload
            || $partloadTerm === PartloadFreightPaymentTerm::ToBeBilled;

        $invoices = $this->activeInvoices($lr);
        if (! $showInvoiceMetric) {
            return $items;
        }
        if ($invoices->isEmpty()) {
            $items[] = [
                'key' => 'invoiced',
                'label' => 'Invoiced',
                'amount' => null,
                'tone' => 'primary',
                'hint' => null,
                'pending' => 'Pending customer invoice',
            ];

            return $items;
        }

        $invoiced = '0.00';
        $received = '0.00';
        $due = '0.00';
        foreach ($invoices as $invoice) {
            $invoiced = bcadd($invoiced, (string) ($invoice->invoice_total ?? '0'), 2);
            $received = bcadd($received, (string) ($invoice->amount_received ?? '0'), 2);
            $due = bcadd($due, (string) ($invoice->balance_due ?? '0'), 2);
        }
        $items[] = [
            'key' => 'invoiced',
            'label' => 'Invoiced',
            'amount' => $this->money($invoiced, $maySeeFreight),
            'tone' => 'primary',
            'hint' => 'Received '.$this->money($received, $maySeeFreight)
                .' · Due '.$this->money($due, $maySeeFreight),
            'pending' => null,
        ];

        return $items;
    }

    /**
     * @return Collection<int, BrokerInvoice>
     */
    private function activeInvoices(LorryReceipt $lr)
    {
        if (! $lr->relationLoaded('brokerInvoiceLines')) {
            return collect();
        }

        return $lr->brokerInvoiceLines
            ->filter(static fn ($line): bool => $line->deleted_at === null)
            ->map(static fn ($line) => $line->brokerInvoice)
            ->filter(static function ($invoice): bool {
                if (! $invoice instanceof BrokerInvoice || $invoice->deleted_at !== null) {
                    return false;
                }
                $status = $invoice->status instanceof BrokerInvoiceStatus
                    ? $invoice->status
                    : BrokerInvoiceStatus::tryFrom((string) $invoice->status);

                return $status !== BrokerInvoiceStatus::Cancelled;
            })
            ->unique('id')
            ->values();
    }

    /**
     * @param  list<string>|null  $lines
     * @return array{label: string, value: string|null, sub: string|null, lines: list<string>, address: string|null, city: string|null, state: string|null, tone: string|null, format: string|null, href: string|null}
     */
    private function field(
        string $label,
        ?string $value,
        ?string $sub = null,
        ?string $tone = null,
        ?string $format = null,
        ?string $href = null,
        ?array $lines = null,
        ?string $address = null,
        ?string $city = null,
        ?string $state = null,
    ): array {
        return [
            'label' => $label,
            'value' => filled($value) ? (string) $value : '—',
            'sub' => filled($sub) ? (string) $sub : null,
            'lines' => array_values(array_filter($lines ?? [], static fn (?string $line): bool => filled($line))),
            'address' => filled($address) ? (string) $address : null,
            'city' => filled($city) ? (string) $city : null,
            'state' => filled($state) ? (string) $state : null,
            'tone' => $tone,
            'format' => $format,
            'href' => filled($href) ? (string) $href : null,
        ];
    }

    /**
     * @return array{label: string, value: string|null, sub: string|null, lines: list<string>, address: string|null, city: string|null, state: string|null, tone: string|null, format: string|null, href: string|null}
     */
    private function partyField(string $label, ?Party $party, bool $mayOpenMasters): array
    {
        $href = $party !== null && $mayOpenMasters
            ? route('branch.parties.show', [$party], absolute: false)
            : null;

        return $this->field(
            $label,
            $party?->name,
            href: $href,
            lines: $this->partyLines($party),
            address: $this->partyAddress($party),
            city: filled($party?->city) ? (string) $party->city : null,
            state: filled($party?->state) ? (string) $party->state : null,
        );
    }

    /**
     * @return array{label: string, value: string|null, sub: string|null, lines: list<string>, address: string|null, city: string|null, state: string|null, tone: string|null, format: string|null, href: string|null}
     */
    private function vehicleField(string $label, ?Vehicle $vehicle): array
    {
        return $this->field(
            $label,
            $vehicle?->registration_number,
            $this->vehicleDetails($vehicle),
        );
    }

    /**
     * @return list<string>
     */
    private function partyLines(?Party $party): array
    {
        if ($party === null) {
            return [];
        }

        return array_values(array_filter([
            filled($party->contact_number) ? (string) $party->contact_number : null,
            filled($party->gstin) ? 'GSTIN '.$party->gstin : null,
        ]));
    }

    private function partyAddress(?Party $party): ?string
    {
        if ($party === null) {
            return null;
        }

        $address = filled($party->address) ? trim((string) $party->address) : '';

        return $address !== '' ? $address : null;
    }

    private function vehicleDetails(?Vehicle $vehicle): ?string
    {
        if ($vehicle === null) {
            return null;
        }

        $makeModel = trim(implode(' ', array_filter([
            $vehicle->make,
            $vehicle->model,
        ])));
        $details = collect([
            $vehicle->vehicle_type,
            $makeModel !== '' ? $makeModel : null,
        ])->filter()->implode(' · ');

        return $details !== '' ? $details : null;
    }

    private function partloadVehicle(LorryReceipt $lr): ?Vehicle
    {
        if (! $lr->relationLoaded('partloadChallanLines')) {
            return null;
        }

        foreach ($lr->partloadChallanLines as $line) {
            $challan = $line->challan;
            if (! $challan instanceof PartloadChallan) {
                continue;
            }
            if ($challan->mainChallan?->vehicle instanceof Vehicle) {
                return $challan->mainChallan->vehicle;
            }
            if ($challan->vehicle instanceof Vehicle) {
                return $challan->vehicle;
            }
        }

        return null;
    }

    private function partloadDriver(LorryReceipt $lr): ?Party
    {
        if (! $lr->relationLoaded('partloadChallanLines')) {
            return null;
        }

        foreach ($lr->partloadChallanLines as $line) {
            $challan = $line->challan;
            if (! $challan instanceof PartloadChallan) {
                continue;
            }
            if ($challan->mainChallan?->driver instanceof Party) {
                return $challan->mainChallan->driver;
            }
            if ($challan->driver instanceof Party) {
                return $challan->driver;
            }
        }

        return null;
    }

    private function money(?string $amount, bool $maySeeFreight): ?string
    {
        if ($amount === null) {
            return null;
        }

        return $this->freightPresentation->presentAmount($amount, $maySeeFreight);
    }

    /**
     * @return array{label: string, value: string|null, sub: string|null, lines: list<string>, address: string|null, city: string|null, state: string|null, tone: string|null, format: string|null, href: string|null}
     */
    private function moneyField(string $label, ?string $amount, bool $maySeeFreight, ?string $tone = null): array
    {
        return $this->field($label, $this->money($amount, $maySeeFreight), tone: $tone, format: 'money');
    }

    private function formatDecimal(mixed $value, string $suffix = ''): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $formatted = rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');

        return $formatted.$suffix;
    }

    /**
     * Present canonical KG storage using the workflow's operational unit.
     * OwnFleet/Broker UI is MT; Partload remains KG (ADV-WEIGHT-KG).
     */
    private function formatOperationalWeight(?string $weightKg, LrWorkflowContext $context): string
    {
        if ($weightKg === null || trim($weightKg) === '') {
            return '—';
        }

        if ($context === LrWorkflowContext::Partload) {
            return $this->formatDecimal($weightKg, ' KG') ?? '—';
        }

        $mt = OperationalWeight::optionalKgToMt($weightKg);

        return $this->formatDecimal($mt, ' MT') ?? '—';
    }

    /**
     * Present actual / charged weight without repeating the unit on each side
     * (unit lives in the column / field label).
     */
    private function formatActualChargedWeight(
        ?string $actualKg,
        ?string $chargedKg,
        LrWorkflowContext $context,
    ): string {
        return $this->formatWeightAmount($actualKg, $context)
            .' / '
            .$this->formatWeightAmount($chargedKg, $context);
    }

    private function formatWeightAmount(?string $weightKg, LrWorkflowContext $context): string
    {
        if ($weightKg === null || trim($weightKg) === '') {
            return '—';
        }

        if ($context === LrWorkflowContext::Partload) {
            return $this->formatDecimal($weightKg) ?? '—';
        }

        return $this->formatDecimal(OperationalWeight::optionalKgToMt($weightKg)) ?? '—';
    }

    private function formatFreightRate(
        ?string $rate,
        ?FreightRateType $rateType,
        bool $maySeeFreight,
    ): ?string {
        $amount = $this->freightPresentation->presentRate($rate, $maySeeFreight);
        if ($amount === null) {
            return '—';
        }

        if ($rateType === null) {
            return $amount;
        }

        // Type label already encodes the unit (Per Unit / Per KG / …) — no trailing /unit.
        return FreightRateTypeCatalog::label($rateType).' @ '.$amount;
    }

    private function allows(User $actor, Company $company, Branch $branch, string $permission): bool
    {
        return $this->authorizer->allowsCustomer($actor, $permission, $company, $branch);
    }
}
