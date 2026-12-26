<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\Demo\DemoBrokerSeeder;
use Database\Seeders\Demo\DemoComplianceSeeder;
use Database\Seeders\Demo\DemoFinanceSeeder;
use Database\Seeders\Demo\DemoMasterSeeder;
use Database\Seeders\Demo\DemoOwnFleetSeeder;
use Database\Seeders\Demo\DemoPartloadSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DemoTwoMonthDashboardSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedAll();
    }

    /**
     * Run all 6 demo seeders in dependency order and return the combined summary.
     */
    public function seedAll(bool $reset = false): array
    {
        if ($reset) {
            $this->reset();
        }

        $masterContext = app(DemoMasterSeeder::class)->seedDemoMasters();
        $ownFleetRecords = app(DemoOwnFleetSeeder::class)->run($masterContext);
        $brokerRecords = app(DemoBrokerSeeder::class)->runWithContext($masterContext);
        $partloadRecords = app(DemoPartloadSeeder::class)->run($masterContext);

        $operationalRecords = [
            'ownfleet' => $ownFleetRecords,
            'broker' => $brokerRecords,
            'partload' => $partloadRecords,
        ];

        $financeRecords = app(DemoFinanceSeeder::class)->seed($masterContext, $operationalRecords);
        $complianceRecords = app(DemoComplianceSeeder::class)->run($masterContext);

        return [
            'master' => $masterContext,
            'ownfleet' => $ownFleetRecords,
            'broker' => $brokerRecords,
            'partload' => $partloadRecords,
            'finance' => $financeRecords,
            'compliance' => $complianceRecords,
        ];
    }

    /**
     * Alias for cleanup() to reset all demo records.
     */
    public function reset(): void
    {
        $this->cleanup();
    }

    /**
     * Remove all demo companies, their scoped records, and demo users.
     */
    public function cleanup(): void
    {
        $demoUsers = User::withTrashed()
            ->where('email', 'like', '%@demo.truckbill.test')
            ->get();

        $companyIds = Company::withTrashed()
            ->whereIn('owner_user_id', $demoUsers->pluck('id'))
            ->pluck('id')
            ->all();

        if (! empty($companyIds)) {
            $tables = [
                'broker_invoice_payments',
                'broker_invoice_items',
                'broker_invoices',
                'transporter_voucher_items',
                'transporter_vouchers',
                'lorry_hire_advances',
                'lorry_hires',
                'partload_delivery_receipts',
                'partload_inward_register_lines',
                'partload_inward_registers',
                'partload_main_challans',
                'partload_challans',
                'trip_expenses',
                'trips',
                'lorry_receipts',
                'vehicle_documents',
                'vehicle_document_types',
                'vehicle_service_schedules',
                'vehicle_maintenance_records',
                'tyres',
                'bank_accounts',
                'goods',
                'drivers',
                'vehicles',
                'transporters',
                'customers',
                'stations',
                'branch_assignments',
                'branch_user',
                'company_memberships',
                'branches',
                'company_subscriptions',
            ];

            Schema::disableForeignKeyConstraints();
            try {
                foreach ($tables as $table) {
                    if (Schema::hasTable($table) && Schema::hasColumn($table, 'company_id')) {
                        DB::table($table)->whereIn('company_id', $companyIds)->delete();
                    }
                }
                Company::query()->whereIn('id', $companyIds)->forceDelete();
                if ($demoUsers->isNotEmpty()) {
                    User::query()->whereIn('id', $demoUsers->pluck('id'))->forceDelete();
                }
            } finally {
                Schema::enableForeignKeyConstraints();
            }
        } elseif ($demoUsers->isNotEmpty()) {
            Schema::disableForeignKeyConstraints();
            try {
                User::query()->whereIn('id', $demoUsers->pluck('id'))->forceDelete();
            } finally {
                Schema::enableForeignKeyConstraints();
            }
        }
    }
}
