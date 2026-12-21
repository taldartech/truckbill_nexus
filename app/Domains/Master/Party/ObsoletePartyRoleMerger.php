<?php

namespace App\Domains\Master\Party;

use Illuminate\Support\Facades\DB;

/**
 * Merges obsolete Consignor and Consignee master roles into Customer.
 *
 * Party IDs, GSTIN, ledger balances, other roles, and transaction FKs are not rewritten.
 * Obsolete assignments are soft-deleted after a Customer role is present.
 */
final class ObsoletePartyRoleMerger
{
    /** @var list<string> */
    private const OBSOLETE_ROLES = ['consignor', 'consignee'];

    public function merge(): void
    {
        $partyIds = DB::table('party_roles')
            ->whereIn('role', self::OBSOLETE_ROLES)
            ->whereNull('deleted_at')
            ->distinct()
            ->orderBy('party_id')
            ->pluck('party_id');

        foreach ($partyIds as $partyId) {
            $this->mergeParty((string) $partyId);
        }
    }

    private function mergeParty(string $partyId): void
    {
        $obsolete = DB::table('party_roles')
            ->where('party_id', $partyId)
            ->whereIn('role', self::OBSOLETE_ROLES)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->get();

        if ($obsolete->isEmpty()) {
            return;
        }

        $customer = DB::table('party_roles')
            ->where('party_id', $partyId)
            ->where('role', 'customer')
            ->whereNull('deleted_at')
            ->first();

        $now = now();
        $anyObsoleteActive = $obsolete->contains(
            static fn (object $role): bool => $role->deactivated_at === null,
        );

        if ($customer === null) {
            $source = $obsolete->first(
                static fn (object $role): bool => $role->deactivated_at === null,
            ) ?? $obsolete->first();

            DB::table('party_roles')->where('id', $source->id)->update([
                'role' => 'customer',
                'role_attributes' => '{}',
                'updated_at' => $now,
            ]);

            $obsolete = $obsolete->reject(
                static fn (object $role): bool => $role->id === $source->id,
            );
        } elseif ($customer->deactivated_at !== null && $anyObsoleteActive) {
            DB::table('party_roles')->where('id', $customer->id)->update([
                'deactivated_at' => null,
                'updated_at' => $now,
            ]);
        }

        foreach ($obsolete as $role) {
            DB::table('party_roles')->where('id', $role->id)->update([
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
