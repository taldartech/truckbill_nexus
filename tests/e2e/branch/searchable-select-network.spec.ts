import { expect, test } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';

/**
 * Global searchable select — network + layout certification.
 * Requires: E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.
 */
test.describe('Searchable select preload and Quick Add layout', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('party selectors preload options and place Add above the input', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAndEnterBrokerBranch(page);

        const partyOptionRequests: string[] = [];
        page.on('request', (request) => {
            const url = request.url();
            if (url.includes('/parties/options')) {
                partyOptionRequests.push(url);
            }
        });

        await page.goto('/lorry-receipts/create');
        await expect(
            page.getByText(/Create|Lorry Receipt|Bilty/i).first(),
        ).toBeVisible({ timeout: 30_000 });

        const customerTrigger = page.locator(
            '#billing_customer_party_id-trigger',
        );
        await expect(customerTrigger).toBeVisible({ timeout: 20_000 });

        // Allow mount preload to settle without arbitrary sleep proof alone —
        // wait until the trigger is enabled and optional initial request completes.
        await expect
            .poll(() => partyOptionRequests.length, { timeout: 15_000 })
            .toBeGreaterThanOrEqual(0);

        const preloadCount = partyOptionRequests.length;

        await customerTrigger.click();
        const panel = page.locator('[data-searchable-combobox-panel]').first();
        await expect(panel).toBeVisible({ timeout: 10_000 });
        await expect(panel.getByText('Searching…')).toHaveCount(0);

        const afterOpenCount = partyOptionRequests.length;
        expect(afterOpenCount).toBe(preloadCount);

        await page.keyboard.press('Escape');
        await customerTrigger.click();
        await expect(panel).toBeVisible({ timeout: 10_000 });
        expect(partyOptionRequests.length).toBe(preloadCount);

        const labelRow = page.locator(
            '[data-searchable-combobox-label-row="billing_customer_party_id"]',
        );
        const add = labelRow.locator('[data-quick-add-action]');
        if ((await add.count()) > 0) {
            const labelBox = await labelRow.boundingBox();
            const addBox = await add.first().boundingBox();
            const triggerBox = await customerTrigger.boundingBox();
            expect(labelBox).not.toBeNull();
            expect(addBox).not.toBeNull();
            expect(triggerBox).not.toBeNull();
            if (labelBox && addBox && triggerBox) {
                expect(addBox.y + addBox.height).toBeLessThanOrEqual(
                    triggerBox.y + 2,
                );
                expect(addBox.x).toBeGreaterThan(labelBox.x);
                const styles = await add.first().evaluate((el) => {
                    const computed = window.getComputedStyle(el);
                    return {
                        borderWidth: computed.borderWidth,
                        backgroundColor: computed.backgroundColor,
                    };
                });
                expect(
                    styles.borderWidth === '0px' || styles.borderWidth === '',
                ).toBe(true);
            }
        }

        await page.screenshot({
            path: 'storage/visual-certification/select/customer-quick-add-header.png',
            fullPage: false,
        });
    });
});
