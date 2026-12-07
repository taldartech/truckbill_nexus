import { expect, test } from '@playwright/test';
import { loginAs } from '../fixtures/auth';
import { confirmBranchEntryDialog } from '../fixtures/branch-entry';
import {
    e2eEmails,
    e2ePassword,
    expectOwnerHome,
    fillCompanyCreateForm,
    uniqueCompanyIds,
} from '../fixtures/company-create';

/**
 * Full session-independent Owner onboarding journey (§71):
 * Owner login -> Company creation -> Confirmation -> Actual Company creation ->
 * Subscription selection -> Branch creation -> User creation & branch access ->
 * Workspace entry -> Return to Owner Portal.
 *
 * Requires: `php artisan e2e:seed-company-create` and a running app.
 */
test.describe('company creation & onboarding workflow', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_COMPANY_CREATE !== '1',
            'Set E2E_REQUIRE_COMPANY_CREATE=1 after e2e:seed-company-create.',
        );
    });

    test('Scenario A — owner completes full company, subscription, branch, user & workspace entry onboarding', async ({
        page,
    }) => {
        const consoleErrors: string[] = [];
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        const password = e2ePassword();
        await loginAs(page, e2eEmails.owner, password, {
            forceFreshLogin: true,
        });

        await page.goto('/workspace');
        await expectOwnerHome(page);

        // Step 2: Navigate to Company creation from Owner Dashboard (no company switcher)
        const createLink = page.getByRole('link', {
            name: /create (a new )?company/i,
        });
        await expect(createLink.first()).toBeVisible({ timeout: 15_000 });
        await createLink.first().click();

        await expect(page).toHaveURL(/\/management\/companies\/create\/?$/);
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);

        // Step 3 & 4: Fill form without initial branch, confirm dialog, verify creation
        const ids = uniqueCompanyIds('E2E Onboard Co');
        await fillCompanyCreateForm(page, {
            ...ids,
            createInitialBranch: false,
        });

        await expect(page).toHaveURL(
            /\/management\/companies\/([0-9a-f-]{36})\/branches\/create/,
            { timeout: 20_000 },
        );
        const companyIdMatch = page
            .url()
            .match(
                /\/management\/companies\/([0-9a-f-]{36})\/branches\/create/,
            );
        expect(companyIdMatch).not.toBeNull();
        const companyId = companyIdMatch![1];

        // Verify persisted company appears in global Companies register
        await page.goto('/management/companies');
        await expect(page.getByText(ids.name).first()).toBeVisible({
            timeout: 15_000,
        });
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);

        // Step 5: Create first Branch via company-addressed Create Branch + confirmation dialog
        await page.goto(`/management/companies/${companyId}/branches/create`);
        const branchName = `Onboard HO ${Date.now().toString().slice(-4)}`;
        await page.locator('#branch-name').fill(branchName);
        await page.getByRole('button', { name: /^Create branch$/i }).click();

        const branchDialog = page.getByRole('dialog');
        await expect(
            branchDialog.getByRole('heading', { name: /Confirm New Branch/i }),
        ).toBeVisible({ timeout: 10_000 });
        await branchDialog.getByTestId('confirmation-confirm').click();

        await expect(page).toHaveURL(/\/management\/branches/, {
            timeout: 20_000,
        });
        await page.locator('#company').selectOption(companyId);
        await page.getByRole('button', { name: /apply/i }).click();
        await expect(page.getByText(branchName).first()).toBeVisible({
            timeout: 15_000,
        });

        // Step 6: Applicable subscription selection (activate Broker plan via checkout)
        await page.goto(
            `/management/companies/${companyId}/subscription/purchase`,
        );
        await expect(
            page.getByRole('heading', { name: '1. Select Modules' }),
        ).toBeVisible({ timeout: 15_000 });

        await page
            .locator('button')
            .filter({ hasText: /Broker/i })
            .first()
            .click();
        const reviewPay = page.getByRole('button', { name: /Review & Pay/i });
        await expect(reviewPay).toBeEnabled({ timeout: 15_000 });
        await reviewPay.click();

        await expect(page).toHaveURL(
            new RegExp(
                `/management/companies/${companyId}/subscription/checkout/`,
            ),
            { timeout: 20_000 },
        );
        test.skip(
            true,
            'Simulated payment UI removed — activate subscriptions via verified Direct Payment',
        );

        await expect(page).toHaveURL(
            new RegExp(
                `/management/companies/${companyId}/subscription/purchase`,
            ),
            { timeout: 20_000 },
        );
        await expect(page.getByText(/Status:\s*active/i)).toBeVisible({
            timeout: 15_000,
        });

        // Step 7: Create User and assign explicit branch role via confirmation dialog
        await page.goto(`/management/users/create?company=${companyId}`);
        await expect(
            page.getByRole('heading', { name: /Add user/i }),
        ).toBeVisible({ timeout: 15_000 });

        const staffEmail = `e2e.staff.${Date.now()}@truckbill.test`;
        await page.locator('#name').fill('E2E Onboarding Operator');
        await page.locator('#email').fill(staffEmail);
        await page.locator('#branch-0-0').selectOption({ label: branchName });
        await page.locator('#role-0-0').selectOption({ index: 1 });
        await page.getByRole('button', { name: /Save user access/i }).click();

        const userDialog = page.getByRole('dialog');
        await expect(
            userDialog.getByRole('heading', { name: /Confirm User Access/i }),
        ).toBeVisible({ timeout: 10_000 });
        await expect(userDialog).toContainText(branchName);
        await userDialog.getByTestId('confirmation-confirm').click();

        await expect(page).toHaveURL(/\/management\/users/, {
            timeout: 20_000,
        });
        await expect(page.getByText(staffEmail).first()).toBeVisible({
            timeout: 15_000,
        });

        // Step 8 & 9: Enter Branch Panel -> /operations workspace -> Return to Owner Portal
        await page.goto(`/management/branches?company=${companyId}`);
        await expect(page.getByText(branchName).first()).toBeVisible({
            timeout: 15_000,
        });
        await page
            .getByRole('button', { name: 'Enter Branch Panel' })
            .first()
            .click();
        await confirmBranchEntryDialog(page);

        await expect(page).toHaveURL(/\/operations\/?$/, { timeout: 20_000 });
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'Dashboard',
        );
        await expect(page.getByTestId('app-topbar-context')).toContainText(
            ids.name,
        );
        await expect(page.getByTestId('app-topbar-context')).toContainText(
            branchName,
        );
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);

        await page
            .getByRole('button', { name: 'Return to Owner Portal' })
            .click();
        await expectOwnerHome(page);

        const runtimeErrors = consoleErrors.filter(
            (text) =>
                !text.includes('Download the React DevTools') &&
                !text.includes('Browser logger active'),
        );
        expect(runtimeErrors).toEqual([]);
    });

    test('Scenario B — zero-company customer creates first company from no-access, receives eligible trial & enters workspace', async ({
        page,
    }) => {
        const password = e2ePassword();
        await loginAs(page, e2eEmails.noCompany, password, {
            forceFreshLogin: true,
        });

        await page.goto('/workspace');
        await page.waitForURL(
            /no-access|companies\/create|management|workspace/,
        );

        if (!page.url().includes('/management/companies/create')) {
            if (!page.url().includes('no-access')) {
                await page.goto('/workspace/no-access');
            }
            const createCta = page.getByRole('link', {
                name: /create company/i,
            });
            await expect(createCta).toBeVisible({ timeout: 15_000 });
            await createCta.click();
        }

        await expect(page).toHaveURL(/\/management\/companies\/create/);
        const ids = uniqueCompanyIds('E2E First Co');
        await fillCompanyCreateForm(page, {
            ...ids,
            createInitialBranch: true,
            initialBranchName: 'First Head Office',
        });

        await expectOwnerHome(page);
        await expect(page.getByText(ids.name).first()).toBeVisible({
            timeout: 15_000,
        });

        // First eligible company receives Trial status on Subscriptions
        await page.goto('/management/subscriptions');
        await expect(
            page
                .locator('tr')
                .filter({ hasText: ids.name })
                .getByText(/Trial/i)
                .first(),
        ).toBeVisible({ timeout: 15_000 });

        // Enter Head Office branch workspace
        await page.goto('/management/branches');
        await expect(page.getByText('First Head Office').first()).toBeVisible({
            timeout: 15_000,
        });
        await page
            .getByRole('button', { name: 'Enter Branch Panel' })
            .first()
            .click();
        await confirmBranchEntryDialog(page);

        await expect(page).toHaveURL(/\/operations\/?$/, { timeout: 20_000 });
        await expect(page.getByTestId('app-topbar-context')).toContainText(
            ids.name,
        );
    });

    test('Scenario C — internal identity cannot access customer company create', async ({
        page,
    }) => {
        const password = e2ePassword();
        await loginAs(page, e2eEmails.internal, password, {
            forceFreshLogin: true,
        });

        const response = await page.goto('/management/companies/create');
        expect(response?.status()).toBe(403);
        await expect(
            page.getByText(
                /only active customer identities may create companies/i,
            ),
        ).toBeVisible();
    });
});
