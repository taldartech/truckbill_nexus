<?php

namespace App\Domains\Accounting;

use App\Domains\Accounting\Enums\AccountNature;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\GlLedger;
use App\Support\Audit\AuditedTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeds a minimal transport-oriented Chart of Accounts for a company.
 */
final class ChartOfAccountsBootstrapService
{
    public function __construct(
        private readonly AuditedTransaction $audited = new AuditedTransaction,
    ) {}

    /**
     * @return array{groups: int, ledgers: int}
     */
    public function ensureDefaults(Company $company): array
    {
        return $this->audited->run(function () use ($company): array {
            $now = now();
            /** @var array<string, string> $groupIdsByName */
            $groupIdsByName = AccountGroup::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->pluck('id', 'name')
                ->all();

            /** @var array<string, string> $existingLedgers */
            $existingLedgers = GlLedger::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->pluck('id', 'name')
                ->all();

            $newGroups = [];
            $newLedgers = [];

            foreach ($this->defaultTree() as $groupDef) {
                $groupId = $groupIdsByName[$groupDef['name']] ?? null;

                if ($groupId === null) {
                    $groupId = (string) Str::uuid();
                    $groupIdsByName[$groupDef['name']] = $groupId;
                    $newGroups[] = [
                        'id' => $groupId,
                        'company_id' => $company->id,
                        'parent_id' => null,
                        'name' => $groupDef['name'],
                        'nature' => $groupDef['nature']->value,
                        'sort_order' => $groupDef['sort_order'],
                        'is_system' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach ($groupDef['ledgers'] as $ledgerName) {
                    if (isset($existingLedgers[$ledgerName])) {
                        continue;
                    }

                    $ledgerId = (string) Str::uuid();
                    $existingLedgers[$ledgerName] = $ledgerId;
                    $newLedgers[] = [
                        'id' => $ledgerId,
                        'company_id' => $company->id,
                        'account_group_id' => $groupId,
                        'name' => $ledgerName,
                        'nature' => $groupDef['nature']->value,
                        'is_system' => true,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if ($newGroups !== []) {
                DB::table('account_groups')->insert($newGroups);
            }

            if ($newLedgers !== []) {
                DB::table('gl_ledgers')->insert($newLedgers);
            }

            return [
                'groups' => count($newGroups),
                'ledgers' => count($newLedgers),
            ];
        });
    }

    /**
     * @return list<array{name: string, nature: AccountNature, sort_order: int, ledgers: list<string>}>
     */
    private function defaultTree(): array
    {
        return [
            [
                'name' => 'Cash-in-Hand',
                'nature' => AccountNature::Asset,
                'sort_order' => 10,
                'ledgers' => ['Cash'],
            ],
            [
                'name' => 'Bank Accounts',
                'nature' => AccountNature::Asset,
                'sort_order' => 20,
                'ledgers' => ['Bank'],
            ],
            [
                'name' => 'Sundry Debtors',
                'nature' => AccountNature::Asset,
                'sort_order' => 30,
                'ledgers' => ['Customer Receivables'],
            ],
            [
                'name' => 'Stock-in-Hand',
                'nature' => AccountNature::Asset,
                'sort_order' => 35,
                'ledgers' => ['Spare Parts Inventory'],
            ],
            [
                'name' => 'Loans and Advances (Asset)',
                'nature' => AccountNature::Asset,
                'sort_order' => 40,
                'ledgers' => ['Transporter Advances', 'Driver Advances', 'Vendor Advances'],
            ],
            [
                'name' => 'Duties & Taxes',
                'nature' => AccountNature::Liability,
                'sort_order' => 50,
                'ledgers' => ['Output CGST', 'Output SGST', 'Output IGST', 'Input CGST', 'Input SGST', 'Input IGST', 'TDS Payable', 'TDS Receivable'],
            ],
            [
                'name' => 'Sundry Creditors',
                'nature' => AccountNature::Liability,
                'sort_order' => 60,
                'ledgers' => ['Transporter Payables', 'Vendor Payables', 'Driver Payables'],
            ],
            [
                'name' => 'Current Liabilities',
                'nature' => AccountNature::Liability,
                'sort_order' => 70,
                'ledgers' => ['Customer Advances'],
            ],
            [
                'name' => 'Direct Incomes',
                'nature' => AccountNature::Income,
                'sort_order' => 80,
                'ledgers' => ['Freight Income'],
            ],
            [
                'name' => 'Indirect Incomes',
                'nature' => AccountNature::Income,
                'sort_order' => 85,
                'ledgers' => ['Asset Disposal & Scrap Recovery', 'Round Off'],
            ],
            [
                'name' => 'Direct Expenses',
                'nature' => AccountNature::Expense,
                'sort_order' => 90,
                'ledgers' => [
                    'Transporter Freight Expense',
                    'Diesel Expenses',
                    'Driver Expenses',
                    'Toll and FASTag Expenses',
                    'Loading and Unloading Expenses',
                    'Vehicle Expenses',
                    'Vehicle Maintenance Expense',
                    'Stock Adjustment & Write-off',
                ],
            ],
            [
                'name' => 'Indirect Expenses',
                'nature' => AccountNature::Expense,
                'sort_order' => 95,
                'ledgers' => ['Software Subscription Expense', 'General Business Expenses'],
            ],
            [
                'name' => 'Capital Account',
                'nature' => AccountNature::Equity,
                'sort_order' => 100,
                'ledgers' => ['Capital', 'Retained Earnings'],
            ],
        ];
    }
}
