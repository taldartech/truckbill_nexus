import { expect, test, type Page } from '@playwright/test';
import {
    fillOperationalMt,
    loginAndEnterBrokerBranch,
    openGoodHiresRegister,
} from '../fixtures/broker-workflow';

const SHOTS = 'storage/visual-certification/form-input-confirmation';
const LAPTOP = { width: 1366, height: 768 };
/** Picks the demo market truck whose owner has not submitted the TDS declaration. */
async function pickUndeclaredOwnerTruck(page: Page): Promise<string> {
    await page.locator('#vehicle_id-trigger').click();
    const option = page
        .getByRole('listbox')
        .getByRole('option', { name: /No Declaration/ })
        .first();
    await expect(option).toBeVisible({ timeout: 10_000 });
    const registration = (await option.innerText()).split('\n')[0].trim();
    await option.click();

    return registration;
}

function reviewValue(page: Page, label: string) {
    return page
        .getByRole('dialog')
        .locator('dt', { hasText: new RegExp(`^${label}$`) })
        .locator('xpath=following-sibling::dd[1]');
}

test.describe('Form input and global confirmation improvements', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Pay To confirmation shows the payee profile and Units are optional unless Per Unit', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize(LAPTOP);
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');
        await expect(page.locator('#vehicle_id-trigger')).toBeVisible();

        const truck = await pickUndeclaredOwnerTruck(page);
        const truckOwner = page.getByRole('button', {
            name: 'Truck Owner',
            exact: true,
        });
        if (
            (await page
                .getByRole('heading', { name: 'Confirm Pay To' })
                .count()) === 0
        ) {
            await truckOwner.click();
        }
        const dialog = page.getByRole('dialog');
        await expect(
            dialog.getByRole('heading', { name: 'Confirm Pay To' }),
        ).toBeVisible({ timeout: 10_000 });
        await expect(dialog.getByRole('region', { name: 'Tax' })).toBeVisible({
            timeout: 10_000,
        });
        await expect(
            dialog.getByRole('region', { name: 'General' }),
        ).toBeVisible();
        await expect(reviewValue(page, 'Payee Type')).toHaveText('Owner');
        await expect(reviewValue(page, 'Associated Truck')).toContainText(
            truck,
        );
        const declaration = dialog.getByTestId('declaration-status');
        await expect(declaration).toHaveAttribute('data-badge-tone', 'warning');
        await expect(declaration).toHaveText('Declaration Not Submitted');
        await expect(dialog.getByTestId('payee-tds-rate')).toContainText('%');
        await expect(dialog.getByTestId('confirmation-warnings')).toContainText(
            'Declaration Not Submitted',
        );
        await expect(
            dialog.getByRole('button', { name: 'Confirm Payee' }),
        ).toBeEnabled();
        await page.screenshot({ path: `${SHOTS}/pay-to-confirmation.png` });
        await dialog.getByRole('button', { name: 'Confirm Payee' }).click();
        await expect(dialog).toBeHidden();

        const units = page.locator('#goods_0_package_count');
        const unitsLabel = page.locator('label[for="goods_0_package_count"]');
        await expect(units).toHaveValue('');
        await expect(unitsLabel).not.toHaveAttribute('data-required', 'true');
        await expect(units).not.toHaveAttribute('required', '');

        await fillOperationalMt(page, 'Actual weight MT row 1', '7.5');
        await fillOperationalMt(page, 'Charged weight MT row 1', '8');
        await expect(page.getByLabel('Actual weight MT row 1')).toHaveValue(
            '7.500',
        );
        await expect(units).toHaveValue('');

        await page
            .locator('select[name="goods[0][freight_rate_type]"]')
            .selectOption('per_package_unit');
        await expect(unitsLabel).toHaveAttribute('data-required', 'true');
        await expect(units).toHaveAttribute('required', '');

        await units.fill('5');
        await page.getByLabel('Weight per unit MT row 1').fill('1.2');
        await expect(page.getByLabel('Actual weight MT row 1')).toHaveValue(
            '6.000',
        );
        await page.screenshot({
            path: `${SHOTS}/units-per-unit-required.png`,
            fullPage: true,
        });
    });

    test('Memo / POD dialog keeps values, uses the styled upload and aligned headings', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize(LAPTOP);
        await loginAndEnterBrokerBranch(page);
        await page.goto('/broker/lorry-hires?pending_memo=1');
        await page.locator('tbody input[type="checkbox"]').first().check();
        await page
            .getByRole('button', { name: 'Memo / POD', exact: true })
            .click();

        const dialog = page.getByTestId('memo-pod-modal');
        await expect(
            dialog.getByRole('heading', { name: 'Memo / POD ID Assignment' }),
        ).toBeVisible({ timeout: 20_000 });
        const memoNumber = dialog.locator('#memo_number');
        await expect(memoNumber).toBeFocused();
        await page.keyboard.type('MEMO-UI-77');
        await expect(memoNumber).toHaveValue('MEMO-UI-77');
        await dialog.locator('#memo_date').fill('2026-11-02');

        const headerAlign = await dialog
            .locator('thead th')
            .evaluateAll((cells) =>
                cells.map((cell) => getComputedStyle(cell).textAlign),
            );
        expect(headerAlign).toEqual([
            'start',
            'start',
            'end',
            'end',
            'end',
            'end',
        ]);

        const upload = dialog.getByTestId('memo-common-pod-upload');
        await expect(upload.locator('label')).toBeVisible();
        await dialog.locator('#memo_pod_document').setInputFiles({
            name: 'memo-pod.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from('%PDF-1.4 memo'),
        });
        const selected = dialog.getByTestId('memo-pod-selected-file');
        await expect(selected).toContainText('memo-pod.pdf');
        await selected.getByRole('button', { name: /Remove/ }).click();
        await expect(selected).toHaveCount(0);
        await dialog.locator('#memo_pod_document').setInputFiles({
            name: 'memo-pod-2.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from('%PDF-1.4 memo 2'),
        });
        await expect(selected).toContainText('memo-pod-2.pdf');
        await expect(
            selected.getByRole('button', { name: 'Replace' }),
        ).toBeVisible();
        await page.screenshot({ path: `${SHOTS}/memo-pod-dialog.png` });

        await dialog.getByRole('button', { name: 'Review Memo / POD' }).click();
        const review = page.getByRole('dialog', {
            name: /^Confirm Memo \/ POD — 1 Bilty$/,
        });
        await expect(review).toBeVisible();
        await expect(review.getByText('MEMO-UI-77')).toBeVisible();
        await expect(review.getByText('memo-pod-2.pdf')).toBeVisible();
        await page.screenshot({ path: `${SHOTS}/memo-pod-confirmation.png` });
        await review.getByRole('button', { name: 'Back to edit' }).click();
        await expect(review).toBeHidden();

        await expect(memoNumber).toHaveValue('MEMO-UI-77');
        await expect(dialog.locator('#memo_date')).toHaveValue('2026-11-02');
        await expect(selected).toContainText('memo-pod-2.pdf');
        await dialog
            .getByRole('button', { name: 'Close', exact: true })
            .last()
            .click();
        await expect(dialog).toBeHidden();
    });

    test('Lorry Hire edit confirmation highlights changed amounts, direction and the remark', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await page.setViewportSize(LAPTOP);
        await loginAndEnterBrokerBranch(page);
        await openGoodHiresRegister(page);
        await page
            .getByTestId('good-hires-register')
            .locator('a[href$="/edit"]')
            .first()
            .click();
        await expect(page.locator('#lorry-hire-form')).toBeVisible({
            timeout: 15_000,
        });

        const rate = page.locator('#rate_0');
        const current = Number(await rate.inputValue());
        await rate.fill(String(current + 100));
        await page.locator('#edit_remark').fill('E2E rate increase review');
        await page.getByRole('button', { name: 'Review changes' }).click();

        const review = page.getByRole('dialog');
        await expect(
            review.locator('tr[data-change-direction="up"]').first(),
        ).toBeVisible({ timeout: 10_000 });
        await expect(review.getByText('Increased').first()).toBeVisible();
        await expect(
            review.getByTestId('confirmation-edit-remark'),
        ).toContainText('E2E rate increase review');
        await expect(
            review.locator('[data-review-tone="warning"]').first(),
        ).toBeVisible();
        await page.screenshot({ path: `${SHOTS}/lorry-hire-edit-review.png` });
        await review.getByRole('button', { name: 'Back to edit' }).click();
        await expect(review).toBeHidden();
    });
});
