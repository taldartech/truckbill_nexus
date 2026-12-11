import { expect, test } from '@playwright/test';
import {
    addYearsIsoDate,
    capturePhase10Evidence,
    e2eTinyPng,
    ensureDemoFleetAssetsWorkspace,
    expectFleetWorkspaceHeading,
    fleetDbExists,
    selectFreeOwnVehicleInSelect,
    installTyreAtFirstFreePosition,
    nextE2eOdometerKm,
    releaseInstalledE2eTyreSlot,
    syncE2eOdometerFromDemoFleet,
    selectNativeOptionMatching,
    todayIsoDate,
} from '../fixtures/fleet-assets-workflow';
import { loginAndEnterOwnFleetBranch } from '../fixtures/ownfleet-workflow';

test.describe('Phase 10 OwnFleet Assets — operational UI transactions', () => {
    test.beforeAll(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        ensureDemoFleetAssetsWorkspace();
        syncE2eOdometerFromDemoFleet();
    });

    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('P10-01 — vehicle document register, attachment, renew', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36).toUpperCase();
        const docNumber = `PUC-E2E-${runId}`;
        const renewedNumber = `${docNumber}-R1`;
        const scenario = 'P10-01-vehicle-document';

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/fleet/documents', { waitUntil: 'networkidle' });
        await expectFleetWorkspaceHeading(page, /Vehicle Documents/i);
        await capturePhase10Evidence(page, scenario, '01-register-before');

        await page.getByRole('button', { name: 'Register Document' }).click();
        const registerDialog = page.getByRole('dialog', {
            name: /Register Vehicle Document/i,
        });
        await expect(registerDialog).toBeVisible();

        await selectFreeOwnVehicleInSelect(
            registerDialog.locator('#reg-vehicle'),
        );
        await selectNativeOptionMatching(
            registerDialog.locator('#reg-type'),
            /Pollution Under Control/i,
        );
        await registerDialog.locator('#reg-doc-no').fill(docNumber);
        await registerDialog
            .locator('#reg-authority')
            .fill('E2E Pollution Testing Centre');
        await registerDialog.locator('#reg-issue').fill(todayIsoDate());
        await registerDialog.locator('#reg-effective').fill(todayIsoDate());
        await registerDialog.locator('#reg-expiry').fill(addYearsIsoDate(1));
        await registerDialog.locator('#reg-remarks').fill(`E2E PUC ${runId}`);
        await registerDialog.locator('#reg-file').setInputFiles(e2eTinyPng);
        await registerDialog
            .getByRole('button', { name: 'Save Document' })
            .click();

        await expect(registerDialog).toBeHidden({ timeout: 30_000 });
        await expect(page.getByText(docNumber).first()).toBeVisible({
            timeout: 20_000,
        });
        expect(
            fleetDbExists(
                'App\\Models\\VehicleDocument',
                'document_number',
                docNumber,
            ),
        ).toBe(true);
        await capturePhase10Evidence(page, scenario, '02-after-register');

        const docRow = page
            .locator('tr')
            .filter({ hasText: docNumber })
            .first();
        await docRow
            .getByRole('button', { name: 'Renew', exact: true })
            .click();
        const renewDialog = page.getByRole('dialog', {
            name: /Renew Pollution Under Control/i,
        });
        await expect(renewDialog).toBeVisible();
        await renewDialog.locator('#renew-no').fill(renewedNumber);
        await renewDialog.locator('#renew-exp').fill(addYearsIsoDate(2));
        await renewDialog
            .getByRole('button', { name: 'Confirm & Renew Document' })
            .click();

        await expect(renewDialog).toBeHidden({ timeout: 30_000 });
        await expect(page.getByText(renewedNumber).first()).toBeVisible({
            timeout: 20_000,
        });
        expect(
            fleetDbExists(
                'App\\Models\\VehicleDocument',
                'document_number',
                renewedNumber,
            ),
        ).toBe(true);
        await capturePhase10Evidence(page, scenario, '03-after-renew');
    });

    test('P10-02 — tyre register and install on own vehicle', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36).toUpperCase();
        const serial = `MRF-E2E-${runId}`;
        const scenario = 'P10-02-tyre-lifecycle';

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/fleet/tyres', { waitUntil: 'networkidle' });
        await expectFleetWorkspaceHeading(
            page,
            /Physical Tyre Register|Tyre Management|Register Tyre/i,
        );
        await capturePhase10Evidence(page, scenario, '01-before-register');

        await page.getByRole('button', { name: 'Register Tyre' }).click();
        const registerDialog = page.getByRole('dialog', {
            name: /Register Physical Tyre/i,
        });
        await expect(registerDialog).toBeVisible();
        await registerDialog.getByPlaceholder(/MRF-2026-0001/i).fill(serial);
        await registerDialog
            .getByRole('button', { name: 'Register Tyre', exact: true })
            .click();

        await expect(registerDialog).toBeHidden({ timeout: 30_000 });
        await expect(page.getByText(serial).first()).toBeVisible({
            timeout: 20_000,
        });
        expect(
            fleetDbExists('App\\Models\\Tyre', 'serial_number', serial),
        ).toBe(true);
        await capturePhase10Evidence(page, scenario, '02-after-register');

        await releaseInstalledE2eTyreSlot(page);

        const tyreRow = page.locator('tr').filter({ hasText: serial }).first();
        await tyreRow.getByRole('button', { name: 'Install' }).click();
        const installDialog = page.getByRole('dialog', {
            name: /Install/i,
        });
        await expect(installDialog).toBeVisible();
        await installTyreAtFirstFreePosition(installDialog);
        await expect(
            page
                .locator('tr')
                .filter({ hasText: serial })
                .getByText('Installed on Vehicle'),
        ).toBeVisible({
            timeout: 20_000,
        });
        await expect(
            page.locator('tr').filter({ hasText: serial }),
        ).toContainText(/MH12/);
        await capturePhase10Evidence(page, scenario, '03-after-install');
    });

    test('P10-04 — quick maintenance create and complete immediately', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36).toUpperCase();
        const workDescription = `E2E quick maintenance ${runId}`;
        const scenario = 'P10-04-quick-maintenance';

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/fleet/maintenance', { waitUntil: 'networkidle' });
        await expectFleetWorkspaceHeading(
            page,
            /Vehicle Maintenance|Maintenance Register|Maintenance & Breakdown/i,
        );
        await capturePhase10Evidence(page, scenario, '01-before');

        await page.getByRole('button', { name: 'Quick Maintenance' }).click();
        const entryDialog = page.getByRole('dialog', {
            name: /Record Vehicle Maintenance/i,
        });
        await expect(entryDialog).toBeVisible();

        const vehicleSelect = entryDialog
            .getByText('Vehicle *')
            .locator('..')
            .locator('select');
        await selectFreeOwnVehicleInSelect(vehicleSelect);
        const odometerInput = entryDialog
            .getByText('Odometer (km) *')
            .locator('..')
            .locator('input');
        await odometerInput.fill(nextE2eOdometerKm());
        await entryDialog.getByPlaceholder(/Engine oil/i).fill(workDescription);

        await entryDialog
            .getByRole('button', { name: 'Review & Save' })
            .click();
        const confirmDialog = page.getByRole('dialog', {
            name: 'Confirm Maintenance Record',
        });
        await expect(confirmDialog).toBeVisible();
        await expect(
            confirmDialog.getByText(/Complete immediately/i),
        ).toBeVisible();
        await confirmDialog
            .getByRole('button', { name: 'Confirm & Save' })
            .click();

        await expect(confirmDialog).toBeHidden({ timeout: 30_000 });
        await expect(page.getByText(workDescription).first()).toBeVisible({
            timeout: 20_000,
        });
        const completedRow = page
            .locator('tr')
            .filter({ hasText: workDescription })
            .first();
        await expect(completedRow.getByText(/completed/i)).toBeVisible({
            timeout: 15_000,
        });
        expect(
            fleetDbExists(
                'App\\Models\\VehicleMaintenanceRecord',
                'work_description',
                workDescription,
            ),
        ).toBe(true);
        await capturePhase10Evidence(page, scenario, '02-after-complete');
    });

    test('P10-05 — job card create, start, issue part, complete', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        const runId = Date.now().toString(36).toUpperCase();
        const issues = `E2E JC brake check ${runId}`;
        const scenario = 'P10-05-job-card';

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/fleet/job-cards', { waitUntil: 'networkidle' });
        await expectFleetWorkspaceHeading(page, /Job Card Register|Job Cards/i);
        await capturePhase10Evidence(page, scenario, '01-before');

        await page.getByTestId('job-card-create').click();
        const createDialog = page.getByRole('dialog', {
            name: 'Create Job Card',
        });
        await expect(createDialog).toBeVisible();
        await selectFreeOwnVehicleInSelect(
            page.getByTestId('job-card-vehicle'),
        );
        await selectNativeOptionMatching(
            page.getByTestId('job-card-workshop'),
            /Head Office Workshop/i,
        );
        await page.getByTestId('job-card-issues').fill(issues);
        const openingOdo = nextE2eOdometerKm();
        await page.getByTestId('job-card-odo').fill(openingOdo);
        await page.getByTestId('job-card-save').click();

        await expect(page).toHaveURL(/\/fleet\/job-cards\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });
        const jobCardHeading = await page
            .getByRole('heading', { level: 1 })
            .innerText();
        const jobCardNumber = jobCardHeading
            .replace(/^Job Card\s+/i, '')
            .trim();
        expect(jobCardNumber.length).toBeGreaterThan(0);
        await capturePhase10Evidence(page, scenario, '02-after-create');

        await expect(page.getByTestId('job-card-start')).toBeVisible({
            timeout: 15_000,
        });
        await page.getByTestId('job-card-start').click();
        await expect(page.getByTestId('job-card-start')).toHaveCount(0, {
            timeout: 20_000,
        });
        await capturePhase10Evidence(page, scenario, '03-after-start');

        await selectNativeOptionMatching(
            page.getByTestId('job-card-part-store'),
            /Central Workshop Store|STR-MAIN/i,
        );
        await selectNativeOptionMatching(
            page.getByTestId('job-card-part'),
            /FLT-OIL-01/i,
        );
        const issuePartForm = page
            .locator('form')
            .filter({ has: page.getByTestId('job-card-part') });
        await issuePartForm
            .locator(
                'input[inputmode="decimal"], input[inputmode="numeric"], input[type="number"]',
            )
            .fill('1');
        await page.getByRole('button', { name: 'Issue Parts' }).click();
        await expect(page.getByText(/FLT-OIL-01/i).first()).toBeVisible({
            timeout: 20_000,
        });
        await capturePhase10Evidence(page, scenario, '04-after-issue-part');

        await page.getByTestId('job-card-complete-open').click();
        const completeDialog = page.getByRole('dialog', {
            name: 'Complete Job Card',
        });
        await expect(completeDialog).toBeVisible();
        await page
            .getByTestId('job-card-closing-odo')
            .fill(String(Number(openingOdo) + 40));
        await page.getByTestId('job-card-schedule-next').uncheck();
        await page.getByTestId('job-card-complete-save').click();

        await expect(completeDialog).toBeHidden({ timeout: 30_000 });
        await expect(page.getByText(/completed/i).first()).toBeVisible({
            timeout: 20_000,
        });
        expect(
            fleetDbExists(
                'App\\Models\\JobCard',
                'job_card_number',
                jobCardNumber,
            ),
        ).toBe(true);
        await capturePhase10Evidence(page, scenario, '05-after-complete');
    });

    test('P10-07 — store purchase receive into stock', async ({ page }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36).toUpperCase();
        const invoiceNumber = `E2E-SUP-INV-${runId}`;
        const scenario = 'P10-07-inventory-purchase';

        await loginAndEnterOwnFleetBranch(page);
        await page.goto('/fleet/purchases', { waitUntil: 'networkidle' });
        await expectFleetWorkspaceHeading(page, /Purchase Register|Purchases/i);
        await capturePhase10Evidence(page, scenario, '01-before');

        await page.getByRole('button', { name: 'Record Purchase' }).click();
        const purchaseDialog = page.getByRole('dialog', {
            name: /Record Spare Parts Purchase/i,
        });
        await expect(purchaseDialog).toBeVisible();

        await purchaseDialog
            .getByText('Supplier Invoice # *', { exact: true })
            .locator('..')
            .locator('input')
            .fill(invoiceNumber);
        const firstLine = purchaseDialog.locator('.grid.grid-cols-12').first();
        await selectNativeOptionMatching(
            firstLine.locator('select'),
            /ENG-OIL-15W40/i,
        );
        await firstLine
            .locator(
                'input[inputmode="decimal"], input[inputmode="numeric"], input[type="number"]',
            )
            .nth(0)
            .fill('3');
        await firstLine
            .locator(
                'input[inputmode="decimal"], input[inputmode="numeric"], input[type="number"]',
            )
            .nth(1)
            .fill('295');

        await purchaseDialog
            .getByRole('button', { name: 'Receive Into Stock' })
            .click();

        await expect(purchaseDialog).toBeHidden({ timeout: 45_000 });
        await expect(page.getByText(invoiceNumber).first()).toBeVisible({
            timeout: 20_000,
        });
        expect(
            fleetDbExists(
                'App\\Models\\InventoryPurchase',
                'supplier_invoice_number',
                invoiceNumber,
            ),
        ).toBe(true);
        await capturePhase10Evidence(page, scenario, '02-after-purchase');
    });
});
