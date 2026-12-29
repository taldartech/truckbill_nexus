<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Database\Eloquent\RelationNotFoundException;

/**
 * Orchestrates read-only Quick Bilty overview aggregation.
 */
final class QuickBiltyOverviewAssembler
{
    public function __construct(
        private readonly BiltyLifecycleProjector $lifecycle = new BiltyLifecycleProjector,
        private readonly QuickBiltyFinancialSummary $financial = new QuickBiltyFinancialSummary,
        private readonly QuickBiltyDetailDashboardBuilder $dashboard = new QuickBiltyDetailDashboardBuilder,
        private readonly ConnectedRecordsBuilder $connected = new ConnectedRecordsBuilder,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @return list<string>
     */
    private function eagerLoadRelations(LrWorkflowContext $context): array
    {
        $base = [
            'consignor',
            'consignee',
            'billingCustomer',
            'fromStation',
            'toStation',
            'vehicle',
            'driver',
            'goodsRows',
            'additionalCharges',
            'ewayBills',
            'brokerInvoiceLines.brokerInvoice.lines.lorryReceipt',
            'brokerInvoiceLines.brokerInvoice.payments',
        ];

        return match ($context) {
            LrWorkflowContext::OwnFleet => array_merge($base, [
                'trip.vehicle',
                'trip.driver',
                'trip.primaryDriver',
                'trip.routeLegs.fromStation',
                'trip.routeLegs.toStation',
                'trip.routeLegs.consignor',
                'trip.routeLegs.consignee',
                'trip.routeLegs.goodsType',
                'trip.routeLegs.packageType',
                'trip.routeLegs.lorryReceipt.billingCustomer',
                'trip.pickups.station',
                'trip.pickups.consignor',
                'trip.pickups.goodsType',
                'trip.pickups.allocations.goodsType',
                'trip.pickups.allocations.packageType',
                'trip.pickups.allocations.lorryReceipt.billingCustomer',
                'trip.pickups.allocations.drop.station',
                'trip.pickups.allocations.drop.consignee',
                'trip.expenses.category',
                'linkedTrip.vehicle',
                'linkedTrip.driver',
                'linkedTrip.primaryDriver',
                'linkedTrip.routeLegs.fromStation',
                'linkedTrip.routeLegs.toStation',
                'linkedTrip.routeLegs.consignor',
                'linkedTrip.routeLegs.consignee',
                'linkedTrip.routeLegs.goodsType',
                'linkedTrip.routeLegs.packageType',
                'linkedTrip.routeLegs.lorryReceipt.billingCustomer',
                'linkedTrip.pickups.station',
                'linkedTrip.pickups.consignor',
                'linkedTrip.pickups.goodsType',
                'linkedTrip.pickups.allocations.goodsType',
                'linkedTrip.pickups.allocations.packageType',
                'linkedTrip.pickups.allocations.lorryReceipt.billingCustomer',
                'linkedTrip.pickups.allocations.drop.station',
                'linkedTrip.pickups.allocations.drop.consignee',
                'linkedTrip.expenses.category',
            ]),
            LrWorkflowContext::Broker => array_merge($base, [
                'lorryHire.transporter',
                'lorryHire.vehicle',
                'lorryHire.vouchers',
                'lorryHire.adjustments',
                'lorryHire.customAmounts',
                'delivery',
                'linkedBiltyMembership.group.members.lorryHire',
                'linkedBiltyMembership.group.members.lorryReceipt.billingCustomer',
                'linkedBiltyMembership.group.members.lorryReceipt.fromStation',
                'linkedBiltyMembership.group.members.lorryReceipt.toStation',
                'linkedBiltyMembership.group.members.lorryReceipt.lorryHire',
            ]),
            LrWorkflowContext::Partload => array_merge($base, [
                'partloadChallanLines.challan.vehicle',
                'partloadChallanLines.challan.driver',
                'partloadChallanLines.challan.mainChallan.vehicle',
                'partloadChallanLines.challan.mainChallan.driver',
                'partloadInwardLines.inwardRegister',
                'partloadDeliveryReceipt',
            ]),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function assemble(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lr,
    ): array {
        $context = $lr->workflow_context;

        try {
            $lr->loadMissing($this->eagerLoadRelations($context));
        } catch (RelationNotFoundException) {
            // Keep going with whatever relations loaded; projection is defensive.
        }

        $lifecycle = $this->redactLifecycleFreight(
            $this->lifecycle->project($lr),
            $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
        );
        $financial = $this->financial->summarize($actor, $company, $branch, $lr);
        $dashboard = $this->dashboard->build($actor, $company, $branch, $lr);
        $connected = $this->connected->build($actor, $company, $branch, $lr);

        return [
            'identity' => [
                'id' => (string) $lr->id,
                'lr_number' => (string) $lr->lr_number,
                'workflow_context' => $context->value,
            ],
            'lifecycle' => $lifecycle,
            'financial' => $financial,
            'dashboard' => $dashboard,
            'connected' => $connected,
        ];
    }

    /**
     * @param  array{stages: list<array{key: string, label: string, status: string, status_label: string, detail: string|null}>, path: string|null}  $lifecycle
     * @return array{stages: list<array{key: string, label: string, status: string, status_label: string, detail: string|null}>, path: string|null}
     */
    private function redactLifecycleFreight(array $lifecycle, bool $maySeeFreight): array
    {
        if ($maySeeFreight) {
            return $lifecycle;
        }

        foreach ($lifecycle['stages'] as $index => $stage) {
            if ($stage['key'] === 'transporter_freight') {
                $lifecycle['stages'][$index]['detail'] = null;
            }
        }

        return $lifecycle;
    }
}
