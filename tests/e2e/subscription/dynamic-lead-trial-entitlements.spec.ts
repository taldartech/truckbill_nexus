import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { e2eArtisanEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';
import {
    enterBranchPanelFromOwnerBranches,
    leaveBranchPanelIfActive,
} from '../fixtures/branch-entry';
import { activateSubscriptionViaDirectPayment } from '../fixtures/direct-payment';

const SUPER_ADMIN = 'e2e.superadmin@truckbill.test';
const PASSWORD = 'e2e-password-123';
const OWNER_EMAIL = 'e2e.lead.dynamic.trial@truckbill.test';
const COMPANY_NAME = 'E2E Dynamic Lead Trial Co';

type SeedResult = {
    company_id: string;
    branch_id: string;
    lead_id: string;
    trial_ends_at: string;
    owner_email: string;
};

function runPhp(script: string): string {
    return execFileSync('php', ['-r', script], {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: e2eArtisanEnv(),
    });
}

function seedBrokerOnlyTrial(): SeedResult {
    const php = `
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

use App\\Domains\\Company\\CompanyWorkspaceService;
use App\\Domains\\Crm\\Enums\\InterestedProduct;
use App\\Domains\\Crm\\Enums\\LeadSource;
use App\\Domains\\Crm\\Enums\\LeadStatus;
use App\\Domains\\Crm\\LeadService;
use App\\Domains\\Rbac\\Enums\\PermissionDomain;
use App\\Domains\\Rbac\\RoleAssignmentService;
use App\\Domains\\Subscription\\Entitlement\\CompanyCapabilityResolver;
use App\\Domains\\Subscription\\Lifecycle\\SubscriptionTrialService;
use App\\Models\\Company;
use App\\Models\\CompanyMembership;
use App\\Models\\Crm\\Lead;
use App\\Models\\Crm\\LeadOnboardingInvitation;
use App\\Models\\Crm\\LeadOnboardingSession;
use App\\Models\\Role;
use App\\Models\\User;
use Database\\Seeders\\RbacSeeder;
use Database\\Seeders\\SubscriptionCatalogueSeeder;
use Illuminate\\Support\\Facades\\Hash;
use Illuminate\\Support\\Str;

(new RbacSeeder)->run();
(new SubscriptionCatalogueSeeder)->run();

$sa = User::query()->where('email', '${SUPER_ADMIN}')->first();
if (! $sa) {
    $sa = User::factory()->superAdmin()->create([
        'email' => '${SUPER_ADMIN}',
        'password' => Hash::make('${PASSWORD}'),
        'email_verified_at' => now(),
    ]);
} else {
    $sa->forceFill(['password' => Hash::make('${PASSWORD}'), 'deactivated_at' => null])->save();
}

$owner = User::query()->where('email', '${OWNER_EMAIL}')->first();
if (! $owner) {
    $owner = User::factory()->customer()->create([
        'email' => '${OWNER_EMAIL}',
        'password' => Hash::make('${PASSWORD}'),
        'name' => 'E2E Dynamic Trial Owner',
        'email_verified_at' => now(),
    ]);
} else {
    $owner->forceFill([
        'password' => Hash::make('${PASSWORD}'),
        'email_verified_at' => now(),
        'deactivated_at' => null,
    ])->save();
}

$products = [InterestedProduct::Broker->value];
$lead = Lead::query()->where('email', '${OWNER_EMAIL}')->first();
if ($lead === null) {
    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'E2E Dynamic Trial Prospect',
        'email' => '${OWNER_EMAIL}',
        'mobile' => '9876505678',
        'company_name' => '${COMPANY_NAME}',
        'source' => LeadSource::Referral->value,
        'interested_products' => $products,
    ]);
} else {
    app(LeadService::class)->update($sa, $lead, [
        'interested_products' => $products,
        'trial_product_change_reason' => 'E2E reset to Broker-only',
    ]);
}

Company::query()->where('owner_user_id', $owner->id)->where('name', '${COMPANY_NAME}')->each(function ($c) {
    \\App\\Models\\CompanySubscriptionSnapshot::query()->where('company_id', $c->id)->forceDelete();
    \\App\\Models\\CompanySubscriptionItem::query()->where('company_id', $c->id)->forceDelete();
    \\App\\Models\\CompanySubscription::query()->where('company_id', $c->id)->forceDelete();
    \\App\\Models\\CompanySubscriptionTrial::query()->where('company_id', $c->id)->delete();
    CompanyCapabilityResolver::invalidate($c);
});
\\App\\Models\\CompanySubscriptionTrial::query()->where('owner_user_id', $owner->id)->delete();

$company = Company::query()->where('owner_user_id', $owner->id)->where('name', '${COMPANY_NAME}')->first();
if (! $company) {
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, '${COMPANY_NAME}');
}

$invitation = LeadOnboardingInvitation::query()->where('lead_id', $lead->id)->latest('created_at')->first();
if ($invitation === null) {
    $invitation = LeadOnboardingInvitation::query()->create([
        'id' => (string) Str::uuid(),
        'lead_id' => $lead->id,
        'interested_products_snapshot' => $products,
        'email' => '${OWNER_EMAIL}',
        'email_normalized' => strtolower('${OWNER_EMAIL}'),
        'token_hash' => hash('sha256', 'e2e-dynamic-lead-trial-token'),
        'expires_at' => now()->addDays(7),
        'sent_at' => now(),
        'used_at' => now(),
        'completed_user_id' => $owner->id,
        'delivery_status' => 'sent',
        'created_by_user_id' => $sa->id,
    ]);
    LeadOnboardingSession::query()->create(['invitation_id' => $invitation->id]);
} else {
    $invitation->forceFill([
        'interested_products_snapshot' => $products,
        'used_at' => $invitation->used_at ?? now(),
        'completed_user_id' => $owner->id,
        'revoked_at' => null,
    ])->save();
}

$lead->forceFill([
    'status' => LeadStatus::Trial,
    'converted_user_id' => $owner->id,
    'converted_company_id' => $company->id,
    'interested_products' => $products,
])->save();

$trial = \\App\\Models\\CompanySubscriptionTrial::query()->where('company_id', $company->id)->first()
    ?? app(SubscriptionTrialService::class)->startFirstCompanyTrial($owner, $company);
if ($trial === null) {
    throw new RuntimeException('Failed to activate Broker trial');
}
$trial->forceFill(['trialed_modules' => $products])->save();
CompanyCapabilityResolver::invalidate($company);

$branch = $company->branches()->orderBy('created_at')->first();
if ($branch === null) {
    $branch = app(CompanyWorkspaceService::class)->createBranch($company, 'Head Office', 'E2E head office');
}

$membership = CompanyMembership::query()->firstOrCreate(
    ['company_id' => $company->id, 'user_id' => $owner->id],
    ['status' => 'active', 'joined_at' => now()],
);
$assignment = $membership->branchAssignments()->where('branch_id', $branch->id)->first()
    ?? app(CompanyWorkspaceService::class)->assignBranch($membership, $branch, 'E2E head branch');
$role = Role::query()->where('slug', 'customer.admin')->where('domain', PermissionDomain::Customer->value)->firstOrFail();
$hasRole = \\App\\Models\\BranchRoleAssignment::query()
    ->where('company_membership_id', $membership->id)
    ->where('branch_id', $branch->id)
    ->whereNull('deactivated_at')
    ->exists();
if (! $hasRole) {
    app(RoleAssignmentService::class)->assignCustomerBranchRole($sa, $membership, $branch, $assignment, $role, 'E2E dynamic trial role');
}

echo json_encode([
    'company_id' => $company->id,
    'branch_id' => $branch->id,
    'lead_id' => $lead->id,
    'trial_ends_at' => $trial->ends_at->toIso8601String(),
    'owner_email' => '${OWNER_EMAIL}',
]);
`;

    const out = runPhp(php).trim();
    const match = out.match(
        /\{"company_id":"[^"]+","branch_id":"[^"]+","lead_id":"[^"]+","trial_ends_at":"[^"]+","owner_email":"[^"]+"\}/,
    );
    if (!match) {
        throw new Error(`Unexpected seed output: ${out}`);
    }

    return JSON.parse(match[0]) as SeedResult;
}

async function updateLeadProductsInCrm(
    page: Page,
    leadId: string,
    products: Array<'broker' | 'ownfleet' | 'partload'>,
    reason: string,
    options: { expectTrialConfirm?: boolean } = {},
): Promise<void> {
    const expectTrialConfirm = options.expectTrialConfirm ?? true;

    await loginAs(page, SUPER_ADMIN, PASSWORD, { forceFreshLogin: true });
    await page.goto(`/admin/crm/leads/${leadId}/edit`, {
        waitUntil: 'networkidle',
    });

    for (const code of ['broker', 'ownfleet', 'partload'] as const) {
        const checkbox = page.locator(
            `input[name="interested_products[]"][value="${code}"]`,
        );
        const shouldCheck = products.includes(code);
        if (shouldCheck !== (await checkbox.isChecked())) {
            await checkbox.click();
        }
    }

    await page.getByRole('button', { name: /Save/i }).click();

    if (expectTrialConfirm) {
        const confirm = page.getByRole('dialog');
        await expect(
            confirm.getByText(/Confirm trial product change/i),
        ).toBeVisible({ timeout: 10_000 });
        await confirm.locator('#trial_product_change_reason').fill(reason);
        await confirm
            .getByRole('button', { name: /Confirm and save/i })
            .click();
    }

    await expect(page).toHaveURL(new RegExp(`/admin/crm/leads/${leadId}$`), {
        timeout: 20_000,
    });
}

test.describe('dynamic CRM lead-based trial entitlements', () => {
    test('Lead product add/remove updates active trial immediately; paid ignores Lead', async ({
        page,
        browser,
    }) => {
        test.setTimeout(240_000);
        const seed = seedBrokerOnlyTrial();
        const customer = await browser.newPage();

        await loginAs(customer, OWNER_EMAIL, PASSWORD, {
            forceFreshLogin: true,
        });
        await enterBranchPanelFromOwnerBranches(customer, COMPANY_NAME);

        const customerNav = customer
            .locator('nav, [data-sidebar], aside')
            .first();
        await expect(
            customerNav.getByText(/Operations — FTL/i).first(),
        ).toBeVisible({ timeout: 15_000 });
        await expect(customerNav.getByText(/Fleet Management/i)).toHaveCount(0);
        await expect(
            customerNav.getByText(/Operations — Partload/i),
        ).toHaveCount(0);
        expect((await customer.goto('/trips'))?.status()).toBe(403);

        await updateLeadProductsInCrm(
            page,
            seed.lead_id,
            ['broker', 'ownfleet'],
            'E2E add OwnFleet during trial',
        );

        await leaveBranchPanelIfActive(customer);
        await customer.goto(`/companies/${seed.company_id}/subscription`, {
            waitUntil: 'networkidle',
        });
        await expect(customer.getByText(/Broker, OwnFleet/)).toBeVisible({
            timeout: 20_000,
        });
        await enterBranchPanelFromOwnerBranches(customer, COMPANY_NAME);
        await expect(
            customer
                .locator('nav, [data-sidebar], aside')
                .getByText(/Fleet Management/i)
                .first(),
        ).toBeVisible({ timeout: 20_000 });

        await updateLeadProductsInCrm(
            page,
            seed.lead_id,
            ['broker', 'ownfleet', 'partload'],
            'E2E add Partload during trial',
        );

        await customer.reload({ waitUntil: 'networkidle' });
        await enterBranchPanelFromOwnerBranches(customer, COMPANY_NAME);
        await expect(
            customer
                .locator('nav, [data-sidebar], aside')
                .getByText(/Operations — Partload/i)
                .first(),
        ).toBeVisible({ timeout: 20_000 });

        await updateLeadProductsInCrm(
            page,
            seed.lead_id,
            ['broker', 'ownfleet'],
            'E2E remove Partload during trial',
        );

        await customer.reload({ waitUntil: 'networkidle' });
        await enterBranchPanelFromOwnerBranches(customer, COMPANY_NAME);
        expect((await customer.goto('/partload/bilties'))?.status()).toBe(403);

        await leaveBranchPanelIfActive(customer);
        await customer.goto(`/companies/${seed.company_id}/subscription`, {
            waitUntil: 'networkidle',
        });
        await expect(customer.getByText(/Trial/i).first()).toBeVisible();

        const endsAtStill = runPhp(`
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
$trial = \\App\\Models\\CompanySubscriptionTrial::query()->where('company_id', '${seed.company_id}')->first();
echo $trial?->ends_at?->toIso8601String() ?? 'missing';
`).trim();
        expect(endsAtStill).toBe(seed.trial_ends_at);

        await activateSubscriptionViaDirectPayment(page, {
            adminEmail: SUPER_ADMIN,
            adminPassword: PASSWORD,
            companyId: seed.company_id,
            moduleLabel: 'Broker',
            transactionReference: `E2E-DYN-TRIAL-${Date.now()}`,
        });

        await updateLeadProductsInCrm(
            page,
            seed.lead_id,
            ['partload'],
            'E2E Lead change after paid must not alter Broker Micro',
            { expectTrialConfirm: false },
        );

        await loginAs(customer, OWNER_EMAIL, PASSWORD, {
            forceFreshLogin: true,
        });
        await enterBranchPanelFromOwnerBranches(customer, COMPANY_NAME);
        await expect(
            customer
                .locator('nav, [data-sidebar], aside')
                .getByText(/Operations — FTL/i)
                .first(),
        ).toBeVisible({ timeout: 20_000 });
        expect((await customer.goto('/partload/bilties'))?.status()).toBe(403);
        expect((await customer.goto('/trips'))?.status()).toBe(403);

        await loginAs(page, SUPER_ADMIN, PASSWORD, { forceFreshLogin: true });
        await page.goto(`/admin/crm/leads/${seed.lead_id}`, {
            waitUntil: 'networkidle',
        });
        await expect(
            page
                .getByText(/trial products synchronized|Trial products/i)
                .first(),
        ).toBeVisible({ timeout: 15_000 });

        await customer.close();
    });
});
