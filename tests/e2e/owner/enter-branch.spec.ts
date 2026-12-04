import { expect, test } from '@playwright/test';
import { loginAs } from '../fixtures/auth';
import { confirmBranchEntryDialog } from '../fixtures/branch-entry';
import { e2eEmails, e2ePassword } from '../fixtures/company-create';
import { loadOwnerGlobalPanelFixture } from '../fixtures/owner-global-panel';

test.describe('Enter Branch Panel', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_COMPANY_CREATE !== '1',
            'Set E2E_REQUIRE_COMPANY_CREATE=1 after e2e:seed-company-create.',
        );
    });

    test('Owner Branches → Enter Branch Panel opens selected Branch Dashboard', async ({
        page,
    }) => {
        const consoleErrors: string[] = [];
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        await loginAs(page, e2eEmails.owner, e2ePassword());
        const fixture = loadOwnerGlobalPanelFixture();

        await page.goto('/management/branches');
        await expect(
            page.getByRole('heading', { name: 'Branches' }),
        ).toBeVisible();
        await page.locator('#company').selectOption(fixture.shared.company_id);
        await page.getByRole('button', { name: /apply/i }).click();
        await page.waitForURL(/company=/);
        await page.waitForLoadState('networkidle');

        const enterButtons = page.getByRole('button', {
            name: 'Enter Branch Panel',
        });
        await expect(enterButtons.first()).toBeVisible({ timeout: 15_000 });
        await expect(enterButtons).toHaveCount(2);

        await enterButtons.first().click();
        await confirmBranchEntryDialog(page);

        await expect(page).toHaveURL(/\/operations\/?$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'Dashboard',
        );
        await expect(page.getByTestId('app-topbar')).toBeVisible();
        await expect(page.getByTestId('app-topbar-context')).toContainText(
            fixture.shared.company_name,
        );
        await expect(page.getByText(/^Owner Panel$/i)).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Return to Owner Portal' }),
        ).toHaveCount(1);
        await expect(
            page.getByRole('button', { name: 'Return to Owner Portal' }),
        ).toBeVisible();
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);
        await expect(page.getByTestId('branch-context-readonly')).toHaveCount(
            0,
        );
        await page.getByRole('button', { name: 'Masters' }).click();
        await expect(
            page.getByRole('link', { name: 'Party Master' }),
        ).toBeVisible();

        // Return and enter the other shared branch.
        await page
            .getByRole('button', { name: 'Return to Owner Portal' })
            .click();
        await expect(page).toHaveURL(/\/management\/?$/);

        await page.goto('/management/branches');
        await page.locator('#company').selectOption(fixture.shared.company_id);
        await page.getByRole('button', { name: /apply/i }).click();
        await page.waitForURL(/company=/);
        await page.waitForLoadState('networkidle');
        await expect(enterButtons.nth(1)).toBeVisible();
        await enterButtons.nth(1).click();
        await confirmBranchEntryDialog(page);
        await expect(page).toHaveURL(/\/operations\/?$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'Dashboard',
        );
        await expect(page.getByTestId('app-topbar-context')).toBeVisible();

        // Mobile viewport — Enter Branch icon still reachable from Branches list.
        await page.goto('/management/branches');
        await page.setViewportSize({ width: 390, height: 844 });
        await page.locator('#company').selectOption(fixture.shared.company_id);
        await page.getByRole('button', { name: /apply/i }).click();
        await page.waitForURL(/company=/);
        await page.waitForLoadState('networkidle');
        await expect(
            page.getByRole('button', { name: 'Enter Branch Panel' }).first(),
        ).toBeVisible();

        const inertiaErrors = consoleErrors.filter(
            (text) =>
                !text.includes('Download the React DevTools') &&
                !text.includes('Browser logger active'),
        );
        expect(inertiaErrors).toEqual([]);
    });
});
