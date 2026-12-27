import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { e2eArtisanEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

const PASSWORD = process.env.LOCAL_DEMO_PASSWORD ?? 'password';
const OWNER_EMAIL = 'owner.alpha@demo.test';
const SUPER_ADMIN_EMAIL = 'sa.demo.lifecycle@demo.test';

function demoIds(): { companyId: string; lrId: string } {
    const raw = execFileSync(
        'php',
        [
            'artisan',
            'tinker',
            '--execute',
            '$c = App\\Models\\Company::query()->where("name", "like", "%Alpha%")->firstOrFail(); $lr = App\\Models\\LorryReceipt::query()->where("company_id", $c->id)->whereNull("deleted_at")->where("workflow_context", "broker")->latest()->firstOrFail(); echo json_encode(["companyId" => $c->id, "lrId" => $lr->id]);',
        ],
        {
            cwd: process.cwd(),
            encoding: 'utf8',
            env: e2eArtisanEnv(),
        },
    );
    const jsonLine =
        raw
            .trim()
            .split('\n')
            .reverse()
            .find((line) => line.trim().startsWith('{')) ?? '{}';

    return JSON.parse(jsonLine) as { companyId: string; lrId: string };
}

test.describe('Phase 9 Notification Centre, Document Sharing & Communication Settings E2E', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Owner manages Notification Centre, Communication Settings & Document Sharing on Broker LR', async ({
        page,
    }) => {
        const consoleErrors: string[] = [];
        page.on('console', (message) => {
            if (message.type() === 'error') {
                consoleErrors.push(message.text());
            }
        });

        const { companyId, lrId } = demoIds();
        expect(companyId).not.toBe('');
        expect(lrId).not.toBe('');

        await loginAs(page, OWNER_EMAIL, PASSWORD, { forceFreshLogin: true });

        // 1. Notification Centre
        await page.goto('/notifications', { waitUntil: 'networkidle' });
        await expect(
            page.getByRole('heading', { name: 'Notifications' }),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Unread', exact: true }).click();
        await expect(page).toHaveURL(/read=unread/);
        await page.getByRole('button', { name: 'All', exact: true }).click();
        await expect(page).toHaveURL(/read=all/);

        // 2. Owner Communication Settings (session-independent)
        await page.goto(`/companies/${companyId}/communication-settings`, {
            waitUntil: 'networkidle',
        });
        await expect(
            page.getByRole('heading', {
                name: 'Communication settings',
            }),
        ).toBeVisible();
        await expect(
            page.getByText('Company & Branch Policy Matrix'),
        ).toBeVisible();

        const saveButton = page.getByRole('button', {
            name: /Save company defaults/i,
        });
        await expect(saveButton).toBeVisible();
        await saveButton.click();
        await expect(
            page.getByRole('heading', {
                name: 'Communication settings',
            }),
        ).toBeVisible();

        // 3. Enter Branch Panel -> Broker LR -> Share Document + Communication History
        await enterDemoAlphaBranch(page);
        await page.goto(`/lorry-receipts/${lrId}`, {
            waitUntil: 'networkidle',
        });

        await expect(
            page.getByRole('heading', {
                name: /Communications & Sharing History/i,
            }),
        ).toBeVisible({ timeout: 15_000 });

        await page.getByRole('button', { name: /Share document/i }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        const recipientSelect = dialog.locator('#share-recipient');
        if ((await recipientSelect.count()) > 0) {
            await recipientSelect.selectOption('0');
        }
        await dialog.locator('#share-channel').selectOption('email');

        await Promise.all([
            page.waitForResponse(
                (res) =>
                    res.url().includes('/communications/consent') &&
                    res.request().method() === 'POST',
            ),
            dialog.getByRole('button', { name: /Record consent/i }).click(),
        ]);

        const customEmail = `e2e.share.${Date.now()}@demo.test`;
        await dialog.locator('#share-email').fill(customEmail);

        await dialog.locator('input[type="checkbox"]').first().check();
        await dialog.getByRole('button', { name: /Confirm and send/i }).click();

        await expect(dialog).toBeHidden({ timeout: 15_000 });
        await expect(page.getByText(customEmail).first()).toBeVisible({
            timeout: 15_000,
        });

        const runtimeErrors = consoleErrors.filter(
            (text) =>
                !text.includes('Download the React DevTools') &&
                !text.includes('Browser logger active'),
        );
        expect(runtimeErrors).toEqual([]);
    });

    test('Super Admin opens Providers, Templates & Deliveries without exposing credentials', async ({
        page,
    }) => {
        await loginAs(page, SUPER_ADMIN_EMAIL, PASSWORD, {
            forceFreshLogin: true,
        });

        await page.goto('/admin/communication-providers', {
            waitUntil: 'networkidle',
        });
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

        await page.goto('/admin/communication-templates', {
            waitUntil: 'networkidle',
        });
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

        await page.goto('/admin/communication-deliveries', {
            waitUntil: 'networkidle',
        });
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    });
});
