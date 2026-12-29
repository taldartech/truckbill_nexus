import { execFileSync } from 'node:child_process';
import { expect, test, type Locator, type Page } from '@playwright/test';
import { e2eArtisanEnv } from '../e2e-environment';
import { loginAs } from '../fixtures/auth';
import { certifyConfirmation } from '../fixtures/confirmation-certification';
import {
    DEMO_COMPANY_NAME,
    DEMO_OWNER_EMAIL,
    enterDemoAlphaBranch,
} from '../fixtures/demo-workspace';
import { restoreSharedDemoWorkspace } from '../fixtures/restore-demo-workspace';

const DEACTIVATABLE_BRANCH = 'E2E Deactivate Branch';

function ensureDeactivatableDemoBranch(): void {
    const env = e2eArtisanEnv();
    if (env.DB_DATABASE !== 'nexus_test' || env.APP_ENV !== 'testing') {
        throw new Error(
            'Refusing branch fixture setup outside nexus_test / testing.',
        );
    }

    execFileSync(
        'php',
        [
            'artisan',
            'tinker',
            '--execute',
            `
$company = App\\Models\\Company::query()->where('name', '${DEMO_COMPANY_NAME}')->firstOrFail();
$workspace = app(App\\Domains\\Company\\CompanyWorkspaceService::class);
$branch = $company->branches()->where('name', '${DEACTIVATABLE_BRANCH}')->whereNull('deleted_at')->first();
if ($branch === null) {
    $branch = $workspace->createBranch(
        $company,
        '${DEACTIVATABLE_BRANCH}',
        'E2E confirmation fixture branch',
    );
}
$operator = App\\Models\\User::query()->where('email', 'operator.alpha@demo.test')->firstOrFail();
$membership = App\\Models\\CompanyMembership::query()
    ->where('company_id', $company->id)
    ->where('user_id', $operator->id)
    ->whereNull('deleted_at')
    ->firstOrFail();
$alreadyAssigned = App\\Models\\BranchAssignment::query()
    ->where('branch_id', $branch->id)
    ->where('company_membership_id', $membership->id)
    ->whereNull('deleted_at')
    ->exists();
if (! $alreadyAssigned) {
    $workspace->assignBranch($membership, $branch, 'E2E deactivate fixture assignment');
}
`,
        ],
        {
            cwd: process.cwd(),
            env: e2eArtisanEnv(),
            encoding: 'utf8',
            timeout: 60_000,
            stdio: ['ignore', 'pipe', 'pipe'],
        },
    );
}

/**
 * Visual certification for Admin / Owner portal (Area G) and generic (Area H)
 * confirmation dialogs against the local demo workspace. Dialogs are opened and
 * dismissed without confirming so demo data stays unchanged.
 */
const SUPER_ADMIN = 'sa.demo.lifecycle@demo.test';
const password = (): string => process.env.LOCAL_DEMO_PASSWORD ?? '';

test.skip(
    () => password() === '',
    'Set LOCAL_DEMO_PASSWORD to authenticate demo personas.',
);

function confirmationDialog(page: Page): Locator {
    return page.getByTestId('confirmation-dialog');
}

async function dismiss(page: Page): Promise<void> {
    await page.keyboard.press('Escape');
    await expect(confirmationDialog(page)).toHaveCount(0);
}

async function openFirstLink(page: Page, hrefPattern: RegExp): Promise<void> {
    await page.waitForLoadState('networkidle');
    const href = await page
        .locator('a[href]')
        .evaluateAll(
            (anchors, pattern) =>
                anchors
                    .map((anchor) => anchor.getAttribute('href') ?? '')
                    .find((candidate) =>
                        new RegExp(pattern, 'i').test(candidate),
                    ) ?? '',
            hrefPattern.source,
        );
    test.skip(href === '', `No link matching ${hrefPattern} in demo data`);
    await page.goto(href);
}

test.describe('Admin confirmation dialogs', () => {
    test.beforeEach(async ({ page }) => {
        await loginAs(page, SUPER_ADMIN, password());
    });

    test('company lifecycle, ownership transfer and webhook token', async ({
        page,
    }) => {
        await page.goto('/admin/companies');
        await openFirstLink(page, /\/admin\/companies\/[0-9a-z-]{20,}$/);

        await page
            .getByRole('button', { name: /^(Deactivate|Reactivate) company$/ })
            .click();
        await expect(page.locator('#confirmation-reason')).toBeVisible();
        await certifyConfirmation(page, 'admin', 'company-lifecycle');
        await dismiss(page);

        const transferSelect = page.locator('#target_user_id');
        const candidates = await transferSelect
            .locator('option:not([disabled])')
            .count();
        if (candidates > 0) {
            await transferSelect.selectOption({ index: 1 });
            await page
                .getByRole('button', { name: 'Review ownership transfer' })
                .click();
            await certifyConfirmation(page, 'admin', 'ownership-transfer');
            await dismiss(page);
        }

        const revoke = page.getByRole('button', {
            name: 'Revoke',
            exact: true,
        });
        if ((await revoke.count()) > 0) {
            await revoke.first().click();
            await certifyConfirmation(page, 'admin', 'webhook-token-revoke');
            await dismiss(page);
        }
    });

    test('identity lifecycle', async ({ page }) => {
        await page.goto('/admin/internal-users');
        await page.waitForLoadState('networkidle');
        const hrefs = await page
            .locator('a[href*="/admin/identities/"]')
            .evaluateAll((anchors) =>
                anchors.map((anchor) => anchor.getAttribute('href') ?? ''),
            );
        const lifecycle = page.getByRole('button', {
            name: /^(Deactivate|Reactivate) identity$/,
        });
        for (const href of hrefs) {
            await page.goto(href);
            if ((await lifecycle.count()) > 0) {
                break;
            }
        }
        test.skip(
            (await lifecycle.count()) === 0,
            'Only the signed-in identity is listed',
        );
        await lifecycle.click();
        await certifyConfirmation(page, 'admin', 'identity-lifecycle');
        await dismiss(page);
    });

    test('billing profile lifecycle', async ({ page }) => {
        await page.goto('/admin/billing-profiles');
        await openFirstLink(page, /\/admin\/billing-profiles\/[0-9a-z-]{20,}$/);
        await page
            .getByRole('button', { name: /^(Deactivate|Activate)/ })
            .click();
        await certifyConfirmation(page, 'admin', 'billing-profile-lifecycle');
        await dismiss(page);
    });

    test('subscription invoice approval or credit note', async ({ page }) => {
        await page.goto('/admin/subscription-invoices');
        await openFirstLink(
            page,
            /\/admin\/subscription-invoices\/[0-9a-z-]{20,}$/,
        );
        const approve = page.getByRole('button', { name: /^Approve/ });
        if ((await approve.count()) > 0) {
            await approve.first().click();
            await certifyConfirmation(
                page,
                'admin',
                'subscription-invoice-approval',
            );
            await dismiss(page);
        }

        const creditNote = page.getByRole('button', {
            name: 'Issue Credit Note',
        });
        if ((await creditNote.count()) > 0) {
            await page.locator('#cn_amount').fill('100');
            await creditNote.click();
            await certifyConfirmation(
                page,
                'admin',
                'subscription-credit-note',
            );
            await dismiss(page);
        }
    });

    test('catalogue GST rate, add-on update and promo code delete', async ({
        page,
    }) => {
        await page.goto('/admin/subscription-catalogue');
        const select = page.locator('#gst_rate_id');
        const original = await select.inputValue();
        const alternative = await select.evaluate(
            (el, current) =>
                Array.from((el as HTMLSelectElement).options).find(
                    (o) => o.value !== '' && o.value !== current,
                )?.value ?? '',
            original,
        );
        if (alternative !== '') {
            await select.selectOption(alternative);
            await page.locator('#gst_remark').fill('Visual certification');
            await page.getByRole('button', { name: 'Save GST Rate' }).click();
            await certifyConfirmation(page, 'admin', 'subscription-gst-rate');
            await page.getByRole('button', { name: 'Back to Edit' }).click();
            await expect(select).toHaveValue(alternative);
            await select.selectOption(original);
            await page.locator('#gst_remark').fill('');
        }

        await page
            .locator('section[aria-labelledby="addons-heading"]')
            .getByRole('button', { name: /^Edit / })
            .first()
            .click();
        const price = page.locator('#item_annual_price');
        await price.fill(String(Number(await price.inputValue()) + 100));
        await page.locator('#item_remark').fill('Visual certification');
        await page.getByRole('button', { name: 'Review changes' }).click();
        await certifyConfirmation(page, 'admin', 'catalogue-addon-update');
        await page.getByRole('button', { name: 'Back to Edit' }).click();
        await expect(page.locator('#item_remark')).toHaveValue(
            'Visual certification',
        );
        await page.keyboard.press('Escape');

        await page.goto('/admin/subscription-promo-codes');
        const deletePromo = page.getByRole('button', { name: /^Delete/ });
        if ((await deletePromo.count()) > 0) {
            await deletePromo.first().click();
            await expect(page.locator('#confirmation-reason')).toBeVisible();
            await certifyConfirmation(page, 'generic', 'promo-code-delete');
            await dismiss(page);
        }
    });

    test('CRM lead note, status and delete', async ({ page }) => {
        await page.goto('/admin/crm/leads');
        await openFirstLink(page, /\/admin\/crm\/leads\/[0-9a-z-]{20,}$/);

        await expect(
            page.getByRole('heading', { name: /CRM notes and activity/i }),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Add note' }).click();
        await certifyConfirmation(page, 'admin', 'crm-lead-note');
        await dismiss(page);

        const deleteLead = page.getByRole('button', {
            name: 'Delete',
            exact: true,
        });
        if ((await deleteLead.count()) > 0) {
            await deleteLead.click();
            await certifyConfirmation(page, 'generic', 'crm-lead-delete');
            await dismiss(page);
        }
    });

    test('role permission update and GST rate deactivation', async ({
        page,
    }) => {
        await page.goto('/admin/roles');
        await openFirstLink(page, /\/admin\/roles\/[0-9a-z-]{20,}\/edit$/);
        const checkbox = page.locator('input[type="checkbox"]:enabled').first();
        if ((await checkbox.count()) > 0) {
            await checkbox.click();
            await page.locator('#sync_remark').fill('Visual certification');
            await page
                .getByRole('button', { name: 'Save Permissions' })
                .click();
            await certifyConfirmation(page, 'admin', 'role-permission-update');
            await dismiss(page);
        }

        await page.goto('/admin/gst-rates');
        const deactivate = page.getByRole('button', {
            name: 'Deactivate',
            exact: true,
        });
        if ((await deactivate.count()) > 0) {
            await deactivate.first().click();
            await certifyConfirmation(page, 'admin', 'gst-rate-deactivate');
            await dismiss(page);
        }
    });
});

test.describe('Owner portal confirmation dialogs', () => {
    test.beforeEach(async ({ page }) => {
        await loginAs(page, DEMO_OWNER_EMAIL, password());
    });

    test.afterAll(() => {
        restoreSharedDemoWorkspace();
    });

    test('branch deactivation and membership deactivation', async ({
        page,
    }) => {
        ensureDeactivatableDemoBranch();
        await page.goto('/branches');
        await page.locator('#company').selectOption({
            label: 'Demo Logistics Alpha',
        });
        await page.getByRole('button', { name: 'Apply filters' }).click();
        await page
            .getByRole('row')
            .filter({ hasText: DEACTIVATABLE_BRANCH })
            .getByRole('link', { name: /View or edit branch/i })
            .click();
        await page.getByRole('button', { name: 'Deactivate…' }).click();
        await expect(page.getByTestId('branch-affected-users')).toBeVisible();
        await certifyConfirmation(page, 'admin', 'owner-branch-deactivate');
        await dismiss(page);

        await page.goto('/users');
        await openFirstLink(page, /\/users\/[0-9a-z-]{20,}$/);
        const deactivate = page.locator('[data-test="deactivate-membership"]');
        if ((await deactivate.count()) > 0) {
            await deactivate.click();
            await certifyConfirmation(
                page,
                'admin',
                'owner-membership-deactivate',
            );
            await dismiss(page);
        }
    });

    test('subscription cancellation', async ({ page }) => {
        await page.goto('/subscriptions');
        const trigger = page.getByRole('button', {
            name: /^(Schedule|Withdraw) cancellation$/,
        });
        test.skip(
            (await trigger.count()) === 0,
            'Demo subscription is not active',
        );
        await trigger.click();
        await certifyConfirmation(
            page,
            'admin',
            'owner-subscription-cancellation',
        );
        await dismiss(page);
    });

    test('branch entry', async ({ page }) => {
        await page.goto('/branches');
        const enter = page.getByRole('button', { name: /^Enter branch/i });
        test.skip((await enter.count()) === 0, 'No enterable branch');
        await enter.first().click();
        await certifyConfirmation(page, 'generic', 'branch-entry');
        await dismiss(page);
    });

    test('legacy master delete dialog', async ({ page }) => {
        await enterDemoAlphaBranch(page);
        await page.goto('/parties');
        const remove = page.getByRole('button', { name: 'Delete party' });
        test.skip((await remove.count()) === 0, 'No deletable party');
        await remove.first().click();
        await expect(page.locator('#confirmation-reason')).toBeVisible();
        await certifyConfirmation(page, 'generic', 'master-party-delete');
        await dismiss(page);
    });
});
