<?php

namespace App\Domains\OwnFleet\Trip;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\Enums\ProtectedExpenseCategory;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\JobCard;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\PaymentMode;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\VehicleMaintenanceRecord;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OwnFleet trip expenses / diesel / profit summary (Rules §9).
 */
final class TripExpenseService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  bool  $keepStatementAmount  Bulk imports keep the billed statement amount for diesel rows.
     */
    public function add(Trip $trip, User $actor, array $payload, bool $keepStatementAmount = false): TripExpense
    {
        $this->assertCanEdit($trip, $actor);
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $normalized = $this->normalizePayload($company, $branch, $payload);
        if ($keepStatementAmount && $normalized['is_diesel']) {
            $normalized['amount'] = $this->requirePositive($payload['amount'] ?? null, 'amount', 2);
        }

        return $this->auditedTransaction->run(function () use ($trip, $actor, $company, $branch, $normalized): TripExpense {
            return $this->withTenant($company, $branch, function () use ($trip, $actor, $company, $normalized): TripExpense {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
                $this->assertTripAllowsExpenses($locked);
                $this->assertExpenseDateInTripWindow($locked, $company, $normalized['expense_date']);
                $this->assertDieselOdometerInTripRange($locked, $normalized);

                $expense = TripExpense::query()->create([
                    ...$normalized,
                    'id' => (string) Str::uuid(),
                    'company_id' => $locked->company_id,
                    'trip_id' => $locked->id,
                    'created_by_user_id' => $actor->id,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    TripExpense::class,
                    $expense->id,
                    remark: 'Add trip expense',
                    before: null,
                    after: $expense->toArray(),
                );

                $this->accounting->postTripExpense($expense->fresh(['trip', 'category', 'paymentMode']) ?? $expense, $actor);

                return $expense;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(Trip $trip, User $actor, TripExpense $expense, array $payload): TripExpense
    {
        $this->assertCanEdit($trip, $actor);

        if ($expense->trip_id !== $trip->id || $expense->company_id !== $trip->company_id) {
            throw new TripDomainException('Expense does not belong to this Trip.');
        }

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $normalized = $this->normalizePayload($company, $branch, $payload, $expense->expense_category_id);

        return $this->auditedTransaction->run(function () use ($trip, $actor, $company, $branch, $expense, $normalized): TripExpense {
            return $this->withTenant($company, $branch, function () use ($trip, $actor, $company, $expense, $normalized): TripExpense {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
                $this->assertTripAllowsExpenses($locked);

                $row = TripExpense::query()->whereKey($expense->id)->whereNull('deleted_at')->lockForUpdate()->first();
                if ($row === null) {
                    throw new TripDomainException('Expense not found.');
                }

                if ($row->settled_at !== null) {
                    throw new TripDomainException('Settled vendor expenses cannot be edited.');
                }

                $this->assertExpenseDateInTripWindow($locked, $company, $normalized['expense_date']);
                $this->assertDieselOdometerInTripRange($locked, $normalized);

                if ($this->keepsDieselQuantityAndRate($row, $normalized)) {
                    $normalized['amount'] = $this->storedDecimal($row->amount);
                }

                $before = $row->toArray();
                $this->accounting->postTripExpenseDeleted($row, $actor);

                $row->forceFill($normalized)->save();

                $fresh = $row->fresh(['trip', 'category', 'paymentMode']) ?? $row;

                $this->audit->write(
                    AuditAction::Updated,
                    TripExpense::class,
                    $fresh->id,
                    remark: 'Update trip expense',
                    before: $before,
                    after: $fresh->toArray(),
                );

                $this->accounting->postTripExpense($fresh, $actor);

                return $fresh;
            });
        });
    }

    public function softDelete(Trip $trip, User $actor, TripExpense $expense): void
    {
        $this->assertCanEdit($trip, $actor);

        if ($expense->trip_id !== $trip->id || $expense->company_id !== $trip->company_id) {
            throw new TripDomainException('Expense does not belong to this Trip.');
        }

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        $this->auditedTransaction->run(function () use ($trip, $actor, $company, $branch, $expense): void {
            $this->withTenant($company, $branch, function () use ($trip, $actor, $expense): void {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
                $this->assertTripAllowsExpenses($locked);

                $row = TripExpense::query()->whereKey($expense->id)->whereNull('deleted_at')->lockForUpdate()->first();
                if ($row === null) {
                    throw new TripDomainException('Expense not found.');
                }

                if ($row->settled_at !== null) {
                    throw new TripDomainException('Settled vendor expenses cannot be deleted.');
                }

                $before = $row->toArray();
                $row->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    TripExpense::class,
                    $row->id,
                    remark: 'Soft-delete trip expense',
                    before: $before,
                    after: null,
                );

                $this->accounting->postTripExpenseDeleted($row, $actor);
            });
        });
    }

    /**
     * @return array{
     *     agreed_freight: string,
     *     additional_charges: string,
     *     diesel_cost: string,
     *     other_expenses: string,
     *     maintenance_expenses: string,
     *     total_expenses: string,
     *     trip_profit: string,
     *     trip_mileage: string|null,
     *     trip_mileage_label: string,
     *     total_revenue: string,
     *     trip_distance: string|null,
     *     expected_distance: string|null,
     *     diesel_litres_total: string,
     *     planned_diesel_litres: string|null,
     *     planned_diesel_amount: string|null,
     *     planned_mileage_km_per_liter: string|null,
     *     mileage_variance: string|null,
     *     planned_driver_advance: string|null,
     *     diesel_litres_variance: string|null,
     *     diesel_amount_variance: string|null,
     *     revenue_per_km: string|null,
     *     expense_per_km: string|null,
     *     profit_per_km: string|null,
     *     diesel_expected_vs_actual_available: bool
     * }
     */
    public function profitSummary(Trip $trip): array
    {
        $lrs = LorryReceipt::query()
            ->where('company_id', $trip->company_id)
            ->whereNull('deleted_at')
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->where(function ($query) use ($trip): void {
                $query->where('trip_id', $trip->id)
                    ->orWhere('id', $trip->lorry_receipt_id);
            })
            ->get(['id', 'freight_total', 'additional_charges_total']);

        $agreed = '0.00';
        $charges = '0.00';
        foreach ($lrs as $lr) {
            $agreed = bcadd($agreed, $this->storedDecimal($lr->freight_total), 2);
            $charges = bcadd($charges, $this->storedDecimal($lr->additional_charges_total), 2);
        }
        $agreed = $this->money($agreed);
        $charges = $this->money($charges);

        $expenses = TripExpense::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->get();

        $diesel = bcadd('0', '0', 2);
        $other = bcadd('0', '0', 2);
        $dieselLitres = bcadd('0', '0', 3);
        $plannedLitres = bcadd('0', '0', 3);
        $plannedAmount = bcadd('0', '0', 2);
        $hasExpensePlannedDiesel = false;

        foreach ($expenses as $expense) {
            if ($expense->is_diesel) {
                $diesel = bcadd($diesel, $this->storedDecimal($expense->amount), 2);
                if ($expense->diesel_litres !== null) {
                    $dieselLitres = bcadd($dieselLitres, $this->storedDecimal($expense->diesel_litres, 3), 3);
                }
                if ($expense->planned_diesel_quantity !== null) {
                    $hasExpensePlannedDiesel = true;
                    $plannedLitres = bcadd(
                        $plannedLitres,
                        $this->storedDecimal($expense->planned_diesel_quantity, 3),
                        3,
                    );
                }
                if ($expense->planned_diesel_amount !== null) {
                    $hasExpensePlannedDiesel = true;
                    $plannedAmount = bcadd(
                        $plannedAmount,
                        $this->storedDecimal($expense->planned_diesel_amount),
                        2,
                    );
                }
            } else {
                $other = bcadd($other, $this->storedDecimal($expense->amount), 2);
            }
        }

        // Fall back to Bilty Trip planning diesel budgets when individual fills have no planned figures.
        $hasTripPlannedDiesel = ! $hasExpensePlannedDiesel
            && ($trip->planned_diesel_liters !== null || $trip->diesel_budget !== null);
        if ($hasTripPlannedDiesel) {
            if ($trip->planned_diesel_liters !== null) {
                $plannedLitres = $this->storedDecimal($trip->planned_diesel_liters, 3);
            }
            if ($trip->diesel_budget !== null) {
                $plannedAmount = $this->storedDecimal($trip->diesel_budget, 2);
            } elseif ($trip->planned_diesel_liters !== null && $trip->diesel_rate_per_liter !== null) {
                $plannedAmount = bcmul(
                    $this->storedDecimal($trip->planned_diesel_liters, 3),
                    $this->storedDecimal($trip->diesel_rate_per_liter, 2),
                    2,
                );
            }
        }
        $hasPlannedDiesel = $hasExpensePlannedDiesel || $hasTripPlannedDiesel;

        $maintenanceCost = '0.00';
        if (Schema::hasTable('vehicle_maintenance_records')) {
            $maintSum = VehicleMaintenanceRecord::query()
                ->where('company_id', $trip->company_id)
                ->where('trip_id', $trip->id)
                ->whereNull('job_card_id')
                ->where('status', '!=', 'cancelled')
                ->whereNull('deleted_at')
                ->sum('total_cost');
            $maintenanceCost = $this->storedDecimal((string) $maintSum, 2);
        }
        if (Schema::hasTable('job_cards')) {
            $jcSum = JobCard::query()
                ->where('company_id', $trip->company_id)
                ->where('trip_id', $trip->id)
                ->where('status', '!=', 'cancelled')
                ->whereNull('deleted_at')
                ->sum('actual_total_cost');
            $maintenanceCost = bcadd($maintenanceCost, $this->storedDecimal((string) $jcSum, 2), 2);
        }

        $totalExpenses = bcadd(bcadd($diesel, $other, 2), $maintenanceCost, 2);
        $revenue = bcadd($agreed, $charges, 2);
        $profit = bcsub($revenue, $totalExpenses, 2);

        $distance = $trip->trip_distance !== null
            ? $this->storedDecimal($trip->trip_distance, 1)
            : null;
        $expectedDistance = $trip->expected_distance !== null
            ? $this->storedDecimal($trip->expected_distance, 1)
            : null;
        $plannedMileage = $trip->planned_mileage_km_per_liter !== null
            ? $this->storedDecimal($trip->planned_mileage_km_per_liter, 2)
            : null;
        $plannedDriverAdvance = $trip->planned_driver_advance !== null
            ? $this->storedDecimal($trip->planned_driver_advance, 2)
            : null;

        $mileage = null;
        $mileageLabel = 'Not Available';
        if (
            $trip->status === TripStatus::Completed
            && $distance !== null
            && bccomp($dieselLitres, '0.000', 3) === 1
        ) {
            $mileage = bcdiv($distance, $dieselLitres, 3);
            $mileageLabel = $mileage.' km/L';
        }

        $mileageVariance = ($mileage !== null && $plannedMileage !== null)
            ? bcsub($mileage, $plannedMileage, 2)
            : null;

        $revenuePerKm = null;
        $expensePerKm = null;
        $profitPerKm = null;
        if ($distance !== null && bccomp($distance, '0.0', 1) === 1) {
            $revenuePerKm = bcdiv($revenue, $distance, 2);
            $expensePerKm = bcdiv($totalExpenses, $distance, 2);
            $profitPerKm = bcdiv($profit, $distance, 2);
        }

        $litresVariance = null;
        $amountVariance = null;
        if ($hasPlannedDiesel) {
            $litresVariance = bcsub($dieselLitres, $plannedLitres, 3);
            $amountVariance = bcsub($diesel, $plannedAmount, 2);
        }

        return [
            'agreed_freight' => $agreed,
            'additional_charges' => $charges,
            'diesel_cost' => $diesel,
            'other_expenses' => $other,
            'maintenance_expenses' => $maintenanceCost,
            'total_expenses' => $totalExpenses,
            'trip_profit' => $profit,
            'trip_mileage' => $mileage,
            'trip_mileage_label' => $mileageLabel,
            'total_revenue' => $revenue,
            'trip_distance' => $distance,
            'expected_distance' => $expectedDistance,
            'diesel_litres_total' => $dieselLitres,
            'planned_diesel_litres' => $hasPlannedDiesel ? $plannedLitres : null,
            'planned_diesel_amount' => $hasPlannedDiesel ? $plannedAmount : null,
            'planned_mileage_km_per_liter' => $plannedMileage,
            'mileage_variance' => $mileageVariance,
            'planned_driver_advance' => $plannedDriverAdvance,
            'diesel_litres_variance' => $litresVariance,
            'diesel_amount_variance' => $amountVariance,
            'revenue_per_km' => $revenuePerKm,
            'expense_per_km' => $expensePerKm,
            'profit_per_km' => $profitPerKm,
            'diesel_expected_vs_actual_available' => $hasPlannedDiesel,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizePayload(Company $company, Branch $branch, array $payload, ?string $currentCategoryId = null): array
    {
        $categoryId = (string) ($payload['expense_category_id'] ?? '');
        $category = $this->resolveExpenseCategory($company, $categoryId, $currentCategoryId);
        $isDiesel = $this->expenseIsDiesel($category, (bool) ($payload['is_diesel'] ?? false));

        $date = trim((string) ($payload['expense_date'] ?? ''));
        if ($date === '') {
            throw ValidationException::withMessages(['expense_date' => 'Expense date is required.']);
        }
        try {
            $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsedDate === null) {
                throw ValidationException::withMessages(['expense_date' => 'Expense date must be a valid YYYY-MM-DD date.']);
            }
            $date = $parsedDate->toDateString();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages(['expense_date' => 'Expense date must be a valid YYYY-MM-DD date.']);
        }

        $isCreditPayable = (bool) ($payload['is_credit_payable'] ?? false);
        $vendorPartyId = filled($payload['vendor_party_id'] ?? null)
            ? (string) $payload['vendor_party_id']
            : null;
        if ($isCreditPayable && $vendorPartyId === null) {
            throw ValidationException::withMessages([
                'vendor_party_id' => 'Vendor is required for credit payable expenses.',
            ]);
        }
        if ($vendorPartyId !== null) {
            $this->assertVendorParty($company, $vendorPartyId);
        }

        $paymentModeId = $isCreditPayable
            ? null
            : (filled($payload['payment_mode_id'] ?? null) ? (string) $payload['payment_mode_id'] : null);
        if ($paymentModeId !== null && ! PaymentMode::query()->whereKey($paymentModeId)->exists()) {
            throw ValidationException::withMessages(['payment_mode_id' => 'Payment mode is invalid.']);
        }

        $paidFromId = $isCreditPayable
            ? null
            : (filled($payload['paid_from_bank_cash_account_id'] ?? null)
                ? (string) $payload['paid_from_bank_cash_account_id']
                : null);
        if ($paidFromId !== null) {
            $account = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->whereKey($paidFromId)
                ->whereNull('deleted_at')
                ->first();
            if ($account === null) {
                throw ValidationException::withMessages([
                    'paid_from_bank_cash_account_id' => 'Bank/Cash account is not available.',
                ]);
            }
            if ($account->branch_id !== null && $account->branch_id !== $branch->id) {
                throw ValidationException::withMessages([
                    'paid_from_bank_cash_account_id' => 'Bank/Cash account is not visible in this branch.',
                ]);
            }
        }

        $remarks = filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null;

        if ($isDiesel) {
            $litres = $this->requirePositive($payload['diesel_litres'] ?? null, 'diesel_litres', 3);
            $rate = $this->requirePositive($payload['diesel_rate_per_litre'] ?? null, 'diesel_rate_per_litre', 4);
            $odometer = $this->optionalNonNegative($payload['diesel_odometer'] ?? null, 'diesel_odometer', 1);
            $amount = $this->money(bcmul($litres, $rate, 6));

            $plannedQty = $this->optionalNonNegative($payload['planned_diesel_quantity'] ?? null, 'planned_diesel_quantity', 3);
            $plannedRate = $this->optionalNonNegative($payload['planned_diesel_rate'] ?? null, 'planned_diesel_rate', 4);
            $plannedAmount = null;
            if ($plannedQty !== null && $plannedRate !== null) {
                $plannedAmount = $this->money(bcmul($plannedQty, $plannedRate, 6));
            }
            $plannedEfficiency = $this->optionalNonNegative($payload['planned_efficiency'] ?? null, 'planned_efficiency', 3);

            return [
                'expense_category_id' => $categoryId,
                'expense_date' => $date,
                'amount' => $amount,
                'payment_mode_id' => $paymentModeId,
                'paid_from_bank_cash_account_id' => $paidFromId,
                'vendor_party_id' => $vendorPartyId,
                'is_credit_payable' => $isCreditPayable,
                'remarks' => $remarks,
                'is_diesel' => true,
                'diesel_litres' => $litres,
                'diesel_rate_per_litre' => $rate,
                'diesel_odometer' => $odometer,
                'planned_diesel_quantity' => $plannedQty,
                'planned_diesel_rate' => $plannedRate,
                'planned_diesel_amount' => $plannedAmount,
                'planned_efficiency' => $plannedEfficiency,
            ];
        }

        $amount = $this->requirePositive($payload['amount'] ?? null, 'amount', 2);

        return [
            'expense_category_id' => $categoryId,
            'expense_date' => $date,
            'amount' => $amount,
            'payment_mode_id' => $paymentModeId,
            'paid_from_bank_cash_account_id' => $paidFromId,
            'vendor_party_id' => $vendorPartyId,
            'is_credit_payable' => $isCreditPayable,
            'remarks' => $remarks,
            'is_diesel' => false,
            'diesel_litres' => null,
            'diesel_rate_per_litre' => null,
            'diesel_odometer' => null,
            'planned_diesel_quantity' => null,
            'planned_diesel_rate' => null,
            'planned_diesel_amount' => null,
            'planned_efficiency' => null,
        ];
    }

    /**
     * Unchanged diesel inputs keep the stored amount, such as a billed statement amount.
     *
     * @param  array<string, mixed>  $normalized
     */
    private function keepsDieselQuantityAndRate(TripExpense $row, array $normalized): bool
    {
        return (bool) $row->is_diesel
            && $normalized['is_diesel'] === true
            && $row->diesel_litres !== null
            && $row->diesel_rate_per_litre !== null
            && bccomp($this->storedDecimal($row->diesel_litres, 3), $this->storedDecimal($normalized['diesel_litres'], 3), 3) === 0
            && bccomp($this->storedDecimal($row->diesel_rate_per_litre, 4), $this->storedDecimal($normalized['diesel_rate_per_litre'], 4), 4) === 0;
    }

    private function assertVendorParty(Company $company, string $partyId): void
    {
        $party = Party::query()
            ->whereKey($partyId)
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                'vendor_party_id' => 'Selected vendor is not available.',
            ]);
        }

        $hasVendorRole = PartyRole::query()
            ->where('party_id', $party->id)
            ->whereIn('role', [
                PartyRoleType::GeneralVendor->value,
                PartyRoleType::PumpVendor->value,
                PartyRoleType::Transporter->value,
            ])
            ->exists();

        if (! $hasVendorRole) {
            throw ValidationException::withMessages([
                'vendor_party_id' => 'Selected party must carry a vendor or transporter role.',
            ]);
        }
    }

    private function resolveExpenseCategory(Company $company, string $categoryId, ?string $currentCategoryId = null): OwnerCatalogueItem
    {
        $category = $categoryId === ''
            ? null
            : OwnerCatalogueItem::withTrashed()
                ->whereKey($categoryId)
                ->where('owner_user_id', $company->owner_user_id)
                ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
                ->first();

        $keepsHistoricalCategory = $currentCategoryId !== null && $categoryId === $currentCategoryId;
        $selectable = $category !== null
            && ! $category->trashed()
            && $category->is_active;

        if ($category === null || (! $selectable && ! $keepsHistoricalCategory)) {
            throw ValidationException::withMessages([
                'expense_category_id' => 'Expense category is not available.',
            ]);
        }

        return $category;
    }

    private function expenseIsDiesel(OwnerCatalogueItem $category, bool $requested): bool
    {
        $protected = ProtectedExpenseCategory::tryFrom((string) $category->system_key)
            ?? ProtectedExpenseCategory::fromDisplayName((string) $category->name);

        // Protected Fuel may be plain amount or litres×rate via the diesel toggle.
        if ($protected === ProtectedExpenseCategory::Fuel) {
            return $requested;
        }

        // Other protected categories (e.g. RTO) cannot be recorded as diesel.
        if ($protected !== null && $requested) {
            throw ValidationException::withMessages([
                'is_diesel' => 'Consider as Diesel Expense is only available for the Fuel category.',
            ]);
        }

        if ($protected !== null) {
            return false;
        }

        // Unprotected custom categories may still opt into diesel tracking (API / legacy fixtures).
        return $requested;
    }

    private function assertCanEdit(Trip $trip, User $actor): void
    {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to manage trip expenses.');
        }
    }

    private function assertTripAllowsExpenses(Trip $trip): void
    {
        if ($trip->status === TripStatus::Cancelled) {
            throw new TripDomainException('Cannot change expenses on a cancelled Trip.');
        }
    }

    private function assertExpenseDateInTripWindow(Trip $trip, Company $company, string $expenseDate): void
    {
        $timezone = $this->companyTimezone($company);
        $trip->loadMissing('lorryReceipt');

        $startDate = $this->tripExpenseStartBusinessDate($trip, $timezone);
        if ($startDate !== null && $expenseDate < $startDate) {
            throw ValidationException::withMessages([
                'expense_date' => "Expense date cannot be earlier than Trip departure date ({$startDate}).",
            ]);
        }

        $endDate = $this->tripExpenseEndBusinessDate($trip, $timezone);
        if ($endDate !== null && $expenseDate > $endDate) {
            throw ValidationException::withMessages([
                'expense_date' => "Expense date cannot be later than Trip arrival date ({$endDate}).",
            ]);
        }
    }

    /**
     * Business date of an event, kept inside the Trip's allowed expense window.
     */
    public function expenseDateFor(Trip $trip, Company $company, CarbonImmutable $occurredAt): string
    {
        $timezone = $this->companyTimezone($company);
        $trip->loadMissing('lorryReceipt');

        $date = $occurredAt->timezone($timezone)->toDateString();
        $start = $this->tripExpenseStartBusinessDate($trip, $timezone);
        $end = $this->tripExpenseEndBusinessDate($trip, $timezone);

        if ($start !== null && $date < $start) {
            return $start;
        }

        return $end !== null && $date > $end ? $end : $date;
    }

    private function companyTimezone(Company $company): string
    {
        return filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';
    }

    private function tripExpenseStartBusinessDate(Trip $trip, string $timezone): ?string
    {
        if ($trip->lorryReceipt?->lr_date !== null) {
            return $trip->lorryReceipt->lr_date->toDateString();
        }

        if ($trip->departure_at !== null) {
            return CarbonImmutable::instance($trip->departure_at)->timezone($timezone)->toDateString();
        }

        if ($trip->start_at !== null) {
            return CarbonImmutable::instance($trip->start_at)->timezone($timezone)->toDateString();
        }

        return null;
    }

    private function tripExpenseEndBusinessDate(Trip $trip, string $timezone): ?string
    {
        if ($trip->actual_arrival_at === null) {
            return null;
        }

        return CarbonImmutable::instance($trip->actual_arrival_at)->timezone($timezone)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function assertDieselOdometerInTripRange(Trip $trip, array $normalized): void
    {
        if (! (bool) ($normalized['is_diesel'] ?? false)) {
            return;
        }

        $odometer = $normalized['diesel_odometer'] ?? null;
        if (! is_numeric($odometer)) {
            return;
        }

        $odometerStr = $this->storedDecimal($odometer, 1);

        if ($trip->starting_odometer !== null) {
            $starting = $this->storedDecimal($trip->starting_odometer, 1);
            if (bccomp($odometerStr, $starting, 1) === -1) {
                throw ValidationException::withMessages([
                    'diesel_odometer' => "Diesel odometer cannot be less than Trip starting odometer ({$starting}).",
                ]);
            }
        }

        if ($trip->ending_odometer !== null) {
            $ending = $this->storedDecimal($trip->ending_odometer, 1);
            if (bccomp($odometerStr, $ending, 1) === 1) {
                throw ValidationException::withMessages([
                    'diesel_odometer' => "Diesel odometer cannot be greater than Trip ending odometer ({$ending}).",
                ]);
            }
        }
    }

    /**
     * @return numeric-string
     */
    private function requirePositive(mixed $value, string $field, int $scale): string
    {
        $normalized = $this->requireDecimal($value, $field, $scale);
        if (bccomp($normalized, $this->zero($scale), $scale) !== 1) {
            throw ValidationException::withMessages([$field => 'Value must be greater than zero.']);
        }

        return $normalized;
    }

    /**
     * @return numeric-string
     */
    private function requireNonNegative(mixed $value, string $field, int $scale): string
    {
        $normalized = $this->requireDecimal($value, $field, $scale);
        if (bccomp($normalized, $this->zero($scale), $scale) === -1) {
            throw ValidationException::withMessages([$field => 'Value cannot be negative.']);
        }

        return $normalized;
    }

    /**
     * @return numeric-string|null
     */
    private function optionalNonNegative(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->requireNonNegative($value, $field, $scale);
    }

    /**
     * @return numeric-string
     */
    private function requireDecimal(mixed $value, string $field, int $scale): string
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'A valid number is required.']);
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private function money(string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function zero(int $scale): string
    {
        return bcadd('0', '0', $scale);
    }

    /**
     * @return numeric-string
     */
    private function storedDecimal(mixed $value, int $scale = 2): string
    {
        if (! is_numeric($value)) {
            throw new TripDomainException('Stored decimal value is not numeric.');
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }
}
