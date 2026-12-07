<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Support\SupportCategory;
use App\Models\Support\SupportSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Default platform support categories (idempotent).
 */
class SupportCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['slug' => 'billing-subscription', 'name' => 'Billing & Subscription', 'sort_order' => 10],
            ['slug' => 'account-access', 'name' => 'Account & Access', 'sort_order' => 20],
            ['slug' => 'operations-workflow', 'name' => 'Operations & Workflow', 'sort_order' => 30],
            ['slug' => 'data-masters', 'name' => 'Data & Masters', 'sort_order' => 40],
            ['slug' => 'integrations', 'name' => 'Integrations', 'sort_order' => 50],
            ['slug' => 'other', 'name' => 'Other', 'sort_order' => 99],
        ];

        foreach ($categories as $row) {
            SupportCategory::query()->updateOrCreate(
                ['slug' => $row['slug']],
                [
                    'name' => $row['name'],
                    'description' => null,
                    'is_active' => true,
                    'sort_order' => $row['sort_order'],
                ],
            );
        }

        if (! SupportSetting::query()->exists()) {
            SupportSetting::query()->create([
                'id' => (string) Str::uuid(),
                'next_ticket_sequence' => 1,
                'sla_enabled' => false,
            ]);
        }
    }
}
