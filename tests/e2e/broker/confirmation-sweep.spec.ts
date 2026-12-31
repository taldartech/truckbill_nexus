import { expect, test, type Locator, type Page } from '@playwright/test';
import { loginAs } from '../fixtures/auth';
import {
    loginAndEnterBrokerBranch,
    selectMarketVehicle,
    selectOptionAt,
} from '../fixtures/broker-workflow';
import { certifyConfirmation } from '../fixtures/confirmation-certification';
import { DEMO_OWNER_EMAIL } from '../fixtures/demo-workspace';
import { selectFirstOwnVehicle } from '../fixtures/ownfleet-workflow';

/**
 * Final confirmation sweep (Rules §49): Bilty Truck / Trip Type switches, unsaved Lorry Hire
 * changes before delivery, Vehicle Drivers, Vehicle and Bank / Cash masters, and the admin /
 * owner access and tax reviews. Every review is certified at the four resolutions and then
 * dismissed, so demo data stays unchanged.
 */
const AREA = 'sweep';
const SUPER_ADMIN = 'sa.demo.lifecycle@demo.test';
const PANEL = '[data-searchable-combobox-panel]';
const password = (): string => process.env.LOCAL_DEMO_PASSWORD ?? '';

test.skip(
    () => process.env.E2E_REQUIRE_DEMO !== '1',
    'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
);

function confirmationDialog(page: Page): Locator {
    return page.getByTestId('confirmation-dialog');
}

async function dismiss(page: Page): Promise<void> {
    await page.keyboard.press('Escape');
    await expect(confirmationDialog(page)).toHaveCount(0);
}

async function pickFirstOption(page: Page, fieldId: string): Promise<void> {
    await page.locator(`#${fieldId}-trigger`).click();
    await page.locator(PANEL).getByRole('option').first().click();
    await expect(page.locator(PANEL)).toHaveCount(0);
}

/** Hrefs on the current page matching `pattern`, in document order. */
async function linksMatching(page: Page, pattern: RegExp): Promise<string[]> {
    await page.waitForLoadState('networkidle');
    return page
        .locator('a[href]')
        .evaluateAll(
            (anchors, source) =>
                anchors
                    .map((anchor) => anchor.getAttribute('href') ?? '')
                    .filter((href) => new RegExp(source, 'i').test(href)),
            pattern.source,
        );
}

test.describe('Branch confirmation sweep', () => {
    test.beforeEach(async ({ page }) => {
        await loginAndEnterBrokerBranch(page);
    });

    test('Bilty Trip Type and Truck switch reviews', async ({ page }) => {
        await page.goto('/lorry-receipts/create');
        await selectFirstOwnVehicle(page);
        await selectOptionAt(page, '#leg_0_from_station', 0);
        await selectOptionAt(page, '#leg_0_to_station', 1);

        await page.getByTestId('trip-type-round_trip').click();
        const tripType = await certifyConfirmation(
            page,
            AREA,
            'switch-trip-type',
        );
        await expect(
            tripType.getByTestId('switch-trip-type-comparison'),
        ).toContainText('Round Trip');
        await tripType
            .getByRole('button', { name: 'Keep Current Trip Type' })
            .click();
        await expect(confirmationDialog(page)).toHaveCount(0);
        await expect(page.getByTestId('trip-type-one_way')).toBeVisible();

        await selectMarketVehicle(page);
        const truck = await certifyConfirmation(page, AREA, 'switch-truck');
        await expect(
            truck.getByTestId('switch-truck-comparison'),
        ).toContainText('Market Vehicle');
        await expect(truck.getByTestId('switch-truck-cleared')).toContainText(
            'Own Fleet From / To stations are cleared.',
        );
        await truck.getByRole('button', { name: 'Keep Current Truck' }).click();
        await expect(confirmationDialog(page)).toHaveCount(0);
    });

    test('unsaved Lorry Hire changes before Mark as Delivered', async ({
        page,
    }) => {
        await page.goto('/broker/lorry-hires?per_page=50');
        const hireEdits = await linksMatching(
            page,
            /\/broker\/lorry-hires\/[0-9a-f-]{36}\/edit$/,
        );
        const markDelivered = page.getByRole('button', {
            name: 'Mark as Delivered (Memo / POD)',
        });
        let found = false;
        for (const href of [...new Set(hireEdits)].slice(0, 30)) {
            await page.goto(href);
            await page.waitForLoadState('networkidle');
            if ((await markDelivered.count()) > 0) {
                found = true;
                break;
            }
        }
        test.skip(!found, 'No In Progress Lorry Hire in demo data');

        await page.locator('#remarks').fill('Sweep unsaved change');
        await markDelivered.click();
        const dialog = await certifyConfirmation(
            page,
            AREA,
            'hire-unsaved-before-delivery',
        );
        await expect(
            dialog.getByTestId('hire-unsaved-delivery-options'),
        ).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: 'Discard & Continue' }),
        ).toBeVisible();
        await dismiss(page);
        await expect(page.locator('#remarks')).toHaveValue(
            'Sweep unsaved change',
        );
    });

    test('Vehicle Drivers assignment, removal and driver advance', async ({
        page,
    }) => {
        await page.goto('/vehicle-drivers');
        await expect(
            page.getByRole('heading', { name: 'Vehicle Drivers' }),
        ).toBeVisible();
        const register = page.locator('table').first();

        await register
            .getByRole('button', { name: /^(Assign|Change)$/ })
            .first()
            .click();
        await pickFirstOption(page, 'assign_driver_party_id');
        await page.getByRole('button', { name: 'Review Assignment' }).click();
        const assignment = await certifyConfirmation(
            page,
            AREA,
            'driver-assignment',
        );
        await expect(
            assignment.getByTestId('driver-assignment-vehicle'),
        ).not.toBeEmpty();
        await dismiss(page);
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await register.getByRole('button', { name: 'Remove' }).first().click();
        await expect(page.locator('#remove_effective_date')).toBeVisible();
        await certifyConfirmation(page, AREA, 'driver-remove');
        await dismiss(page);

        await page.locator('#vd_driver_party_id').selectOption({ index: 1 });
        await page.locator('#vd_amount').fill('1500');
        await page
            .locator('#vd_bank_cash_account_id')
            .selectOption({ index: 1 });
        await page.getByRole('button', { name: 'Save Entry' }).click();
        const advance = await certifyConfirmation(page, AREA, 'driver-advance');
        await expect(
            advance.getByTestId('driver-advance-review-amounts'),
        ).toContainText('1,500.00');
        await dismiss(page);
    });

    test('Vehicle master create and edit reviews', async ({ page }) => {
        await page.goto('/vehicles/create');
        await page.locator('#registration_number').fill('MH12SW4321');
        await page.locator('#registration_number').blur();
        const ownership = page.locator('select#ownership');
        if ((await ownership.count()) > 0) {
            await ownership.selectOption('market');
        }
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const create = await certifyConfirmation(page, AREA, 'vehicle-create');
        await expect(
            create.getByTestId('confirmation-truck-number'),
        ).toHaveText('MH12SW4321');
        await dismiss(page);

        await page.goto('/vehicles');
        const vehicles = await linksMatching(
            page,
            /\/vehicles\/[0-9a-f-]{36}$/,
        );
        expect(vehicles.length).toBeGreaterThan(0);
        await page.goto(`${vehicles[0]}/edit`);
        await page.locator('#registration_date').fill('2020-01-15');
        await page.locator('#remark').fill('Sweep review only');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const edit = await certifyConfirmation(page, AREA, 'vehicle-edit');
        await expect(edit.getByTestId('change-comparison-table')).toContainText(
            'Registration Date',
        );
        await dismiss(page);
    });

    test('Bank / Cash master create and edit reviews', async ({ page }) => {
        await page.goto('/bank-cash/create');
        await page.locator('#name').fill('Sweep Current Account');
        await page.locator('#bank_name').fill('State Bank of India');
        await page.locator('#account_number').fill('123456789012');
        await page.locator('#ifsc').fill('sbin0001234');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const create = await certifyConfirmation(
            page,
            AREA,
            'bank-cash-create',
        );
        await expect(create).toContainText('********9012');
        await expect(create).not.toContainText('123456789012');
        await dismiss(page);

        await page.goto('/bank-cash');
        const accounts = await linksMatching(
            page,
            /\/bank-cash\/[0-9a-f-]{36}$/,
        );
        expect(accounts.length).toBeGreaterThan(0);
        await page.goto(`${accounts[0]}/edit`);
        const name = page.locator('#name');
        await name.fill(`${await name.inputValue()} Sweep`);
        await page.locator('#remark').fill('Sweep review only');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const edit = await certifyConfirmation(page, AREA, 'bank-cash-edit');
        await expect(edit.getByTestId('change-comparison-table')).toContainText(
            'Account Name',
        );
        await dismiss(page);
    });
});

test.describe('Admin and owner confirmation sweep', () => {
    test.skip(
        () => password() === '',
        'Set LOCAL_DEMO_PASSWORD to authenticate demo personas.',
    );

    test('internal user create and TDS rule create / update reviews', async ({
        page,
    }) => {
        await loginAs(page, SUPER_ADMIN, password());

        await page.goto('/admin/internal-users');
        await page.locator('#name').fill('Sweep Internal User');
        await page.locator('#email').fill('sweep.internal@demo.test');
        await page.locator('#password').fill('Sweep-Password-123');
        await page.locator('#password_confirmation').fill('Sweep-Password-123');
        await page.locator('#role_id-trigger').click();
        await page
            .locator(PANEL)
            .getByRole('option', { name: 'Super Admin' })
            .click();
        await page.getByRole('button', { name: 'Create user' }).click();
        const user = await certifyConfirmation(
            page,
            AREA,
            'internal-user-create',
        );
        await expect(user.getByTestId('internal-user-super-admin')).toHaveText(
            'Super Admin',
        );
        await dismiss(page);

        await page.goto('/admin/tds-rules');
        await page.locator('#name').fill('Sweep Review Rule');
        await page.locator('#rate_percent').fill('2');
        await page.getByRole('button', { name: 'Create TDS rule' }).click();
        const create = await certifyConfirmation(page, AREA, 'tds-rule-create');
        await expect(create).toContainText('SWEEP_REVIEW_RULE');
        await dismiss(page);

        const editRule = page.getByRole('button', {
            name: 'Edit',
            exact: true,
        });
        test.skip((await editRule.count()) === 0, 'No TDS rule in demo data');
        await editRule.first().click();
        const rate = page.locator('input[id^="edit-rate-"]');
        await rate.fill((await rate.inputValue()) === '0.75' ? '1.25' : '0.75');
        await page.locator('input[id^="remark-"]').fill('Sweep review only');
        await page.getByRole('button', { name: 'Update TDS rule' }).click();
        const update = await certifyConfirmation(page, AREA, 'tds-rule-update');
        await expect(
            update.getByTestId('change-comparison-table'),
        ).toContainText('TDS Rate');
        await dismiss(page);
    });

    test('CRM onboarding invite send / resend review', async ({ page }) => {
        await loginAs(page, SUPER_ADMIN, password());
        await page.goto('/admin/crm/leads');
        const leads = await linksMatching(
            page,
            /\/admin\/crm\/leads\/[0-9a-z-]{20,}$/,
        );
        const invite = page.getByRole('button', {
            name: /^(Send onboarding invite|Resend invite)$/,
        });
        let found = false;
        for (const href of [...new Set(leads)].slice(0, 10)) {
            await page.goto(href);
            await page.waitForLoadState('networkidle');
            await expect(
                page.getByRole('heading', { name: 'Onboarding invitation' }),
            ).toBeVisible();
            if ((await invite.count()) > 0) {
                found = true;
                break;
            }
        }
        test.skip(!found, 'No lead can be invited in demo data');
        await invite.first().click();
        const dialog = await certifyConfirmation(page, AREA, 'crm-invite-send');
        await expect(
            dialog.getByTestId('confirmation-consequences'),
        ).toContainText('cannot be recalled');
        await dismiss(page);
    });

    test('owner user access grant review', async ({ page }) => {
        await loginAs(page, DEMO_OWNER_EMAIL, password());
        await page.goto('/users/create');
        await page.waitForLoadState('networkidle');
        const company = page.locator('#company-0');
        if ((await company.inputValue()) === '') {
            await company.selectOption({ index: 1 });
            await page.waitForURL(/company=/);
            await expect(page.locator('#branch-0-0 option')).not.toHaveCount(1);
        }
        await page.locator('#branch-0-0').selectOption({ index: 1 });
        await page.locator('#role-0-0').selectOption({ index: 1 });
        await page.locator('#name').fill('Sweep Member');
        await page.locator('#email').fill('sweep.member@demo.test');
        await page.locator('#password').fill('Sweep-Password-123');
        await page.locator('#password_confirmation').fill('Sweep-Password-123');
        await page.getByRole('button', { name: 'Create user' }).click();
        const dialog = await certifyConfirmation(
            page,
            AREA,
            'owner-user-access',
        );
        await expect(
            dialog.getByTestId('owner-user-access-table').locator('tbody tr'),
        ).toHaveCount(1);
        await dismiss(page);
    });

    test('role create, state status and company create reviews', async ({
        page,
    }) => {
        await loginAs(page, SUPER_ADMIN, password());
        await page.goto('/admin/roles');
        await page.locator('#role_name_internal').fill('Sweep Reviewer');
        await page
            .locator('#role_desc_internal')
            .fill('Sweep review only; grants nothing yet');
        await page.getByRole('button', { name: 'Create Role' }).first().click();
        const role = await certifyConfirmation(page, AREA, 'role-create');
        await expect(
            role.getByTestId('confirmation-consequences'),
        ).toContainText('no permissions');
        await dismiss(page);

        await page.goto('/admin/states');
        await page.getByRole('button', { name: 'Deactivate' }).first().click();
        const state = await certifyConfirmation(page, AREA, 'state-deactivate');
        await expect(
            state.getByTestId('confirmation-status-change'),
        ).toBeVisible();
        await dismiss(page);

        await loginAs(page, DEMO_OWNER_EMAIL, password());
        await page.goto('/companies/create');
        await page.locator('#name').fill('Sweep Review Company');
        await page.locator('#pan').fill('ABCDE1234F');
        await page
            .locator('#registered_address')
            .fill('Sweep review address, Bhiwandi');
        await page.locator('#state_id-trigger').click();
        await page.locator(PANEL).getByRole('option').first().click();
        await page.locator('#city_id-trigger').click();
        await page.locator(PANEL).getByRole('option').first().click();
        await page.locator('#pin').fill('421302');
        await page
            .locator('#gst_registration_type')
            .selectOption('unregistered');
        await page.locator('#mobile').fill('9876543210');
        await page.getByRole('button', { name: 'Create company' }).click();
        const company = await certifyConfirmation(
            page,
            AREA,
            'owner-company-create',
        );
        await expect(company).toContainText('Sweep Review Company');
        await expect(company).toContainText('Not created now');
        await dismiss(page);
    });
});
