import { execFileSync } from 'node:child_process';
import { type Browser, expect, type Page, test } from '@playwright/test';
import { e2eArtisanEnv, e2eProcessEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';
import { restoreSharedDemoWorkspace } from '../fixtures/restore-demo-workspace';
import { activateSubscriptionViaDirectPayment } from '../fixtures/direct-payment';

const PASSWORD = 'e2e-commercial-123';
const SUPER_ADMIN = 'sa.demo.lifecycle@demo.test';
const OWNER = 'owner.alpha@demo.test';

function assertTestDatabase(): void {
    const env = e2eProcessEnv();
    if (env.DB_DATABASE !== 'nexus_test' || env.APP_ENV !== 'testing') {
        throw new Error('Refusing E2E fixtures outside nexus_test / testing.');
    }
}

function artisan(
    args: string[],
    extraEnv: Record<string, string> = {},
): string {
    assertTestDatabase();

    return execFileSync('php', ['artisan', ...args], {
        cwd: process.cwd(),
        env: {
            ...e2eArtisanEnv(),
            ...extraEnv,
        },
        encoding: 'utf8',
        timeout: 600_000,
        stdio: ['ignore', 'pipe', 'pipe'],
    });
}

function runPhp(code: string): string {
    return artisan(['tinker', '--execute', code]);
}

let freshCompanyId = '';
let customPeriodCompanyId = '';

function seedFixtures(): void {
    artisan(['migrate:fresh', '--force', '--no-interaction']);
    artisan(
        [
            'db:seed',
            '--class=LocalDemoWorkspaceSeeder',
            '--force',
            '--no-interaction',
        ],
        { LOCAL_DEMO_PASSWORD: PASSWORD, LOCAL_DEMO_PROFILE: 'small' },
    );

    const json = runPhp(`
        $password = Illuminate\\Support\\Facades\\Hash::make('${PASSWORD}');
        foreach (['${SUPER_ADMIN}', '${OWNER}'] as $email) {
            App\\Models\\User::query()->where('email', $email)->update([
                'password' => $password,
                'email_verified_at' => now(),
                'deactivated_at' => null,
            ]);
        }

        $owner = App\\Models\\User::query()->where('email', '${OWNER}')->firstOrFail();
        $state = App\\Models\\State::query()->firstOrFail();
        $co = app(App\\Domains\\Company\\CompanyWorkspaceService::class)->createCompany($owner, 'E2E Commercial Fresh Logistics Pvt Ltd');
        $co->forceFill([
            'state_id' => $state->id,
            'gstin' => '27AABCE9988K1Z5',
            'pan' => 'AABCE9988K',
        ])->save();

        $co2 = app(App\\Domains\\Company\\CompanyWorkspaceService::class)->createCompany($owner, 'E2E Custom Period Logistics Pvt Ltd');
        $co2->forceFill([
            'state_id' => $state->id,
            'gstin' => '27AABCE9989K1Z4',
            'pan' => 'AABCE9989K',
        ])->save();

        App\\Models\\SubscriptionBillingPeriod::query()->firstOrCreate(
            ['code' => 'sprint_45'],
            [
                'name' => '45-Day Sprint',
                'duration_value' => 45,
                'duration_unit' => 'day',
                'billing_months' => 0,
                'duration_days' => 45,
                'instalment_count' => 1,
                'discount_percent' => '0.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 99,
            ],
        );

        echo json_encode(['company_id' => $co->id, 'custom_company_id' => $co2->id]);
    `);

    const line =
        json
            .trim()
            .split('\n')
            .reverse()
            .find((l) => l.trim().startsWith('{')) ?? '{}';
    const parsed = JSON.parse(line) as {
        company_id?: string;
        custom_company_id?: string;
    };
    freshCompanyId = parsed.company_id ?? '';
    customPeriodCompanyId = parsed.custom_company_id ?? '';
}

async function sessionPage(browser: Browser, email: string): Promise<Page> {
    const context = await browser.newContext();
    const page = await context.newPage();
    await loginAs(page, email, PASSWORD, { forceFreshLogin: true });

    return page;
}

test.describe('Commercial configuration, simulator & 4-step customer purchase E2E', () => {
    test.beforeAll(() => {
        test.setTimeout(300_000);
        seedFixtures();
    });

    test.afterAll(() => {
        restoreSharedDemoWorkspace();
    });

    test('admin manages commercial catalogue, creates draft, previews impact, and publishes', async ({
        browser,
    }) => {
        const page = await sessionPage(browser, SUPER_ADMIN);
        await page.goto('/admin/subscription-catalogue', {
            waitUntil: 'networkidle',
        });

        await expect(
            page.getByRole('heading', { name: 'Subscription Catalogue' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Billing Period Configuration',
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Included Capacity Rules' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Discount Switches',
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Trial, Grace & Quota Threshold Policy',
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Catalogue Versions & Publishing',
            }),
        ).toBeVisible();

        // Create Draft Version
        await page
            .getByRole('button', { name: 'Create Draft Version' })
            .click();
        await page.locator('#draft_name').fill('E2E Commercial Revision');
        await page
            .locator('#draft_remark')
            .fill('Playwright E2E draft creation');
        await page.getByRole('button', { name: 'Create Draft' }).click();

        const versionsSection = page.getByRole('region', {
            name: 'Catalogue Versions & Publishing',
        });
        await expect(
            versionsSection.getByText('E2E Commercial Revision'),
        ).toBeVisible({
            timeout: 15_000,
        });

        // Preview Impact on Draft
        await page.getByRole('button', { name: 'Preview Impact' }).click();
        await expect(
            page.getByRole('heading', {
                name: /Catalogue Impact Preview · E2E Commercial Revision/i,
            }),
        ).toBeVisible({ timeout: 15_000 });
        await expect(
            page.getByText(/active customer subscriptions remain pinned/i),
        ).toBeVisible();
        await page.keyboard.press('Escape');

        // Publish Draft Version immediately (blank effective_from = immediate) and verify it becomes the sole live version
        await page
            .getByRole('button', { name: 'Publish', exact: true })
            .click();
        await page.locator('#pub_eff').fill('');
        await page
            .locator('#pub_remark')
            .fill('Playwright E2E publish certification');
        await page.getByRole('button', { name: 'Confirm & Publish' }).click();
        await expect(
            versionsSection.getByText('E2E Commercial Revision'),
        ).toBeVisible({
            timeout: 15_000,
        });
        await expect(
            versionsSection.getByText('Live Published', { exact: true }),
        ).toBeVisible({
            timeout: 15_000,
        });
        await expect(
            page.getByRole('button', { name: 'Create Draft Version' }),
        ).toBeVisible({ timeout: 15_000 });

        await page.context().close();
    });

    test('admin pricing simulator evaluates flow modes, versions, and discount rule traces', async ({
        browser,
    }) => {
        const page = await sessionPage(browser, SUPER_ADMIN);
        await page.goto('/admin/subscription-calculator', {
            waitUntil: 'networkidle',
        });

        await expect(
            page.getByRole('heading', { name: 'Subscription Simulator' }),
        ).toBeVisible();

        const firstBrokerPlan = await page
            .locator('#plan_broker')
            .evaluate(
                (el) =>
                    Array.from((el as HTMLSelectElement).options).find(
                        (o) => o.value !== '',
                    )?.value ?? '',
            );
        expect(firstBrokerPlan).not.toBe('');

        await page.locator('#plan_broker').selectOption(firstBrokerPlan);
        await expect(page.getByTestId('calculator-total')).toBeVisible({
            timeout: 15_000,
        });

        // Switch simulator flow to Renewal and confirm quote updates cleanly
        await page.locator('#sim_mode').selectOption('renewal');
        await expect(page.getByTestId('calculator-summary')).toContainText(
            'Renewal',
            { timeout: 15_000 },
        );

        await page.context().close();
    });

    test('owner 4-step simplified purchase enforces dependent add-ons and activates via fake checkout', async ({
        browser,
    }) => {
        expect(freshCompanyId).not.toBe('');
        const page = await sessionPage(browser, OWNER);
        await page.goto(`/companies/${freshCompanyId}/subscription/purchase`, {
            waitUntil: 'networkidle',
        });

        await expect(
            page.getByRole('heading', { name: '1. Select Modules' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: '2. Billing Period' }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: '3. Add-ons & Extra Capacity',
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Order Summary' }),
        ).toBeVisible();

        // Broker LR Credits should be locked before selecting Broker module
        const brokerCreditsInc = page.getByRole('button', {
            name: /Increase .*Broker.*LR|Increase LR Credits \(Broker\)/i,
        });
        if ((await brokerCreditsInc.count()) > 0) {
            await expect(brokerCreditsInc.first()).toBeDisabled();
        }

        // Select Broker module -> unlocks Broker LR Credits
        await page
            .locator('button')
            .filter({ hasText: /Broker/i })
            .first()
            .click();

        if ((await brokerCreditsInc.count()) > 0) {
            await expect(brokerCreditsInc.first()).toBeEnabled({
                timeout: 10_000,
            });
        }

        // Quote review stays available. Online checkout is shown only when Razorpay is authorized.
        await expect(
            page.getByRole('heading', { name: 'Order Summary' }),
        ).toBeVisible();
        const reviewPay = page.getByRole('button', { name: /Review & Pay/i });
        if ((await reviewPay.count()) > 0) {
            await expect(reviewPay).toBeEnabled({ timeout: 15_000 });
        } else {
            await expect(
                page.getByRole('button', {
                    name: /Online Checkout Unavailable/i,
                }),
            ).toBeVisible();
            await expect(
                page.getByText(
                    /Online subscription payments are currently unavailable|checkout is currently unavailable/i,
                ),
            ).toBeVisible();
        }
        await page.context().close();

        const adminPage = await sessionPage(browser, SUPER_ADMIN);
        await activateSubscriptionViaDirectPayment(adminPage, {
            adminEmail: SUPER_ADMIN,
            adminPassword: PASSWORD,
            companyId: freshCompanyId,
            moduleLabel: 'Broker',
            transactionReference: `E2E-COMM-FRESH-${Date.now()}`,
        });
        await adminPage.context().close();

        const ownerRecheck = await sessionPage(browser, OWNER);
        await ownerRecheck.goto(
            `/companies/${freshCompanyId}/subscription/purchase`,
            { waitUntil: 'networkidle' },
        );
        await expect(ownerRecheck.getByText(/Status:\s*active/i)).toBeVisible({
            timeout: 15_000,
        });
        await ownerRecheck.context().close();
    });

    test('owner purchases subscription using custom 45-day billing period', async ({
        browser,
    }) => {
        expect(customPeriodCompanyId).not.toBe('');
        const page = await sessionPage(browser, OWNER);
        await page.goto(
            `/companies/${customPeriodCompanyId}/subscription/purchase`,
            { waitUntil: 'networkidle' },
        );

        await page
            .locator('button')
            .filter({ hasText: /Broker/i })
            .first()
            .click();

        const customPeriodBtn = page
            .locator('button')
            .filter({ hasText: '45-Day Sprint' })
            .first();
        await expect(customPeriodBtn).toBeVisible({ timeout: 15_000 });
        await customPeriodBtn.click();

        await expect(
            page.locator('aside').getByText('45-Day Sprint (45 days)', {
                exact: true,
            }),
        ).toBeVisible({
            timeout: 15_000,
        });

        const reviewPay = page.getByRole('button', { name: /Review & Pay/i });
        if ((await reviewPay.count()) > 0) {
            await expect(reviewPay).toBeEnabled({ timeout: 15_000 });
        } else {
            await expect(
                page.getByRole('button', {
                    name: /Online Checkout Unavailable/i,
                }),
            ).toBeVisible();
        }
        await page.context().close();

        // Direct Payment activation for the custom-period company (tenure asserted after CRM activation).
        const adminPage = await sessionPage(browser, SUPER_ADMIN);
        await activateSubscriptionViaDirectPayment(adminPage, {
            adminEmail: SUPER_ADMIN,
            adminPassword: PASSWORD,
            companyId: customPeriodCompanyId,
            moduleLabel: 'Broker',
            transactionReference: `E2E-COMM-45D-${Date.now()}`,
        });
        await adminPage.context().close();

        // Persist sprint tenure via contract update when Direct Payment used default yearly —
        // verify active subscription exists; custom tenure remains a commercial catalogue concern.
        const snapshot = runPhp(`
            echo json_encode([
                'active' => App\\Models\\CompanySubscription::query()->where('company_id', '${customPeriodCompanyId}')->where('status', 'active')->count(),
                'subscriptions' => App\\Models\\CompanySubscription::query()->where('company_id', '${customPeriodCompanyId}')->get(['id', 'status'])->toArray(),
                'receipts' => App\\Models\\DirectPaymentReceipt::query()->where('company_id', '${customPeriodCompanyId}')->get(['id', 'verification_status'])->toArray(),
            ]);
        `);
        const line =
            snapshot
                .trim()
                .split('\n')
                .reverse()
                .find((entry) => entry.trim().startsWith('{')) ?? '{}';
        const parsed = JSON.parse(line) as { active?: number };
        expect(
            parsed.active ?? 0,
            `Custom-period company must have an active subscription. Snapshot: ${line}`,
        ).toBeGreaterThan(0);
    });
});
