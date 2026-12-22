<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\OwnFleetAssets\Enums\PurchaseGstType;
use App\Domains\Tax\EffectiveGstConfiguration;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;

/**
 * Resolves purchase GST type, ITC eligibility, and immutable tax snapshots
 * from supplier, company/branch GST configuration.
 *
 * @phpstan-type PurchaseGstResolution array{
 *     gst_type: PurchaseGstType,
 *     itc_eligible: bool,
 *     supplier_gstin: string|null,
 *     supplier_gst_applicable: bool,
 *     supplier_state: string|null,
 *     buyer_gstin: string|null,
 *     buyer_gst_registration_type: string|null,
 *     buyer_state: string|null,
 *     place_of_supply: string|null,
 *     snapshot: array<string, mixed>
 * }
 */
final class PurchaseGstResolver
{
    public function __construct(
        private readonly EffectiveGstConfigurationResolver $gst = new EffectiveGstConfigurationResolver,
    ) {}

    /**
     * @return PurchaseGstResolution
     */
    public function resolve(
        Company $company,
        Branch $branch,
        Party $supplier,
        ?string $requestedGstType = null,
        ?string $placeOfSupply = null,
    ): array {
        $buyer = $this->gst->resolve($company, $branch);
        $supplierGstin = filled($supplier->gstin) ? strtoupper(trim((string) $supplier->gstin)) : null;
        $supplierApplicable = (bool) $supplier->is_gst_applicable || $supplierGstin !== null;
        $supplierState = filled($supplier->state) ? trim((string) $supplier->state) : null;
        $supplierStateCode = $this->stateCodeFromGstin($supplierGstin);

        $gstType = $this->resolveGstType(
            requestedGstType: $requestedGstType,
            supplierApplicable: $supplierApplicable,
            buyer: $buyer,
            supplierState: $supplierState,
            supplierStateCode: $supplierStateCode,
        );

        $buyerRegistration = $buyer->registrationType;
        $buyerCanClaimItc = $buyerRegistration === null || $buyerRegistration === GstRegistrationType::Regular;
        $itcEligible = $buyerCanClaimItc && $supplierApplicable && $gstType !== PurchaseGstType::None;

        $resolvedPlace = filled($placeOfSupply)
            ? trim((string) $placeOfSupply)
            : ($buyer->supplierState ?? $supplierState);

        $snapshot = [
            'gst_type' => $gstType->value,
            'itc_eligible' => $itcEligible,
            'gst_inclusive' => false,
            'supplier_gstin' => $supplierGstin,
            'supplier_gst_applicable' => $supplierApplicable,
            'supplier_state' => $supplierState,
            'supplier_state_code' => $supplierStateCode,
            'buyer_gstin' => $buyer->gstin,
            'buyer_gst_registration_type' => $buyerRegistration?->value,
            'buyer_state' => $buyer->supplierState,
            'buyer_state_code' => $buyer->supplierStateGstCode,
            'place_of_supply' => $resolvedPlace,
            'tax_liability' => $buyer->taxLiability?->value,
        ];

        return [
            'gst_type' => $gstType,
            'itc_eligible' => $itcEligible,
            'supplier_gstin' => $supplierGstin,
            'supplier_gst_applicable' => $supplierApplicable,
            'supplier_state' => $supplierState,
            'buyer_gstin' => $buyer->gstin,
            'buyer_gst_registration_type' => $buyerRegistration?->value,
            'buyer_state' => $buyer->supplierState,
            'place_of_supply' => $resolvedPlace,
            'snapshot' => $snapshot,
        ];
    }

    private function resolveGstType(
        ?string $requestedGstType,
        bool $supplierApplicable,
        EffectiveGstConfiguration $buyer,
        ?string $supplierState,
        ?string $supplierStateCode,
    ): PurchaseGstType {
        if (! $supplierApplicable) {
            return PurchaseGstType::None;
        }

        $explicit = PurchaseGstType::tryFrom((string) $requestedGstType);
        if ($explicit !== null) {
            return $explicit;
        }

        $buyerCode = $buyer->supplierStateGstCode;
        if (filled($buyerCode) && filled($supplierStateCode)) {
            return $buyerCode === $supplierStateCode
                ? PurchaseGstType::IntraState
                : PurchaseGstType::InterState;
        }

        $buyerState = $buyer->supplierState;
        if (filled($buyerState) && filled($supplierState)) {
            return strcasecmp($buyerState, $supplierState) === 0
                ? PurchaseGstType::IntraState
                : PurchaseGstType::InterState;
        }

        return PurchaseGstType::IntraState;
    }

    private function stateCodeFromGstin(?string $gstin): ?string
    {
        if ($gstin === null || strlen($gstin) < 2) {
            return null;
        }

        $code = substr($gstin, 0, 2);

        return ctype_digit($code) ? $code : null;
    }
}
