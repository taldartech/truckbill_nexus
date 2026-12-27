import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page } from '@playwright/test';
import {
    loginAndEnterBrokerBranch,
    selectMarketVehicle,
} from './fixtures/broker-workflow';
import { selectFirstOwnVehicle } from './fixtures/ownfleet-workflow';

const OUT_DIR = path.resolve(
    process.cwd(),
    'storage/visual-certification/stage8-final',
);

async function snap(page: Page, name: string, fullPage = true): Promise<void> {
    fs.mkdirSync(OUT_DIR, { recursive: true });
    await page.waitForTimeout(250);
    await page.screenshot({
        path: path.join(OUT_DIR, `${name}.png`),
        fullPage,
    });
}

test.describe('Stage 8 — Final Browser & Visual Certification (1366x800)', () => {
    test.beforeEach(async ({ page }) => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        await page.setViewportSize({ width: 1366, height: 800 });
    });

    test('truck-first Bilty, Payee cancel reset, Vehicle switching, OwnFleet planning, Unified Register & Accounting screenshots', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        await loginAndEnterBrokerBranch(page);

        // 1. Unified Bilty Register & absence of standalone Trip navigation (§12-§13)
        await page.goto('/lorry-receipts');
        await expect(
            page.getByRole('heading', { name: 'Bilty Register' }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: /Start Trip|Active Trips/i }),
        ).toHaveCount(0);
        await snap(page, '01-unified-bilty-register-1366');

        // 2. Truck-First Bilty Screen (§5)
        await page.goto('/lorry-receipts/create');
        await expect(
            page.getByRole('heading', {
                name: /Add New Good Receipt \(Bilty\)/i,
            }),
        ).toBeVisible();
        await expect(page.locator('#vehicle_id-trigger')).toBeVisible();
        await expect(page.getByText('Goods Description')).toHaveCount(0);
        await expect(
            page.locator('#billing_customer_party_id-trigger'),
        ).toBeVisible();
        await snap(page, '02-truck-first-gate-1366');

        // 3. Market Vehicle -> Broker Bilty, Payee cancel resets Pay To (§7)
        await selectMarketVehicle(page);
        await expect(page.getByText('Goods Description').first()).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Truck Owner' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Agency' }),
        ).toBeVisible();
        await expect(page.locator('#trip_start_at')).toHaveCount(0);

        const ownerPill = page.getByRole('button', { name: 'Truck Owner' });
        if (!(await ownerPill.isDisabled())) {
            await ownerPill.click();
            const payeeDialog = page
                .getByRole('dialog')
                .filter({ hasText: 'Confirm Pay To' });
            await expect(payeeDialog).toBeVisible({ timeout: 10_000 });
            await page.waitForTimeout(400);
            await snap(page, '03-payee-confirmation-1366', false);
            await payeeDialog
                .getByRole('button', { name: /Back to edit|Cancel/i })
                .click();
            await expect(payeeDialog).toBeHidden();
            expect(
                await page
                    .locator('input[name="intended_payee_type"]')
                    .inputValue(),
            ).toBe('');

            // Re-open Pay To Owner and confirm so Vehicle Switch detects incompatible Broker Payee data (§6).
            await ownerPill.click();
            await expect(payeeDialog).toBeVisible({ timeout: 10_000 });
            await payeeDialog
                .getByRole('button', { name: 'Confirm Payee' })
                .click();
            await expect(payeeDialog).toBeHidden();
        } else {
            await page.locator('#from_text').fill('Mumbai Hub');
        }

        // Enter compatible common field before switching Vehicle (§6).
        await page
            .locator('input[name="goods[0][goods_description]"]')
            .fill('Preserved compatible cargo');
        await snap(page, '04-broker-bilty-loaded-1366');

        // 4. Vehicle Switch Market -> Own triggers discard confirmation, clears Broker fields, preserves common fields (§6, §8)
        await selectFirstOwnVehicle(page);
        const switchDialog = page
            .getByRole('dialog')
            .filter({ hasText: 'Switch Truck?' });
        await expect(switchDialog).toBeVisible({ timeout: 10_000 });
        await snap(page, '05-vehicle-switch-confirm-1366', false);
        await switchDialog
            .getByRole('button', { name: 'Switch Truck' })
            .click();
        await expect(switchDialog).toBeHidden();

        // Compatible common field preserved; OwnFleet fields visible; Broker-only Pay To / Agency hidden (§6, §8)
        await expect(
            page.locator('input[name="route_legs[0][goods_description]"]'),
        ).toHaveValue('Preserved compatible cargo');
        await expect(
            page.getByTestId('ownfleet-one-way-section'),
        ).toBeVisible({ timeout: 10_000 });
        await expect(page.getByTestId('ownfleet-step1-metrics')).toBeVisible();
        await expect(page.locator('#trip_expected_end_at')).toBeVisible();
        await expect(page.locator('#planned_diesel_liters')).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Truck Owner' }),
        ).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Agency' })).toHaveCount(
            0,
        );
        await snap(page, '06-ownfleet-bilty-loaded-1366');

        // 5. Capture operational downstream screens at 1366x800 (§25)
        await page.goto('/broker/linked-bilties/create');
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await snap(page, '07-linked-bilty-create-1366');

        await page.goto('/broker/lorry-hires');
        await expect(
            page.getByRole('heading', { name: 'Good Hires', level: 1 }),
        ).toBeVisible();
        await snap(page, '08-broker-lorry-hires-1366');

        const hireViewLink = page
            .getByRole('link', { name: 'Open lorry hire' })
            .first();
        if ((await hireViewLink.count()) > 0) {
            await hireViewLink.click();
            await expect(page).toHaveURL(/\/broker\/lorry-hires\/[0-9a-f-]+/);
            await expect(
                page.getByText(/Hire Charges|Good Hire|Lorry Hire/i).first(),
            ).toBeVisible();
            await snap(page, '09-broker-lorry-hire-view-1366');
        }

        await page.goto('/broker/reports');
        await expect(
            page.getByText('Dispatch Report').first(),
        ).toBeVisible();
        await snap(page, '10-broker-reports-1366');

        // OwnFleet Manage Expenses via seeded/existing trip or OwnFleet LR link
        await page.goto('/lorry-receipts');
        const manageExpensesLink = page
            .getByRole('link', { name: 'Manage Expenses' })
            .first();
        if ((await manageExpensesLink.count()) > 0) {
            await manageExpensesLink.click();
            await expect(page).toHaveURL(/\/trips\/[^/]+\/expenses/, {
                timeout: 20_000,
            });
            await expect(
                page.getByRole('heading', { name: 'Manage Expenses' }),
            ).toBeVisible();
            await snap(page, '11-ownfleet-manage-expenses-1366');
        }

        await page.goto('/invoices?source=own_fleet');
        await expect(
            page.getByRole('heading', { name: 'Invoices' }),
        ).toBeVisible();
        await snap(page, '12-ownfleet-trip-invoices-1366');

        // Independent Partload screens
        await page.goto('/partload/bilties/create');
        await expect(
            page.getByText(/Add Partload Bilty/i).first(),
        ).toBeVisible();
        await snap(page, '13-partload-bilty-create-1366');

        await page.goto('/partload/pending-loading');
        await expect(page.getByText(/Pending Loading/i).first()).toBeVisible();
        await snap(page, '14-partload-pending-loading-1366');

        await page.goto('/partload/challans');
        await expect(page.getByText(/Challans/i).first()).toBeVisible();
        await snap(page, '15-partload-challans-1366');

        await page.goto('/partload/inwards');
        await expect(page.getByText(/Inward Register/i).first()).toBeVisible();
        await snap(page, '16-partload-inwards-1366');

        await page.goto('/partload/delivery-receipts');
        await expect(
            page.getByText(/Delivery Receipts/i).first(),
        ).toBeVisible();
        await snap(page, '17-partload-delivery-receipts-1366');

        await page.goto('/invoices?source=partload');
        await expect(
            page.getByRole('heading', { name: 'Invoices' }),
        ).toBeVisible();
        await snap(page, '18-partload-invoices-1366');

        // Accounting Gateway + Reconciliation
        await page.goto('/accounting');
        await expect(page.getByText(/Accounting/i).first()).toBeVisible();
        await snap(page, '19-accounting-gateway-1366');

        await page.goto('/accounting/reports/reconciliation');
        await expect(
            page.getByRole('heading', { name: 'GL reconciliation' }),
        ).toBeVisible();
        await expect(
            page.getByText('Operational Revenue vs GL Income'),
        ).toBeVisible();
        await expect(
            page.getByText(
                /Operational profitability reconciles with General Ledger P&L\.|Variance reflects pre-cutover operational history/,
            ),
        ).toBeVisible();
        await expect(
            page.locator('tbody').getByText('Reconciled', { exact: true }),
        ).toHaveCount(4);
        await expect(
            page.locator('tbody').getByText('Variance', { exact: true }),
        ).toHaveCount(0);
        await snap(page, '20-accounting-reconciliation-1366');
    });
});
