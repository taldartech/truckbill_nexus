import { expect, test, type Page } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';

const SCREENSHOT_DIR = 'storage/visual-certification/driver-type';

async function capture(page: Page, name: string): Promise<void> {
    await page.screenshot({
        path: `${SCREENSHOT_DIR}/${name}.png`,
        fullPage: true,
    });
}

async function selectGeography(page: Page): Promise<void> {
    const panel = page.locator('[data-searchable-combobox-panel]');
    await page.locator('#state_id-trigger').click();
    await page.getByPlaceholder(/search state/i).fill('Maharashtra');
    await panel.getByRole('option', { name: /^Maharashtra$/i }).click();
    await page.locator('#city_id-trigger').click();
    await page.getByPlaceholder(/search city/i).fill('Pune');
    await panel.getByRole('option', { name: /^Pune$/i }).click();
}

async function openDriverSelector(page: Page): Promise<void> {
    await page.locator('#primary_driver_party_id-trigger').click();
    await expect(
        page.locator('[data-searchable-combobox-panel]'),
    ).toBeVisible();
}

async function searchDriverOptions(
    page: Page,
    term: string,
): Promise<string[]> {
    await openDriverSelector(page);
    await page
        .getByPlaceholder(/search/i)
        .last()
        .fill(term);
    const options = page
        .locator('[data-searchable-combobox-panel]')
        .getByRole('option');
    await expect(options.first()).toBeVisible({ timeout: 15_000 });
    await page.waitForTimeout(800);

    return (await options.allInnerTexts()).map((text) => text.trim());
}

test.describe('Driver Type is module specific on a single Driver Master', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Broker + OwnFleet company: mandatory Driver Type, badges and filter in Driver Master', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        const name = `E2E Temp Driver ${Date.now().toString().slice(-6)}`;

        await page.goto('/drivers/create');
        const type = page.locator('#driver_type');
        await expect(type).toBeVisible();
        await expect(type).toHaveAttribute('required', '');
        await expect(page.locator('label[for="driver_type"]')).toHaveAttribute(
            'data-required',
            'true',
        );
        await expect(type.locator('option')).toHaveText([
            'Permanent',
            'Temporary',
        ]);
        await expect(type.locator('option[value="market"]')).toHaveCount(0);
        await capture(page, '01-ownfleet-driver-master-create');

        await page.locator('#name').fill(name);
        await page.locator('#contact_number').fill('9822200111');
        await selectGeography(page);
        await type.selectOption('temporary');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const review = page.getByRole('dialog');
        await expect(review).toContainText('Temporary');
        await review.getByRole('button', { name: /Confirm/i }).click();
        await expect(page).toHaveURL(/\/drivers\/[0-9a-f-]+$/, {
            timeout: 20_000,
        });

        await page.goto(`/drivers?q=${encodeURIComponent(name)}`);
        const row = page.locator('tbody tr').filter({ hasText: name }).first();
        await expect(row.getByTestId('driver-type-cell')).toHaveText(
            'Temporary',
        );
        await capture(page, '02-driver-master-temporary-badge');

        await page.goto('/drivers?driver_type=permanent');
        await expect(
            page.getByRole('columnheader', { name: 'Driver Type' }),
        ).toBeVisible();
        await expect(page.locator('#driver-type')).toHaveValue('permanent');
        const cells = page.getByTestId('driver-type-cell');
        await expect(cells.first()).toBeVisible();
        for (const text of await cells.allInnerTexts()) {
            expect(text.trim()).toBe('Permanent');
        }
        await expect(page.getByText(name)).toHaveCount(0);
        await capture(page, '03-driver-master-permanent-filter');

        await page.goto('/drivers?driver_type=temporary');
        for (const text of await page
            .getByTestId('driver-type-cell')
            .allInnerTexts()) {
            expect(text.trim()).toBe('Temporary');
        }
    });

    test('Broker selectors list only Temporary drivers, OwnFleet lists both, Broker Quick Add hides the type', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        await loginAndEnterBrokerBranch(page);
        const quickName = `E2E Quick Broker ${Date.now().toString().slice(-6)}`;

        await page.goto('/vehicles/create');
        await page.locator('select#ownership').selectOption('market');
        const marketOptions = await searchDriverOptions(page, 'Alpha');
        expect(marketOptions.join('|')).toContain('Alpha Substitute Driver');
        expect(marketOptions.join('|')).not.toContain('Alpha Primary Driver');
        await capture(page, '04-market-vehicle-temporary-only');
        await page.keyboard.press('Escape');

        await page
            .locator('div.md\\:col-span-2', {
                has: page.locator('#primary_driver_party_id-trigger'),
            })
            .getByRole('button', { name: 'Add', exact: true })
            .click();
        const sheet = page.getByRole('dialog');
        await expect(sheet.locator('#quick-party-name')).toBeVisible();
        await expect(sheet.locator('#quick-party-driver_type')).toHaveCount(0);
        await capture(page, '05-broker-quick-add-no-driver-type');
        await sheet.locator('#quick-party-name').fill(quickName);
        await sheet.locator('#quick-party-contact_number').fill('9822200222');
        await sheet.getByRole('button', { name: 'Review & create' }).click();
        const confirm = page.getByRole('dialog', { name: 'Confirm Driver' });
        await expect(confirm.getByTestId('driver-type')).toHaveText(
            'Temporary',
        );
        await confirm.getByRole('button', { name: 'Confirm & Create' }).click();
        await expect(
            page.locator('#primary_driver_party_id-trigger'),
        ).toContainText(quickName);

        await page.goto('/vehicles/create');
        await page.locator('select#ownership').selectOption('own');
        const ownOptions = await searchDriverOptions(page, 'Alpha');
        expect(ownOptions.join('|')).toContain('Alpha Primary Driver');
        expect(ownOptions.join('|')).toContain('Alpha Substitute Driver');
        await capture(page, '06-own-vehicle-both-types');

        await page.goto(`/drivers?q=${encodeURIComponent(quickName)}`);
        await expect(
            page
                .locator('tbody tr')
                .filter({ hasText: quickName })
                .getByTestId('driver-type-cell'),
        ).toHaveText('Temporary');
    });

    test('Broker-only company: Driver Type is hidden and Temporary is assigned automatically', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize({ width: 1366, height: 900 });
        const { password } = demoCredentials();
        await loginAs(page, 'owner.broker@demo.test', password);
        await page.goto('/branches');
        await page
            .locator('#company')
            .selectOption({ label: 'Demo Broker Express' });
        await page.getByRole('button', { name: /apply/i }).click();
        await page
            .locator('table tbody tr')
            .filter({ hasText: 'Demo Broker Express' })
            .first()
            .getByRole('button', { name: 'Enter Branch Panel' })
            .click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: /^Enter branch$/i })
            .click();
        await expect(page).toHaveURL(/\/dashboard\/?$/, { timeout: 20_000 });

        const name = `E2E Broker Only ${Date.now().toString().slice(-6)}`;
        await page.goto('/drivers/create');
        await expect(page.locator('#name')).toBeVisible();
        await expect(page.locator('#driver_type')).toHaveCount(0);
        await capture(page, '07-broker-only-driver-create');
        await page.locator('#name').fill(name);
        await page.locator('#contact_number').fill('9822200333');
        await selectGeography(page);
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const review = page.getByRole('dialog');
        await expect(review).toContainText('Temporary');
        await review.getByRole('button', { name: /Confirm/i }).click();
        await expect(page).toHaveURL(/\/drivers\/[0-9a-f-]+$/, {
            timeout: 20_000,
        });

        await page.goto(`/drivers?q=${encodeURIComponent(name)}`);
        await expect(
            page
                .locator('tbody tr')
                .filter({ hasText: name })
                .getByTestId('driver-type-cell'),
        ).toHaveText('Temporary');
        await capture(page, '08-broker-only-driver-master');
    });
});
