import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { e2eArtisanEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';
import { enterBranchPanelFromOwnerBranches } from '../fixtures/branch-entry';
import { activateSubscriptionViaDirectPayment } from '../fixtures/direct-payment';

const SUPER_ADMIN = 'e2e.superadmin@truckbill.test';
const PASSWORD = 'e2e-password-123';
const OWNER_EMAIL = 'e2e.lead.trial.broker.ownfleet@truckbill.test';
const COMPANY_NAME = 'E2E Lead Trial Broker OwnFleet Co';

type SeedResult = {
    company_id: string;
    branch_id: string;
    lead_id: string;
    owner_email: string;
};

function runPhp(script: string): string {
    return execFileSync('php', ['-r', script], {
        cwd: process.cwd(),
        encoding: 'utf8',
        env: e2eArtisanEnv(),
    });
}

function seedLeadTrialWorkspace(): SeedResult {
    const php = `
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

use App\\Domains\\Company\\CompanyWorkspaceService;
use App\\Domains\\Crm\\Enums\\InterestedProduct;
use App\\Domains\\Crm\\Enums\\LeadSource;
use App\\Domains\\Crm\\Enums\\LeadStatus;
use App\\Domains\\Crm\\LeadService;
use App\\Domains\\Crm\\Onboarding\\LeadOnboardingService;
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
        'name' => 'E2E Lead Trial Owner',
        'email_verified_at' => now(),
    ]);
} else {
    $owner->forceFill([
        'password' => Hash::make('${PASSWORD}'),
        'email_verified_at' => now(),
        'deactivated_at' => null,
    ])->save();
}

$products = [InterestedProduct::Broker->value, InterestedProduct::OwnFleet->value];
$lead = Lead::query()->where('email', '${OWNER_EMAIL}')->first();
if ($lead === null) {
    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'E2E Lead Trial Prospect',
        'email' => '${OWNER_EMAIL}',
        'mobile' => '9876501234',
        'company_name' => '${COMPANY_NAME}',
        'source' => LeadSource::Referral->value,
        'interested_products' => $products,
    ]);
} else {
    app(LeadService::class)->update($sa, $lead, ['interested_products' => $products]);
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
        'token_hash' => hash('sha256', 'e2e-lead-trial-token'),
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
    'status' => LeadStatus::Onboarded,
    'converted_user_id' => $owner->id,
    'converted_company_id' => $company->id,
])->save();

$trial = \\App\\Models\\CompanySubscriptionTrial::query()->where('company_id', $company->id)->first()
    ?? app(SubscriptionTrialService::class)->startFirstCompanyTrial($owner, $company);
if ($trial === null) {
    throw new RuntimeException('Failed to activate product-specific trial');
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
    app(RoleAssignmentService::class)->assignCustomerBranchRole($sa, $membership, $branch, $assignment, $role, 'E2E lead trial role');
}

echo json_encode([
    'company_id' => $company->id,
    'branch_id' => $branch->id,
    'lead_id' => $lead->id,
    'owner_email' => '${OWNER_EMAIL}',
]);
`;

    const out = runPhp(php).trim();
    const match = out.match(
        /\{"company_id":"[^"]+","branch_id":"[^"]+","lead_id":"[^"]+","owner_email":"[^"]+"\}/,
    );
    if (!match) {
        throw new Error(`Unexpected seed output: ${out}`);
    }

    return JSON.parse(match[0]) as SeedResult;
}

test.describe('lead-based product-specific trial entitlements', () => {
    test('Broker+OwnFleet trial restricts Partload until paid Partload conversion', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const seed = seedLeadTrialWorkspace();

        await loginAs(page, SUPER_ADMIN, PASSWORD, { forceFreshLogin: true });
        await page.goto(`/admin/crm/leads/${seed.lead_id}`, {
            waitUntil: 'networkidle',
        });
        await expect(page.getByText('Broker, OwnFleet').first()).toBeVisible({
            timeout: 15_000,
        });

        await loginAs(page, OWNER_EMAIL, PASSWORD, { forceFreshLogin: true });
        await page.goto(`/companies/${seed.company_id}/subscription`, {
            waitUntil: 'networkidle',
        });
        await expect(page.getByText(/Trial products/i)).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByText(/Broker, OwnFleet/)).toBeVisible();

        await enterBranchPanelFromOwnerBranches(page, COMPANY_NAME);

        const nav = page.locator('nav, [data-sidebar], aside').first();
        await expect(nav.getByText(/Broker|Bilty|Lorry/i).first()).toBeVisible({
            timeout: 15_000,
        });
        await expect(nav.getByText(/^Partload$/i)).toHaveCount(0);

        expect((await page.goto('/partload/bilties'))?.status()).toBe(403);
        expect((await page.goto('/partload/challans'))?.status()).toBe(403);

        await activateSubscriptionViaDirectPayment(page, {
            adminEmail: SUPER_ADMIN,
            adminPassword: PASSWORD,
            companyId: seed.company_id,
            moduleLabel: 'Partload',
            transactionReference: `E2E-LEAD-TRIAL-${Date.now()}`,
        });

        await loginAs(page, OWNER_EMAIL, PASSWORD, { forceFreshLogin: true });
        await enterBranchPanelFromOwnerBranches(page, COMPANY_NAME);
        await expect(
            page
                .locator('nav, [data-sidebar], aside')
                .getByText(/Partload/i)
                .first(),
        ).toBeVisible({ timeout: 20_000 });
    });
});
