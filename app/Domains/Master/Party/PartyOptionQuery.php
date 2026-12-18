<?php

namespace App\Domains\Master\Party;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\Party;

/**
 * Branch-visible Party options filtered by active role(s) for form selectors.
 */
final class PartyOptionQuery
{
    public function __construct(
        private readonly PartySearch $search = new PartySearch,
    ) {}

    /**
     * @param  PartyRoleType|list<PartyRoleType>  $roles
     * @return list<array{id: string, name: string, short_name: string, city: string|null, state: string|null, city_id: string|null, state_id: string|null, contact_number: string|null, gstin: string|null, default_bilty_charge: string|null, default_bilty_charge_type: string, default_surcharge: string|null, default_surcharge_type: string, default_handling_charge: string|null, default_handling_charge_type: string, transporter_declaration_received?: bool|null, driver_type?: string|null, license_number?: string|null, license_expiry?: string|null}>
     */
    public function forRoles(
        Company $company,
        Branch $branch,
        PartyRoleType|array $roles,
        int $limit = 200,
        ?string $query = null,
        ?string $selectedId = null,
        ?DriverType $driverType = null,
    ): array {
        $roleValues = $this->roleValues($roles);
        // Driver Type narrows only the Driver role (Broker selectors pass Temporary).
        $constrainRole = function ($roleQuery) use ($roleValues, $driverType): void {
            $roleQuery->whereIn('role', $roleValues)
                ->whereNull('deleted_at')
                ->whereNull('deactivated_at');
            if ($driverType !== null && $roleValues === [PartyRoleType::Driver->value]) {
                $roleQuery->where('role_attributes->driver_type', $driverType->value);
            }
        };
        // Initial SSR hydrate may request up to 300; remote search endpoints cap lower.
        $limit = max(1, min(300, $limit));

        $builder = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('roles', $constrainRole)
            ->with(['roles' => $constrainRole])
            ->limit($limit);

        $parties = $this->search->apply($builder, $query ?? '')
            ->get([
                'id',
                'name',
                'short_name',
                'city',
                'state',
                'city_id',
                'state_id',
                'contact_number',
                'gstin',
                'default_bilty_charge',
                'default_bilty_charge_type',
                'default_surcharge',
                'default_surcharge_type',
                'default_handling_charge',
                'default_handling_charge_type',
            ]);

        $options = [];
        $seen = [];
        foreach ($parties as $party) {
            $options[] = $this->optionPayload($party, $roleValues);
            $seen[$party->id] = true;
        }

        if ($selectedId !== null && $selectedId !== '' && ! isset($seen[$selectedId])) {
            $selected = Party::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereNull('deleted_at')
                ->whereKey($selectedId)
                ->whereHas('roles', $constrainRole)
                ->with(['roles' => $constrainRole])
                ->first([
                    'id',
                    'name',
                    'short_name',
                    'city',
                    'state',
                    'city_id',
                    'state_id',
                    'contact_number',
                    'gstin',
                    'default_bilty_charge',
                    'default_bilty_charge_type',
                    'default_surcharge',
                    'default_surcharge_type',
                    'default_handling_charge',
                    'default_handling_charge_type',
                ]);

            if ($selected !== null) {
                array_unshift($options, $this->optionPayload($selected, $roleValues));
            }
        }

        return $options;
    }

    /**
     * Invoice party options: active Customer roles plus Partload TBB Consignors
     * that may not carry a Customer role (PO Partload billing derivation).
     *
     * @return list<array{id: string, name: string, short_name: string, city: string|null, state: string|null, city_id: string|null, state_id: string|null, contact_number: string|null, gstin: string|null, default_bilty_charge: string|null, default_bilty_charge_type: string, default_surcharge: string|null, default_surcharge_type: string, default_handling_charge: string|null, default_handling_charge_type: string}>
     */
    public function forFtlInvoiceParties(
        Company $company,
        Branch $branch,
        int $limit = 50,
        ?string $query = null,
        ?string $selectedId = null,
    ): array {
        $limit = max(1, min(300, $limit));
        $customers = $this->forRoles(
            $company,
            $branch,
            PartyRoleType::Customer,
            $limit,
            $query,
            $selectedId,
        );

        $seen = [];
        foreach ($customers as $option) {
            $seen[$option['id']] = true;
        }

        $consignorIds = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('freight_payment_term', PartloadFreightPaymentTerm::ToBeBilled->value)
            ->whereNull('deleted_at')
            ->whereNotNull('consignor_party_id')
            ->distinct()
            ->pluck('consignor_party_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '' && ! isset($seen[$id]))
            ->values()
            ->all();

        if ($consignorIds === []) {
            return $customers;
        }

        $remaining = max(0, $limit - count($customers));
        $needsSelected = $selectedId !== null && $selectedId !== '' && ! isset($seen[$selectedId]);
        if ($remaining === 0 && ! $needsSelected) {
            return $customers;
        }

        $builder = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->whereIn('id', $consignorIds)
            ->limit(max(1, $remaining > 0 ? $remaining : 1));

        $parties = $this->search->apply($builder, $query ?? '')
            ->get([
                'id',
                'name',
                'short_name',
                'city',
                'state',
                'city_id',
                'state_id',
                'contact_number',
                'gstin',
                'default_bilty_charge',
                'default_bilty_charge_type',
                'default_surcharge',
                'default_surcharge_type',
                'default_handling_charge',
                'default_handling_charge_type',
            ]);

        $extras = [];
        foreach ($parties as $party) {
            if (isset($seen[$party->id]) || ($remaining === 0 && $party->id !== $selectedId)) {
                continue;
            }
            if ($remaining === 0 && $party->id === $selectedId) {
                $extras[] = $this->optionPayload($party, [PartyRoleType::Consignor->value]);
                $seen[$party->id] = true;
                break;
            }
            $extras[] = $this->optionPayload($party, [PartyRoleType::Consignor->value]);
            $seen[$party->id] = true;
            if (count($extras) >= $remaining) {
                break;
            }
        }

        if ($needsSelected && ! isset($seen[$selectedId]) && in_array($selectedId, $consignorIds, true)) {
            $selected = Party::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereNull('deleted_at')
                ->whereKey($selectedId)
                ->first([
                    'id',
                    'name',
                    'short_name',
                    'city',
                    'state',
                    'city_id',
                    'state_id',
                    'contact_number',
                    'gstin',
                    'default_bilty_charge',
                    'default_bilty_charge_type',
                    'default_surcharge',
                    'default_surcharge_type',
                    'default_handling_charge',
                    'default_handling_charge_type',
                ]);

            if ($selected !== null) {
                array_unshift($extras, $this->optionPayload($selected, [PartyRoleType::Consignor->value]));
            }
        }

        return [...$customers, ...$extras];
    }

    /**
     * @param  PartyRoleType|list<PartyRoleType>  $roles
     * @return list<string>
     */
    private function roleValues(PartyRoleType|array $roles): array
    {
        return array_map(
            static fn (PartyRoleType $role): string => $role->value,
            is_array($roles) ? $roles : [$roles],
        );
    }

    /**
     * @param  list<string>  $roleValues
     * @return array{id: string, name: string, short_name: string, city: string|null, state: string|null, city_id: string|null, state_id: string|null, contact_number: string|null, gstin: string|null, default_bilty_charge: string|null, default_bilty_charge_type: string, default_surcharge: string|null, default_surcharge_type: string, default_handling_charge: string|null, default_handling_charge_type: string, transporter_declaration_received?: bool|null, driver_type?: string|null, license_number?: string|null, license_expiry?: string|null}
     */
    private function optionPayload(Party $party, array $roleValues): array
    {
        $payload = [
            'id' => $party->id,
            'name' => $party->name,
            'short_name' => (string) $party->short_name,
            'city' => $party->city,
            'state' => $party->state,
            'state_id' => $party->state_id,
            'city_id' => $party->city_id,
            'contact_number' => $party->contact_number,
            'gstin' => $party->gstin,
            'default_bilty_charge' => $party->default_bilty_charge !== null ? (string) $party->default_bilty_charge : null,
            'default_bilty_charge_type' => $party->default_bilty_charge_type ?: 'fixed',
            'default_surcharge' => $party->default_surcharge !== null ? (string) $party->default_surcharge : null,
            'default_surcharge_type' => $party->default_surcharge_type ?: 'fixed',
            'default_handling_charge' => $party->default_handling_charge !== null ? (string) $party->default_handling_charge : null,
            'default_handling_charge_type' => $party->default_handling_charge_type ?: 'fixed',
        ];

        if (array_intersect(PartyRoleType::payableFamilyValues(), $roleValues) !== []) {
            $role = $party->roles->first();
            $attrs = is_array($role?->role_attributes) ? $role->role_attributes : [];
            $declaration = $attrs['declaration'] ?? null;
            $payload['transporter_declaration_received'] = $declaration === null
                ? null
                : filter_var($declaration, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? (bool) $declaration;
        }

        if ($roleValues === [PartyRoleType::Driver->value]) {
            $attrs = $party->roles->first()?->role_attributes;
            $payload['driver_type'] = is_array($attrs) ? ($attrs['driver_type'] ?? null) : null;
            $payload['license_number'] = is_array($attrs) && filled($attrs['license_number'] ?? null)
                ? (string) $attrs['license_number']
                : null;
            $payload['license_expiry'] = is_array($attrs) && filled($attrs['license_expiry'] ?? null)
                ? (string) $attrs['license_expiry']
                : null;
        }

        return $payload;
    }
}
