import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { e2eArtisanEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';

const E2E_OWNER_EMAIL = 'e2e.broker.micro.entitlement@truckbill.test';
const E2E_PASSWORD = 'e2e-password-123';
const COMPANY_NAME = 'E2E Broker Micro Only Co';

function runPhp(script: string): string {
    return execFileSync('php', ['-r', script], {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: e2eArtisanEnv(),
    });
}

function seedBrokerMicroCompany(): string {
    const php = `
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

use App\\Domains\\Company\\CompanyWorkspaceService;
use App\\Domains\\Subscription\\Contract\\CompanySubscriptionContractService;
use App\\Domains\\Subscription\\Entitlement\\CompanyCapabilityResolver;
use App\\Domains\\Subscription\\Enums\\SubscriptionModule;
use App\\Domains\\Subscription\\Enums\\SubscriptionTenure;
use App\\Domains\\Subscription\\Lifecycle\\SubscriptionLifecycleService;
use App\\Models\\SubscriptionCatalogueVersion;
use App\\Models\\SubscriptionPlan;
use App\\Models\\User;
use Carbon\\CarbonImmutable;
use Database\\Seeders\\RbacSeeder;
use Database\\Seeders\\SubscriptionCatalogueSeeder;
use Illuminate\\Support\\Facades\\Hash;

(new RbacSeeder)->run();
(new SubscriptionCatalogueSeeder)->run();

$owner = User::query()->where('email', '${E2E_OWNER_EMAIL}')->first();
if (! $owner) {
    $owner = User::factory()->customer()->create([
        'email' => '${E2E_OWNER_EMAIL}',
        'password' => Hash::make('${E2E_PASSWORD}'),
        'name' => 'E2E Broker Micro Owner',
        'email_verified_at' => now(),
    ]);
} else {
    $owner->forceFill([
        'password' => Hash::make('${E2E_PASSWORD}'),
        'email_verified_at' => now(),
        'deactivated_at' => null,
    ])->save();
}

$workspace = app(CompanyWorkspaceService::class);
$company = \\App\\Models\\Company::query()
    ->where('owner_user_id', $owner->id)
    ->where('name', '${COMPANY_NAME}')
    ->first();
if (! $company) {
    $company = $workspace->createCompany($owner, '${COMPANY_NAME}');
}
// Paid Micro-only activation must not inherit first-company trial historical add-ons.
\\App\\Models\\CompanySubscriptionTrial::query()->where('company_id', $company->id)->delete();
\\App\\Models\\CompanySubscriptionTrial::query()->where('owner_user_id', $owner->id)->delete();
CompanyCapabilityResolver::invalidate($company);

$active = \\App\\Models\\CompanySubscription::query()
    ->where('company_id', $company->id)
    ->where('status', 'active')
    ->exists();
if (! $active) {
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', SubscriptionModule::Broker->value)
        ->where('code', 'micro')
        ->firstOrFail();
    $renewal = CarbonImmutable::now()->addYear();
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        addonIds: [],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: $renewal,
    );
    app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment($draft, $renewal, $owner, 'E2E Broker Micro only');
    CompanyCapabilityResolver::invalidate($company);
}

echo json_encode(['company_id' => $company->id]);
`;

    const out = runPhp(php).trim();
    const match = out.match(/\{"company_id":"([^"]+)"\}/);
    if (!match) {
        throw new Error(`Unexpected seed output: ${out}`);
    }

    return match[1];
}

async function enterBranch(page: Page, companyName: string): Promise<void> {
    await page.goto('/branches', { waitUntil: 'networkidle' });
    await page.locator('#company').selectOption({ label: companyName });
    await page.getByRole('button', { name: /apply/i }).click();
    await page
        .locator('table tbody tr')
        .filter({ hasText: companyName })
        .first()
        .getByRole('button', { name: 'Enter Branch Panel' })
        .click();
    const confirm = page.getByRole('button', {
        name: /confirm|enter|continue/i,
    });
    if (await confirm.count()) {
        await confirm
            .last()
            .click()
            .catch(() => undefined);
    }
    await expect(page).toHaveURL(/\/dashboard\/?$/, { timeout: 20_000 });
}

test.describe('Broker Micro without feature add-ons', () => {
    let companyId = '';

    test.beforeAll(() => {
        companyId = seedBrokerMicroCompany();
    });

    test('owner usage lists hire/invoice as available and branch denies hire routes', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await loginAs(page, E2E_OWNER_EMAIL, E2E_PASSWORD, {
            forceFreshLogin: true,
        });

        await page.goto(`/companies/${companyId}/subscription`);
        await expect(
            page.getByRole('heading', { name: 'Features & Add-ons' }),
        ).toBeVisible();
        await expect(
            page.getByText(/Lorry Hire\/Voucher/i).first(),
        ).toBeVisible();
        await expect(
            page.getByText(/AVAILABLE ADD-ONS/i).first(),
        ).toBeVisible();

        await enterBranch(page, COMPANY_NAME);

        const ops = page.getByRole('button', { name: /Operations/i }).first();
        if (await ops.count()) {
            await ops.click();
        }

        await expect(
            page.getByRole('link', { name: 'Bilty', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Enquiry', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Lorry Hire', exact: true }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('link', { name: 'Voucher Payments', exact: true }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('link', { name: 'Lorry Hires' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Lorry Hires' }),
        ).toHaveCount(0);

        expect((await page.goto('/broker/lorry-hires'))?.status()).toBe(403);
        expect((await page.goto('/broker/vouchers'))?.status()).toBe(403);
        expect((await page.goto('/broker/invoices'))?.status()).toBe(403);
        expect((await page.goto('/lorry-receipts'))?.status()).toBe(200);
    });
});
