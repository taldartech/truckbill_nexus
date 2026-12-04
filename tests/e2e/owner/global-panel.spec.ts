import { expect, test } from '@playwright/test';
import { loginAs } from '../fixtures/auth';
import { confirmBranchEntryDialog } from '../fixtures/branch-entry';
import { e2eEmails, e2ePassword } from '../fixtures/company-create';
import {
    branchContextUrl,
    createCustomerPartyViaForm,
    companyContextUrl,
    loadOwnerGlobalPanelFixture,
    partiesIndexUrl,
    partyCreateUrl,
    postWorkspaceContext,
} from '../fixtures/owner-global-panel';

test.describe('Owner global panel', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_COMPANY_CREATE !== '1',
            'Set E2E_REQUIRE_COMPANY_CREATE=1 after e2e:seed-company-create.',
        );
    });

    test('Scenarios A–E — management actions, branch context, responsive table', async ({
        page,
    }) => {
        await loginAs(page, e2eEmails.owner, e2ePassword());

        // A — Management home + Companies (no /owner, no company switcher)
        await page.goto('/workspace');
        await expect(page).toHaveURL(/\/management\/?$/);
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);

        await page.setViewportSize({ width: 390, height: 844 });
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await page.setViewportSize({ width: 1280, height: 720 });

        await page.goto('/management/companies');
        await expect(page).toHaveURL(/\/management\/companies\/?$/);
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);

        // Edit company via accessible icon action
        await page
            .getByRole('button', { name: 'Edit company' })
            .first()
            .click();
        await expect(page).toHaveURL(
            /\/management\/companies\/[0-9a-f-]{36}\/settings\/?$/,
        );
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);
        await page.goto('/management/companies');
        await expect(page).toHaveURL(/\/management\/companies\/?$/);

        // B — Branches → Enter Branch Panel (session context)
        const fixture = loadOwnerGlobalPanelFixture();
        await page.goto('/management/branches');
        await expect(
            page.getByRole('heading', { name: 'Branches' }),
        ).toBeVisible();
        await page.locator('#company').selectOption(fixture.shared.company_id);
        await page.getByRole('button', { name: /apply/i }).click();
        await page.waitForURL(/company=/);
        await page.waitForLoadState('networkidle');
        await expect(page.getByText('Shared HO').first()).toBeVisible();

        await page
            .getByRole('button', { name: 'Enter Branch Panel' })
            .first()
            .click();
        await confirmBranchEntryDialog(page);
        await expect(page).toHaveURL(/\/operations\/?$/);
        await expect(page.getByRole('heading', { level: 1 })).not.toHaveText(
            /Companies|Management/i,
        );
        await expect(
            page.getByRole('button', { name: /Return to Owner Portal/i }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: /Return to Owner Portal/i })
            .click();
        await expect(page).toHaveURL(/\/management\/?$/);

        // C — Subscriptions → Manage via icon
        await page.goto('/management/subscriptions');
        await expect(
            page.getByRole('heading', { name: 'Subscriptions' }),
        ).toBeVisible();
        await expect(page.getByTestId('company-switcher')).toHaveCount(0);
        await page
            .getByRole('button', {
                name: /Overview|Manage subscription|Open subscription/i,
            })
            .first()
            .click();
        await expect(page).toHaveURL(
            /\/management\/companies\/[0-9a-f-]{36}\/subscription\/?$/,
        );
        await page.goto('/management/subscriptions');
        await expect(page).toHaveURL(/\/management\/subscriptions\/?$/);

        // D — Shared party via session branch context
        await postWorkspaceContext(
            page,
            branchContextUrl(fixture.shared, 'a'),
            '/parties/create',
        );
        const sharedParty = `Shared Party ${Date.now()}`;
        await page.goto(partyCreateUrl());
        await expect(page.locator('select[name="scope"]')).toHaveCount(0);
        await createCustomerPartyViaForm(page, sharedParty);

        await postWorkspaceContext(
            page,
            branchContextUrl(fixture.shared, 'b'),
            '/parties',
        );
        await page.goto(partiesIndexUrl());
        await expect(page.getByText(sharedParty).first()).toBeVisible();

        // E — Restricted party stays on creating branch
        await postWorkspaceContext(
            page,
            branchContextUrl(fixture.restricted, 'a'),
            '/parties/create',
        );
        const restrictedParty = `Restricted Party ${Date.now()}`;
        await createCustomerPartyViaForm(page, restrictedParty);

        await postWorkspaceContext(
            page,
            branchContextUrl(fixture.restricted, 'a'),
            '/parties',
        );
        await page.goto(partiesIndexUrl());
        await expect(page.getByText(restrictedParty).first()).toBeVisible();

        await postWorkspaceContext(
            page,
            branchContextUrl(fixture.restricted, 'b'),
            '/parties',
        );
        await page.goto(partiesIndexUrl());
        await expect(page.getByText(restrictedParty)).toHaveCount(0);

        // Responsive companies table — no horizontal overflow at mobile
        await postWorkspaceContext(
            page,
            companyContextUrl(fixture.shared.company_id),
            '/management/companies',
        );
        await page.goto('/management/companies');
        await page.setViewportSize({ width: 390, height: 844 });
        const overflow = await page.locator('table').evaluate((table) => {
            const parent = table.parentElement;

            return parent ? parent.scrollWidth > parent.clientWidth + 2 : false;
        });
        expect(overflow).toBe(false);
        await expect(
            page.getByRole('button', { name: 'Show row details' }).first(),
        ).toBeVisible();
    });

    test('Scenario F — non-owner cannot open management URLs', async ({
        page,
    }) => {
        await loginAs(page, e2eEmails.internal, e2ePassword());
        const response = await page.goto('/management/companies');
        expect(response?.status()).toBe(403);
    });
});
