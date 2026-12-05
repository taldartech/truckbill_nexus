<?php

namespace App\Console\Commands\Subscription;

use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardRegister;
use App\Models\PartloadMainChallan;
use App\Models\TransporterVoucher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Read-only dry-run: companies with operational feature records that lack the
 * corresponding purchased feature add-on under the corrected entitlement rules.
 * Never deletes, activates, charges, or reverses financials.
 */
#[Signature('subscription:audit-historical-feature-entitlements {--json : Emit JSON instead of a table}')]
#[Description('Dry-run audit of historical feature records without matching purchased add-ons')]
class AuditHistoricalFeatureEntitlementsCommand extends Command
{
    public function handle(CoreModuleEntitlementResolver $modules): int
    {
        $rows = [];

        Company::query()
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->each(function (Company $company) use ($modules, &$rows): void {
                $active = $modules->activeAddonCodes($company);
                $hasHire = in_array('lorry_hire_voucher', $active, true);
                $hasInvoice = in_array('invoice', $active, true);
                $hasChallan = in_array('challan_main_challan', $active, true);
                $hasInward = in_array('inward_dr', $active, true);

                $checks = [
                    ['feature' => 'lorry_hire', 'addon' => 'lorry_hire_voucher', 'entitled' => $hasHire, 'count' => LorryHire::query()->where('company_id', $company->id)->count()],
                    ['feature' => 'transporter_voucher', 'addon' => 'lorry_hire_voucher', 'entitled' => $hasHire, 'count' => TransporterVoucher::query()->where('company_id', $company->id)->count()],
                    ['feature' => 'broker_invoice', 'addon' => 'invoice', 'entitled' => $hasInvoice, 'count' => BrokerInvoice::query()->where('company_id', $company->id)->count()],
                    ['feature' => 'partload_challan', 'addon' => 'challan_main_challan', 'entitled' => $hasChallan, 'count' => PartloadChallan::query()->where('company_id', $company->id)->count()],
                    ['feature' => 'partload_main_challan', 'addon' => 'challan_main_challan', 'entitled' => $hasChallan, 'count' => PartloadMainChallan::query()->where('company_id', $company->id)->count()],
                    ['feature' => 'partload_inward', 'addon' => 'inward_dr', 'entitled' => $hasInward, 'count' => PartloadInwardRegister::query()->where('company_id', $company->id)->count()],
                    ['feature' => 'partload_delivery_receipt', 'addon' => 'inward_dr', 'entitled' => $hasInward, 'count' => PartloadDeliveryReceipt::query()->where('company_id', $company->id)->count()],
                ];

                foreach ($checks as $check) {
                    if ($check['entitled'] || $check['count'] === 0) {
                        continue;
                    }

                    $rows[] = [
                        'company_id' => $company->id,
                        'company_name' => $company->name,
                        'feature' => $check['feature'],
                        'required_addon' => $check['addon'],
                        'record_count' => $check['count'],
                        'review' => 'PO review — do not auto-delete or activate unpaid add-ons',
                    ];
                }
            });

        if ($this->option('json')) {
            $payload = json_encode(['mismatches' => $rows, 'count' => count($rows)], JSON_PRETTY_PRINT);
            if ($payload === false) {
                $this->error('Unable to encode historical entitlement audit as JSON.');

                return self::FAILURE;
            }
            $this->line($payload);

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->info('No historical entitlement mismatches found.');

            return self::SUCCESS;
        }

        $this->warn(count($rows).' mismatch group(s) require Product Owner review:');
        $this->table(
            ['Company', 'Feature', 'Required add-on', 'Records', 'Action'],
            array_map(static fn (array $row): array => [
                $row['company_name'],
                $row['feature'],
                $row['required_addon'],
                (string) $row['record_count'],
                $row['review'],
            ], $rows),
        );

        return self::SUCCESS;
    }
}
