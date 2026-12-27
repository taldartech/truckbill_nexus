import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import { loginAs } from '../fixtures/auth';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';
import { todayIsoDate } from '../fixtures/ist-dates';

const OWNER_A = 'owner.alpha@demo.test';
const OWNER_B = 'owner.beta@demo.test';
const SUPER_ADMIN = 'sa.demo.lifecycle@demo.test';
const SALES = 'sales.demo@demo.test';
const AUDIT_VIEW_ONLY = 'audit.viewonly@demo.test';
const REDACTION_REMARK = 'AUD-10 redaction fixture';
const SECRET_TOKEN = 'plain-secret-aud10';
const SECRET_TOKEN_REVISED = 'still-secret-aud10';

function demoPassword(): string {
    return (
        process.env.LOCAL_DEMO_PASSWORD ?? process.env.E2E_USER_PASSWORD ?? ''
    );
}

function evidenceDir(): string {
    return 'storage/app/e2e/audit-certification';
}

async function screenshot(page: Page, name: string): Promise<void> {
    fs.mkdirSync(evidenceDir(), { recursive: true });
    await page.screenshot({
        path: `${evidenceDir()}/${name}.png`,
        fullPage: true,
    });
}

test.describe('Audit Logs AUD-01…AUD-10', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1' || demoPassword() === '',
            'Set E2E_REQUIRE_DEMO=1 and LOCAL_DEMO_PASSWORD.',
        );
    });

    test('AUD-01 Owner applies company and date filters', async ({ page }) => {
        test.setTimeout(180_000);
        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await page.goto('/audit-logs');
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.locator('#company')).toBeVisible();
        await expect(page.locator('#date_from')).toBeVisible();
        await expect(page.locator('#date_to')).toBeVisible();

        const companySelect = page.locator('#company');
        const optionCount = await companySelect.locator('option').count();
        expect(optionCount).toBeGreaterThan(1);
        const firstCompanyValue = await companySelect
            .locator('option[value]:not([value=""])')
            .first()
            .getAttribute('value');
        expect(firstCompanyValue).toBeTruthy();
        await companySelect.selectOption(firstCompanyValue!);
        const today = todayIsoDate();
        await page.locator('#date_from').fill(today);
        await page.locator('#date_to').fill(today);
        await page.getByRole('button', { name: /Apply filters/i }).click();
        await expect(page).toHaveURL(/company=/);
        await expect(page).toHaveURL(/date_from=/);
        const nextPage = page
            .getByRole('link', { name: /^Next$|^2$/i })
            .first();
        if ((await nextPage.count()) > 0) {
            await nextPage.click();
            await expect(page).toHaveURL(/page=/);
        }
        await screenshot(page, 'aud-01-filters');
    });

    test('AUD-02 Owner opens detail and sees Field / Previous / Revised', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await page.goto('/audit-logs');
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({
            timeout: 20_000,
        });
        const details = page
            .getByRole('link', { name: /View details/i })
            .first();
        await expect(details).toBeVisible({ timeout: 20_000 });
        await details.click();
        await expect(page).toHaveURL(/\/audit-logs\/[0-9a-f-]+/i);
        await expect(
            page.getByRole('columnheader', { name: /^Field$/i }),
        ).toBeVisible({
            timeout: 15_000,
        });
        await expect(
            page.getByRole('columnheader', { name: /^Previous$/i }),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: /^Revised$/i }),
        ).toBeVisible();
        await expect(page.getByText(/Actor|acted/i).first()).toBeVisible();
        await screenshot(page, 'aud-02-detail');
    });

    test('AUD-03 Owner Reset filters clears query state', async ({ page }) => {
        test.setTimeout(120_000);
        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await page.goto('/audit-logs?q=AUD-10');
        await expect(page.locator('#q')).toHaveValue(/AUD-10/);
        await page.getByRole('button', { name: /Reset filters/i }).click();
        await expect(page).not.toHaveURL(/q=/);
        await expect(page.locator('#q')).toHaveValue('');
        await screenshot(page, 'aud-03-reset');
    });

    test('AUD-04 Owner Export CSV downloads matching rows', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await page.goto('/audit-logs');
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({
            timeout: 20_000,
        });
        const downloadPromise = page.waitForEvent('download', {
            timeout: 30_000,
        });
        await page.getByRole('link', { name: /Export CSV/i }).click();
        const download = await downloadPromise;
        const suggested = download.suggestedFilename();
        expect(suggested.toLowerCase()).toMatch(/csv|audit/);
        const filePath = await download.path();
        expect(filePath).toBeTruthy();
        const body = fs.readFileSync(filePath!, 'utf8');
        expect(body.length).toBeGreaterThan(20);
        expect(body).not.toContain(SECRET_TOKEN);
        expect(body).not.toContain(SECRET_TOKEN_REVISED);
        fs.mkdirSync(evidenceDir(), { recursive: true });
        fs.writeFileSync(`${evidenceDir()}/aud-04-export.csv`, body);
        await screenshot(page, 'aud-04-export');
    });

    test('AUD-05 Owner cannot see another owner company rows', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAs(page, OWNER_B, demoPassword(), { forceFreshLogin: true });
        await page.goto(
            `/audit-logs?q=${encodeURIComponent(REDACTION_REMARK)}`,
        );
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByText(REDACTION_REMARK)).toHaveCount(0);
        await screenshot(page, 'aud-05-isolation');
    });

    test('AUD-06 Internal with view opens Platform Audit', async ({ page }) => {
        test.setTimeout(180_000);
        await loginAs(page, SUPER_ADMIN, demoPassword(), {
            forceFreshLogin: true,
        });
        await page.goto('/admin/audit');
        await expect(page).toHaveURL(/\/admin\/audit/);
        await expect(
            page.getByRole('heading', { name: /audit/i }).first(),
        ).toBeVisible({ timeout: 20_000 });
        await screenshot(page, 'aud-06-platform');
    });

    test('AUD-07 Internal without view gets 403', async ({ page }) => {
        test.setTimeout(120_000);
        await loginAs(page, SALES, demoPassword(), { forceFreshLogin: true });
        const response = await page.goto('/admin/audit');
        const status = response?.status() ?? 0;
        const forbiddenCopy = page.getByText(/403|forbidden|unauthorized/i);
        const denied = status === 403 || (await forbiddenCopy.count()) > 0;
        expect(denied).toBe(true);
        await screenshot(page, 'aud-07-forbidden');
    });

    test('AUD-08 Internal export denied without export permission', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAs(page, AUDIT_VIEW_ONLY, demoPassword(), {
            forceFreshLogin: true,
        });
        const index = await page.goto('/admin/audit');
        expect(index?.status()).toBe(200);
        await expect(
            page.getByRole('link', { name: /Export CSV/i }),
        ).toHaveCount(0);
        const exportResponse = await page.goto('/admin/audit/export');
        expect(exportResponse?.status()).toBe(403);
        await screenshot(page, 'aud-08-export-denied');
    });

    test('AUD-09 Party / Bilty / Voucher View Audit History deep-link', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await enterDemoAlphaBranch(page);

        await page.goto('/parties');
        await expect(
            page.getByRole('heading', { name: /parties/i }),
        ).toBeVisible({
            timeout: 20_000,
        });
        const partyLink = page
            .getByRole('link', { name: 'View party' })
            .first();
        await expect(partyLink).toBeVisible({ timeout: 20_000 });
        await partyLink.click();
        const history = page.getByRole('button', {
            name: /View Audit History/i,
        });
        await expect(history).toBeVisible({ timeout: 20_000 });
        await history.click();
        await expect(page).toHaveURL(/\/audit-logs/);
        await expect(page).toHaveURL(/subject_type=|q=|company=/);
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({ timeout: 20_000 });
        await screenshot(page, 'aud-09-party-deeplink');

        await enterDemoAlphaBranch(page);
        await page.goto('/lorry-receipts');
        const lrLink = page.getByRole('link', { name: /View Bilty/i }).first();
        await expect(lrLink).toBeVisible({ timeout: 20_000 });
        await lrLink.click();
        const lrHistory = page.getByRole('button', {
            name: /View Audit History/i,
        });
        await expect(lrHistory).toBeVisible({ timeout: 20_000 });
        await lrHistory.click();
        await expect(page).toHaveURL(/\/audit-logs/);
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({ timeout: 20_000 });
        await screenshot(page, 'aud-09-bilty-deeplink');

        await enterDemoAlphaBranch(page);
        await page.goto('/broker/vouchers');
        const voucherLink = page
            .getByRole('link', { name: 'Open voucher' })
            .first();
        await expect(voucherLink).toBeVisible({ timeout: 20_000 });
        await voucherLink.click();
        const voucherHistory = page.getByRole('button', {
            name: /View Audit History/i,
        });
        await expect(voucherHistory).toBeVisible({ timeout: 20_000 });
        await voucherHistory.click();
        await expect(page).toHaveURL(/\/audit-logs/);
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({ timeout: 20_000 });
        await screenshot(page, 'aud-09-voucher-deeplink');
    });

    test('AUD-10 Redacted secrets never visible in detail or export', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await page.goto(
            `/audit-logs?q=${encodeURIComponent(REDACTION_REMARK)}`,
        );
        await expect(page.getByText(REDACTION_REMARK).first()).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByText(SECRET_TOKEN)).toHaveCount(0);
        const details = page
            .getByRole('link', { name: /View details/i })
            .first();
        await details.click();
        await expect(
            page.getByRole('columnheader', { name: /^Field$/i }),
        ).toBeVisible({
            timeout: 15_000,
        });
        const html = await page.content();
        expect(html).not.toContain(SECRET_TOKEN);
        expect(html).not.toContain(SECRET_TOKEN_REVISED);
        await screenshot(page, 'aud-10-detail-redacted');

        await page.goto(
            `/audit-logs?q=${encodeURIComponent(REDACTION_REMARK)}`,
        );
        const downloadPromise = page.waitForEvent('download', {
            timeout: 30_000,
        });
        await page.getByRole('link', { name: /Export CSV/i }).click();
        const download = await downloadPromise;
        const body = fs.readFileSync((await download.path())!, 'utf8');
        expect(body).toContain(REDACTION_REMARK);
        expect(body).not.toContain(SECRET_TOKEN);
        expect(body).not.toContain(SECRET_TOKEN_REVISED);
        fs.mkdirSync(evidenceDir(), { recursive: true });
        fs.writeFileSync(`${evidenceDir()}/aud-10-export.csv`, body);
    });

    test('AUD-OPS create, edit remark, cancel delete, then inspect Audit Logs', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const stamp = Date.now().toString().slice(-8);
        const partyName = `AUD Cert Party ${stamp}`;
        const editRemark = `AUD-OPS edit ${stamp}`;
        const deleteRemark = `AUD-OPS delete-cancel ${stamp}`;

        await loginAs(page, OWNER_A, demoPassword(), { forceFreshLogin: true });
        await enterDemoAlphaBranch(page);
        await page.goto('/parties/create');
        await expect(
            page.getByRole('heading', { name: /create party/i }),
        ).toBeVisible({ timeout: 20_000 });
        const customer = page.getByRole('checkbox', { name: /customer/i });
        if (!(await customer.isChecked())) {
            await customer.check();
        }
        await page.getByRole('textbox', { name: 'Party Name' }).fill(partyName);
        await page
            .getByRole('textbox', { name: 'Contact number' })
            .fill('9876543210');
        await page.getByRole('combobox', { name: 'State' }).click();
        await page.keyboard.type('Maharashtra');
        await page
            .getByRole('option', { name: /Maharashtra/i })
            .first()
            .click();
        await page.getByRole('combobox', { name: 'City' }).click();
        await page.keyboard.type('Mumbai');
        await page
            .getByRole('option', { name: /Mumbai/i })
            .first()
            .click();
        await page.getByRole('button', { name: /^Save$/i }).click();
        const confirm = page.getByRole('button', {
            name: /confirm/i,
        });
        if ((await confirm.count()) > 0) {
            await confirm.click();
        }
        await expect(page).toHaveURL(/\/parties/, { timeout: 30_000 });
        await expect(page.getByText(partyName).first()).toBeVisible({
            timeout: 20_000,
        });

        const editLink = page
            .getByRole('link', { name: /edit party/i })
            .or(page.getByRole('button', { name: /edit party/i }))
            .first();
        await expect(editLink).toBeVisible({ timeout: 10_000 });
        await editLink.click();
        await expect(page).toHaveURL(/\/parties\/.+\/edit/, {
            timeout: 20_000,
        });
        await page.getByRole('textbox', { name: /remark/i }).fill(editRemark);
        await page.getByRole('button', { name: /^Save$/i }).click();
        const editConfirm = page.getByRole('button', {
            name: /confirm/i,
        });
        if ((await editConfirm.count()) > 0) {
            await editConfirm.click();
        }

        await page.goto(`/parties?q=${encodeURIComponent(partyName)}`);
        const row = page.locator('tr', { hasText: partyName }).first();
        await expect(row).toBeVisible({ timeout: 20_000 });
        const deleteButton = row.getByRole('button', { name: /delete party/i });
        await expect(deleteButton).toBeVisible();
        await deleteButton.click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await page
            .getByRole('textbox', { name: /audit remark/i })
            .fill(deleteRemark);
        await expect(
            page.getByRole('button', { name: /delete party/i }).last(),
        ).toBeEnabled();
        await page.getByRole('button', { name: 'Go Back' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByText(partyName).first()).toBeVisible();
        await screenshot(page, 'aud-ops-cancel-delete');

        await page.getByRole('button', { name: 'Exit Branch' }).first().click();
        await expect(page).toHaveURL(/\/dashboard\/?$/, { timeout: 20_000 });
        await page.goto(`/audit-logs?q=${encodeURIComponent(partyName)}`);
        await expect(
            page.getByRole('heading', { name: /^Audit$/i }),
        ).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByText(partyName).first()).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByText(deleteRemark)).toHaveCount(0);
        await screenshot(page, 'aud-ops-audit-after-create');
    });
});
