import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { loginAs } from '../fixtures/auth';

const SCREENSHOTS =
    'storage/visual-certification/owner-scoped-catalogue-operator';

const OPERATOR_EMAIL = 'e2e.master.operator@truckbill.test';
const OPERATOR_PASSWORD = 'e2e-password-123';

type AuthSmokeFixture = {
    owner_email: string;
    branch_email: string;
    password: string;
    company_id: string;
    branch_id: string;
    company_name?: string;
};

type ProvisionResult = {
    operator_email: string;
    company_id: string;
    branch_id: string;
    company_name: string;
};

function loadAuthSmokeFixture(): AuthSmokeFixture {
    const fixturePath = path.resolve(
        process.cwd(),
        'storage/app/e2e/auth-smoke.json',
    );
    if (!fs.existsSync(fixturePath)) {
        throw new Error(
            'Missing auth-smoke.json. Run php artisan e2e:ensure-auth-smoke first.',
        );
    }

    return JSON.parse(fs.readFileSync(fixturePath, 'utf8')) as AuthSmokeFixture;
}

function provisionOperator(): ProvisionResult {
    const fixture = loadAuthSmokeFixture();
    const php = [
        'use App\\Domains\\Company\\CompanyWorkspaceService;',
        'use App\\Domains\\Identity\\Enums\\IdentityType;',
        'use App\\Domains\\Rbac\\Enums\\PermissionDomain;',
        'use App\\Domains\\Rbac\\RoleAssignmentService;',
        'use App\\Domains\\Subscription\\Entitlement\\CompanyCapabilities;',
        'use App\\Domains\\Subscription\\Entitlement\\CompanyCapabilityResolver;',
        'use App\\Domains\\Subscription\\Enums\\SubscriptionModule;',
        'use App\\Models\\Company;',
        'use App\\Models\\CompanyMembership;',
        'use App\\Models\\CompanySubscription;',
        'use App\\Models\\CompanySubscriptionItem;',
        'use App\\Models\\Role;',
        'use App\\Models\\SubscriptionPlan;',
        'use App\\Models\\User;',
        'use Illuminate\\Support\\Facades\\Hash;',
        'use Illuminate\\Support\\Str;',
        `$company = Company::query()->findOrFail('${fixture.company_id}');`,
        `$branch = $company->branches()->whereKey('${fixture.branch_id}')->first() ?? $company->branches()->firstOrFail();`,
        `$owner = User::query()->findOrFail($company->owner_user_id);`,
        `$operator = User::query()->where('email', '${OPERATOR_EMAIL}')->first();`,
        'if ($operator === null) {',
        `  $operator = User::factory()->customer()->create([`,
        `    'name' => 'E2E Master Operator',`,
        `    'email' => '${OPERATOR_EMAIL}',`,
        `    'password' => Hash::make('${OPERATOR_PASSWORD}'),`,
        `    'email_verified_at' => now(),`,
        '  ]);',
        '} else {',
        `  $operator->forceFill(['password' => Hash::make('${OPERATOR_PASSWORD}'), 'identity_type' => IdentityType::Customer, 'email_verified_at' => now(), 'deactivated_at' => null])->save();`,
        '}',
        '$workspace = app(CompanyWorkspaceService::class);',
        '$rbac = app(RoleAssignmentService::class);',
        '$membership = CompanyMembership::query()->firstOrCreate(',
        "  ['company_id' => $company->id, 'user_id' => $operator->id],",
        "  ['status' => 'active', 'joined_at' => now()],",
        ');',
        '$assignment = $membership->branchAssignments()->where("branch_id", $branch->id)->first()',
        "  ?? $workspace->assignBranch($membership, $branch, 'E2E master operator assignment');",
        "$role = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.operator')->firstOrFail();",
        'try {',
        '  $rbac->assignCustomerBranchRole($owner, $membership, $branch, $assignment, $role, "E2E master operator role");',
        '} catch (Throwable) {}',
        '$subscription = CompanySubscription::query()->where("company_id", $company->id)->where("status", "active")->whereNull("deleted_at")->orderByDesc("created_at")->firstOrFail();',
        '$ownFleetPlan = SubscriptionPlan::query()->where("catalogue_version_id", $subscription->catalogue_version_id)->where("module", SubscriptionModule::OwnFleet->value)->where("is_active", true)->orderBy("sort_order")->firstOrFail();',
        'CompanySubscriptionItem::query()->firstOrCreate([',
        '  "company_subscription_id" => $subscription->id,',
        '  "item_type" => "plan",',
        '  "plan_id" => $ownFleetPlan->id,',
        '], [',
        '  "id" => (string) Str::uuid(),',
        '  "company_id" => $company->id,',
        '  "module" => $ownFleetPlan->module,',
        '  "code" => $ownFleetPlan->code,',
        '  "name" => $ownFleetPlan->name,',
        '  "annual_price_snapshot" => $ownFleetPlan->annual_price,',
        '  "capacity_units_snapshot" => $ownFleetPlan->capacity_units,',
        '  "quantity" => 1,',
        ']);',
        'CompanyCapabilityResolver::invalidate($company);',
        '$capabilities = app(CompanyCapabilityResolver::class);',
        'if (! $capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRUCK_TYPES)',
        '    || ! $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_VEHICLES)) {',
        '  throw new RuntimeException("E2E Support Co lacks vehicle/truck-type mutate entitlements.");',
        '}',
        'echo json_encode([',
        `  'operator_email' => '${OPERATOR_EMAIL}',`,
        "  'company_id' => (string) $company->id,",
        "  'branch_id' => (string) $branch->id,",
        "  'company_name' => (string) $company->name,",
        ']);',
    ].join(' ');

    const stdout = execFileSync(
        'php',
        ['artisan', 'tinker', '--execute', php],
        {
            cwd: process.cwd(),
            env: {
                ...process.env,
                CACHE_STORE: process.env.CACHE_STORE ?? 'file',
            },
            encoding: 'utf8',
            timeout: 120_000,
            stdio: ['ignore', 'pipe', 'pipe'],
        },
    ).trim();

    const jsonLine = stdout
        .split('\n')
        .map((line) => line.trim())
        .reverse()
        .find((line) => line.startsWith('{'));

    if (!jsonLine) {
        throw new Error(`Operator provision failed:\n${stdout}`);
    }

    return JSON.parse(jsonLine) as ProvisionResult;
}

/**
 * Branch Operator must Quick Add Truck Type from Vehicle create without the
 * incorrect Owner-only gate, auto-select the new type, and keep parent form data.
 */
test.describe('Owner-scoped catalogue Quick Add by Branch Operator', () => {
    test('Truck Type Quick Add from Vehicle create succeeds for operator', async ({
        page,
    }) => {
        const provisioned = provisionOperator();

        await loginAs(page, provisioned.operator_email, OPERATOR_PASSWORD, {
            forceFreshLogin: true,
        });

        await page.goto(
            `/workspace/context/companies/${provisioned.company_id}/branches/${provisioned.branch_id}`,
            { waitUntil: 'networkidle' },
        );

        await page.goto('/vehicles/create', { waitUntil: 'networkidle' });
        await expect(page.locator('#registration_number')).toBeVisible({
            timeout: 20_000,
        });

        const registration = `MH12AB${Date.now().toString().slice(-4)}`;
        await page.locator('#registration_number').fill(registration);

        const ownership = page.locator('select#ownership');
        if (await ownership.count()) {
            const options = ownership.locator('option');
            const count = await options.count();
            for (let i = 0; i < count; i += 1) {
                const value = await options.nth(i).getAttribute('value');
                if (value === 'own' || value === 'market') {
                    await ownership.selectOption(value!);
                    break;
                }
            }
        }

        const truckTypeField = page.locator('#truck_type_id');
        await expect(truckTypeField).toBeVisible({ timeout: 15_000 });
        const addTruckType = page
            .locator('label[for="truck_type_id"]')
            .locator('..')
            .getByRole('button', { name: '+ Add', exact: true });

        await expect(addTruckType).toBeVisible({ timeout: 15_000 });
        fs.mkdirSync(SCREENSHOTS, { recursive: true });
        await page.screenshot({
            path: `${SCREENSHOTS}/01-vehicle-form-before-quick-add.png`,
            fullPage: true,
        });

        await addTruckType.click();

        const sheet = page.getByRole('dialog', { name: /Add Truck Type/i });
        await expect(sheet).toBeVisible({ timeout: 10_000 });

        const truckTypeName = `Small Truck ${Date.now().toString(36)}`;
        await sheet.locator('#catalogue-name').fill(truckTypeName);

        await sheet
            .locator('[data-quick-add-footer]')
            .getByRole('button', { name: /Create Truck Type/i })
            .click();

        const confirm = page.getByRole('dialog').getByRole('button', {
            name: /Confirm & Create/i,
        });
        await expect(confirm).toBeVisible({ timeout: 10_000 });
        await confirm.click();

        await expect(sheet).toBeHidden({ timeout: 30_000 });
        await expect(page.locator('#registration_number')).toHaveValue(
            registration,
        );

        const truckTypeSelect = page.locator('#truck_type_id');
        await expect
            .poll(async () => {
                const selected = await truckTypeSelect.inputValue();
                if (!selected) {
                    return '';
                }
                return (
                    (await truckTypeSelect
                        .locator(`option[value="${selected}"]`)
                        .textContent()) ?? ''
                );
            })
            .toContain(truckTypeName);

        await page.screenshot({
            path: `${SCREENSHOTS}/02-truck-type-selected-parent-retained.png`,
            fullPage: true,
        });

        await expect(
            page.getByText(
                /Only the company owner may manage owner-scoped masters/i,
            ),
        ).toHaveCount(0);
    });
});
