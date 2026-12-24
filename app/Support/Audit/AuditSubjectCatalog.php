<?php

namespace App\Support\Audit;

use App\Models\Battery;
use App\Models\BrokerInvoice;
use App\Models\FleetAssetCatalogue;
use App\Models\FleetStore;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseReturn;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\PlatformBillingProfile;
use App\Models\Role;
use App\Models\SparePart;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionLifecyclePolicy;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPricingPolicy;
use App\Models\SubscriptionPromoCode;
use App\Models\SubscriptionTaxSetting;
use App\Models\TransporterVoucher;
use App\Models\Tyre;
use App\Models\TyreFitment;
use App\Models\Vehicle;
use App\Models\VendorExpensePayment;
use App\Support\Audit\Harness\AuditHarnessRecord;
use Illuminate\Support\Str;

/**
 * Maps audit subject_type values to module / submodule labels and extracts
 * human record numbers from before/after payloads when present.
 */
final class AuditSubjectCatalog
{
    /**
     * @var array<string, array{module: string, submodule: string, number_keys: list<string>}>
     */
    private const MAP = [
        'lorry_receipt' => ['module' => 'broker', 'submodule' => 'lorry_receipt', 'number_keys' => ['lr_number', 'number']],
        'partload_bilty' => ['module' => 'partload', 'submodule' => 'bilty', 'number_keys' => ['lr_number', 'bilty_number', 'number']],
        'lorry_hire' => ['module' => 'broker', 'submodule' => 'lorry_hire', 'number_keys' => ['hire_number', 'number']],
        'freight_booking' => ['module' => 'broker', 'submodule' => 'lorry_hire', 'number_keys' => ['hire_number', 'number']],
        'transporter_voucher' => ['module' => 'broker', 'submodule' => 'voucher', 'number_keys' => ['voucher_number', 'number']],
        'voucher_payment' => ['module' => 'broker', 'submodule' => 'voucher', 'number_keys' => ['voucher_number', 'number']],
        'broker_invoice' => ['module' => 'broker', 'submodule' => 'invoice', 'number_keys' => ['invoice_number', 'number']],
        'trip_invoice' => ['module' => 'own_fleet', 'submodule' => 'trip_invoice', 'number_keys' => ['invoice_number', 'number']],
        'enquiry' => ['module' => 'broker', 'submodule' => 'enquiry', 'number_keys' => ['enquiry_number', 'number']],
        'partload_challan' => ['module' => 'partload', 'submodule' => 'challan', 'number_keys' => ['challan_number', 'number']],
        'partload_main_challan' => ['module' => 'partload', 'submodule' => 'main_challan', 'number_keys' => ['challan_number', 'main_challan_number', 'number']],
        'partload_delivery_receipt' => ['module' => 'partload', 'submodule' => 'delivery_receipt', 'number_keys' => ['receipt_number', 'delivery_receipt_number', 'number']],
        'partload_invoice' => ['module' => 'partload', 'submodule' => 'invoice', 'number_keys' => ['invoice_number', 'number']],
        'party' => ['module' => 'masters', 'submodule' => 'party', 'number_keys' => ['code', 'party_code', 'name']],
        'payment_intent' => ['module' => 'subscription', 'submodule' => 'payment', 'number_keys' => ['intent_id', 'razorpay_order_id', 'id']],
        'subscription_invoice' => ['module' => 'subscription', 'submodule' => 'invoice', 'number_keys' => ['invoice_number', 'number']],
        'company_subscription' => ['module' => 'subscription', 'submodule' => 'contract', 'number_keys' => ['subscription_number', 'id']],
        'company_subscription_trial' => ['module' => 'subscription', 'submodule' => 'trial', 'number_keys' => ['id']],
        'subscription_change_proposal' => ['module' => 'subscription', 'submodule' => 'change_proposal', 'number_keys' => ['id']],
        'direct_payment_receipt' => ['module' => 'subscription', 'submodule' => 'direct_payment', 'number_keys' => ['receipt_number', 'number']],
        'subscription_invoice_payment' => ['module' => 'subscription', 'submodule' => 'invoice_payment', 'number_keys' => ['transaction_reference', 'id']],
        'subscription_pre_invoice' => ['module' => 'subscription', 'submodule' => 'pre_invoice', 'number_keys' => ['pre_invoice_number', 'number']],
        'subscription_pre_invoice_payment' => ['module' => 'subscription', 'submodule' => 'pre_invoice_payment', 'number_keys' => ['transaction_reference', 'id']],
        'support_ticket' => ['module' => 'support', 'submodule' => 'ticket', 'number_keys' => ['ticket_number', 'number']],
    ];

    /**
     * @var array<class-string, array{module: string, submodule: string, number_keys: list<string>}>
     */
    private const CLASS_MAP = [
        LorryReceipt::class => ['module' => 'broker', 'submodule' => 'lorry_receipt', 'number_keys' => ['lr_number', 'number']],
        LorryHire::class => ['module' => 'broker', 'submodule' => 'lorry_hire', 'number_keys' => ['hire_number', 'number']],
        TransporterVoucher::class => ['module' => 'broker', 'submodule' => 'voucher', 'number_keys' => ['voucher_number', 'number']],
        BrokerInvoice::class => ['module' => 'broker', 'submodule' => 'invoice', 'number_keys' => ['invoice_number', 'number']],
        Party::class => ['module' => 'masters', 'submodule' => 'party', 'number_keys' => ['code', 'party_code', 'name']],
        Vehicle::class => ['module' => 'masters', 'submodule' => 'vehicle', 'number_keys' => ['registration_number', 'number']],
        Role::class => ['module' => 'platform', 'submodule' => 'rbac', 'number_keys' => ['name', 'slug']],
        PlatformBillingProfile::class => ['module' => 'platform', 'submodule' => 'billing_profile', 'number_keys' => ['name', 'id']],
        SubscriptionTaxSetting::class => ['module' => 'platform', 'submodule' => 'tax_setting', 'number_keys' => ['id']],
        SubscriptionPlan::class => ['module' => 'subscription', 'submodule' => 'plan', 'number_keys' => ['code', 'name']],
        SubscriptionAddon::class => ['module' => 'subscription', 'submodule' => 'addon', 'number_keys' => ['code', 'name']],
        SubscriptionBillingPeriod::class => ['module' => 'subscription', 'submodule' => 'billing_period', 'number_keys' => ['code', 'name']],
        SubscriptionCatalogueVersion::class => ['module' => 'subscription', 'submodule' => 'catalogue_version', 'number_keys' => ['version', 'id']],
        SubscriptionDiscountRule::class => ['module' => 'subscription', 'submodule' => 'discount_rule', 'number_keys' => ['name', 'id']],
        SubscriptionIncludedCapacityRule::class => ['module' => 'subscription', 'submodule' => 'capacity_rule', 'number_keys' => ['id']],
        SubscriptionLifecyclePolicy::class => ['module' => 'subscription', 'submodule' => 'lifecycle_policy', 'number_keys' => ['id']],
        SubscriptionPricingPolicy::class => ['module' => 'subscription', 'submodule' => 'pricing_policy', 'number_keys' => ['id']],
        SubscriptionPromoCode::class => ['module' => 'subscription', 'submodule' => 'promo_code', 'number_keys' => ['code']],
        Tyre::class => ['module' => 'fleet', 'submodule' => 'tyre', 'number_keys' => ['serial_number', 'number']],
        TyreFitment::class => ['module' => 'fleet', 'submodule' => 'tyre_fitment', 'number_keys' => ['id']],
        Battery::class => ['module' => 'fleet', 'submodule' => 'battery', 'number_keys' => ['serial_number', 'number']],
        FleetAssetCatalogue::class => ['module' => 'fleet', 'submodule' => 'catalogue', 'number_keys' => ['name', 'code']],
        FleetStore::class => ['module' => 'fleet', 'submodule' => 'store', 'number_keys' => ['name', 'code']],
        SparePart::class => ['module' => 'fleet', 'submodule' => 'spare_part', 'number_keys' => ['sku', 'name']],
        InventoryPurchase::class => ['module' => 'fleet', 'submodule' => 'purchase', 'number_keys' => ['purchase_number', 'number']],
        InventoryPurchaseReturn::class => ['module' => 'fleet', 'submodule' => 'purchase_return', 'number_keys' => ['return_number', 'number']],
        StockAdjustment::class => ['module' => 'fleet', 'submodule' => 'stock_adjustment', 'number_keys' => ['adjustment_number', 'number']],
        StockTransfer::class => ['module' => 'fleet', 'submodule' => 'stock_transfer', 'number_keys' => ['transfer_number', 'number']],
        StockMovement::class => ['module' => 'fleet', 'submodule' => 'stock_movement', 'number_keys' => ['id']],
        VendorExpensePayment::class => ['module' => 'fleet', 'submodule' => 'vendor_payment', 'number_keys' => ['payment_number', 'number']],
        AuditHarnessRecord::class => ['module' => 'harness', 'submodule' => 'audit', 'number_keys' => ['name', 'id']],
    ];

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{module: string|null, submodule: string|null, record_number: string|null}
     */
    public function resolve(string $subjectType, ?array $before = null, ?array $after = null): array
    {
        $definition = $this->definitionFor($subjectType);

        if ($definition === null) {
            $basename = class_basename($subjectType);
            $snake = Str::snake($basename);

            return [
                'module' => $this->guessModule($subjectType),
                'submodule' => $snake !== '' ? $snake : null,
                'record_number' => $this->extractNumber(
                    ['number', 'code', 'name', 'id'],
                    $before,
                    $after,
                ),
            ];
        }

        return [
            'module' => $definition['module'],
            'submodule' => $definition['submodule'],
            'record_number' => $this->extractNumber($definition['number_keys'], $before, $after),
        ];
    }

    /**
     * @return list<array{value: string, label: string, module: string, submodule: string}>
     */
    public function subjectTypeOptions(): array
    {
        $options = [];

        foreach (self::MAP as $value => $meta) {
            $options[] = [
                'value' => $value,
                'label' => Str::headline($meta['submodule']),
                'module' => $meta['module'],
                'submodule' => $meta['submodule'],
            ];
        }

        foreach (self::CLASS_MAP as $class => $meta) {
            $options[] = [
                'value' => $class,
                'label' => class_basename($class),
                'module' => $meta['module'],
                'submodule' => $meta['submodule'],
            ];
        }

        usort($options, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * @return list<string>
     */
    public function moduleOptions(): array
    {
        $modules = [];

        foreach (array_merge(array_values(self::MAP), array_values(self::CLASS_MAP)) as $meta) {
            $modules[$meta['module']] = true;
        }

        $list = array_keys($modules);
        sort($list);

        return $list;
    }

    /**
     * @return list<string>
     */
    public function submoduleOptions(?string $module = null): array
    {
        $submodules = [];

        foreach (array_merge(array_values(self::MAP), array_values(self::CLASS_MAP)) as $meta) {
            if ($module !== null && $module !== '' && $meta['module'] !== $module) {
                continue;
            }
            $submodules[$meta['submodule']] = true;
        }

        $list = array_keys($submodules);
        sort($list);

        return $list;
    }

    /**
     * @return list<string>
     */
    public function aliasesForSubjectFilter(string $subjectType): array
    {
        $trimmed = trim($subjectType);
        if ($trimmed === '') {
            return [];
        }

        $aliases = [$trimmed];
        $definition = $this->definitionFor($trimmed);

        if ($definition !== null) {
            foreach (self::MAP as $alias => $meta) {
                if ($meta['module'] === $definition['module'] && $meta['submodule'] === $definition['submodule']) {
                    $aliases[] = $alias;
                }
            }
            foreach (self::CLASS_MAP as $class => $meta) {
                if ($meta['module'] === $definition['module'] && $meta['submodule'] === $definition['submodule']) {
                    $aliases[] = $class;
                }
            }
        }

        if (class_exists($trimmed)) {
            $aliases[] = class_basename($trimmed);
            $aliases[] = Str::snake(class_basename($trimmed));
        } else {
            $guessClass = 'App\\Models\\'.Str::studly($trimmed);
            if (class_exists($guessClass)) {
                $aliases[] = $guessClass;
            }
        }

        return array_values(array_unique($aliases));
    }

    /**
     * @return array{module: string, submodule: string, number_keys: list<string>}|null
     */
    private function definitionFor(string $subjectType): ?array
    {
        if (isset(self::CLASS_MAP[$subjectType])) {
            return self::CLASS_MAP[$subjectType];
        }

        if (isset(self::MAP[$subjectType])) {
            return self::MAP[$subjectType];
        }

        $basename = class_basename($subjectType);
        $snake = Str::snake($basename);

        if (isset(self::MAP[$snake])) {
            return self::MAP[$snake];
        }

        foreach (self::CLASS_MAP as $class => $meta) {
            if (class_basename($class) === $basename) {
                return $meta;
            }
        }

        return null;
    }

    private function guessModule(string $subjectType): string
    {
        $haystack = strtolower($subjectType);

        return match (true) {
            str_contains($haystack, 'partload') => 'partload',
            str_contains($haystack, 'subscription') || str_contains($haystack, 'payment') => 'subscription',
            str_contains($haystack, 'fleet') || str_contains($haystack, 'tyre') || str_contains($haystack, 'battery') || str_contains($haystack, 'stock') => 'fleet',
            str_contains($haystack, 'support') => 'support',
            str_contains($haystack, 'role') || str_contains($haystack, 'platform') => 'platform',
            str_contains($haystack, 'party') || str_contains($haystack, 'vehicle') => 'masters',
            str_contains($haystack, 'lorry') || str_contains($haystack, 'broker') || str_contains($haystack, 'voucher') || str_contains($haystack, 'enquiry') => 'broker',
            default => 'general',
        };
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function extractNumber(array $keys, ?array $before, ?array $after): ?string
    {
        foreach ($keys as $key) {
            foreach ([$after, $before] as $payload) {
                if (! is_array($payload) || ! array_key_exists($key, $payload)) {
                    continue;
                }
                $value = $payload[$key];
                if (is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        return null;
    }
}
