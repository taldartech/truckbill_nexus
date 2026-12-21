<?php

declare(strict_types=1);

namespace App\Domains\Master\Support;

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Rules\IndianMobileNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Resolve a visible Party by UUID, name, or mobile for a required role.
 */
final class MasterPartyLookup
{
    /**
     * @return array{party: ?Party, error: ?string}
     */
    public function find(
        Company $company,
        Branch $branch,
        PartyRoleType $role,
        string $raw,
        string $roleLabel,
    ): array {
        $value = trim($raw);
        if ($value === '') {
            return ['party' => null, 'error' => null];
        }

        $builder = $this->visibleRoleQuery($company, $branch, $role);

        if (Str::isUuid($value)) {
            $party = (clone $builder)->whereKey($value)->first();

            return $party instanceof Party
                ? ['party' => $party, 'error' => null]
                : ['party' => null, 'error' => sprintf('%s "%s" was not found.', $roleLabel, $value)];
        }

        $mobile = IndianMobileNumber::normalizeExternal($value);
        if (IndianMobileNumber::isValid($mobile)) {
            $matches = (clone $builder)->where('contact_number', $mobile)->get();

            return $this->uniqueMatch($matches, $roleLabel, $value, 'mobile');
        }

        if (preg_match('/^(.*)\s+\(([6-9][0-9]{9})\)$/u', $value, $labelled) === 1) {
            $matches = (clone $builder)->where('contact_number', $labelled[2])->get();

            return $this->uniqueMatch($matches, $roleLabel, $value, 'mobile');
        }

        $matches = (clone $builder)
            ->whereRaw('lower(name) = ?', [mb_strtolower($value, 'UTF-8')])
            ->get();

        return $this->uniqueMatch($matches, $roleLabel, $value, 'name');
    }

    /**
     * Dropdown labels for bulk-upload templates. Duplicate names include the mobile number.
     *
     * @return list<string>
     */
    public function dropdownLabels(Company $company, Branch $branch, PartyRoleType $role): array
    {
        $parties = $this->visibleRoleQuery($company, $branch, $role)
            ->orderBy('name')
            ->get(['id', 'name', 'contact_number']);

        $nameCounts = [];
        foreach ($parties as $party) {
            $key = mb_strtolower(trim((string) $party->name), 'UTF-8');
            $nameCounts[$key] = ($nameCounts[$key] ?? 0) + 1;
        }

        $labels = [];
        foreach ($parties as $party) {
            $name = trim((string) $party->name);
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name, 'UTF-8');
            $mobile = trim((string) ($party->contact_number ?? ''));
            $labels[] = ($nameCounts[$key] ?? 0) > 1 && $mobile !== ''
                ? $name.' ('.$mobile.')'
                : $name;
        }

        return $labels;
    }

    /**
     * @return Builder<Party>
     */
    private function visibleRoleQuery(Company $company, Branch $branch, PartyRoleType $role): Builder
    {
        return Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('roles', function ($roleQuery) use ($company, $role): void {
                $roleQuery->where('company_id', $company->id)
                    ->where('role', $role->value)
                    ->whereNull('deleted_at')
                    ->whereNull('deactivated_at');
            });
    }

    /**
     * @param  Collection<int, Party>  $matches
     * @return array{party: ?Party, error: ?string}
     */
    private function uniqueMatch(Collection $matches, string $roleLabel, string $value, string $by): array
    {
        if ($matches->count() === 1) {
            $party = $matches->first();

            return $party instanceof Party
                ? ['party' => $party, 'error' => null]
                : ['party' => null, 'error' => sprintf('%s "%s" was not found.', $roleLabel, $value)];
        }

        if ($matches->count() > 1) {
            $hint = $by === 'name' ? ' Use the mobile number to identify the party.' : '';

            return [
                'party' => null,
                'error' => sprintf(
                    'Multiple %s records match "%s".%s',
                    $roleLabel,
                    $value,
                    $hint,
                ),
            ];
        }

        return ['party' => null, 'error' => sprintf('%s "%s" was not found.', $roleLabel, $value)];
    }
}
