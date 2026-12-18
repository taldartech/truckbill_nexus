import { expect, test } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';

test.describe('Broker Operational Reports', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('renders Broker report tabs and exports Dispatch CSV at 1366x800', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize({ width: 1366, height: 800 });

        await loginAndEnterBrokerBranch(page);

        await page.goto('/broker/reports');
        await expect(page.getByText('Dispatch Report')).toBeVisible();
        await expect(
            page.getByText('Please generate the report by selecting Dates.'),
        ).toBeVisible();

        const tabs = [
            { key: 'transporter', heading: 'Transporter Report' },
            { key: 'pending_memo', heading: 'Pending Memo / POD' },
            { key: 'pending_invoice', heading: 'Pending Invoice' },
            {
                key: 'vouchers',
                heading:
                    'Voucher Disbursement Report (Bank / Cash / Pump / Advance)',
            },
            {
                key: 'tds',
                heading: 'TDS Payable Report (Transporters u/s 194C)',
            },
            {
                key: 'shortage_damage',
                heading: 'Shortage, Damage & Adjustments Report',
            },
            { key: 'dispatch', heading: 'Dispatch Report' },
        ];

        for (const tab of tabs) {
            await page.getByTestId(`broker-report-tab-${tab.key}`).click();
            await expect(page.getByText(tab.heading)).toBeVisible();
            await expect(
                page.getByText(
                    'Please generate the report by selecting Dates.',
                ),
            ).toBeVisible();
        }

        // Legacy parity: Dispatch requires Start/End dates before generating.
        await page.getByTestId('broker-report-tab-dispatch').click();
        await page.locator('#from_date').fill('2020-01-01');
        await page.locator('#to_date').fill('2030-12-31');
        await page.getByRole('button', { name: 'Apply' }).click();
        await expect(page.getByText('Dispatch Report')).toBeVisible();

        const exportHref = await page
            .getByTestId('broker-report-export-csv')
            .getAttribute('href');
        expect(exportHref).toContain('/broker/reports/export?report=dispatch');
        expect(exportHref).toContain('from_date=');
        expect(exportHref).toContain('to_date=');

        await page.screenshot({
            path: 'storage/visual-certification/stage4-broker-reports.png',
            fullPage: false,
        });
    });
});
