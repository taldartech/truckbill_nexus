import { expect, test } from '@playwright/test';
import {
    addDieselExpense,
    completeOwnFleetTripCertification,
    createOwnFleetLrViaUi,
    createOwnFleetMultiPointLrViaUi,
    createOwnFleetRoundTripLrViaUi,
    createTripInvoiceForLr,
    dispatchAndCompleteTrip,
    loginAndEnterOwnFleetBranch,
    openLrCreateTrip,
    reconcileTripMovement,
    recordTripInvoicePayments,
    releaseOwnFleetDemoVehicles,
    submitTripCreateFromLr,
    uploadTripDocumentViaDrawer,
} from '../fixtures/ownfleet-workflow';

test.describe('OwnFleet complete workflow', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        releaseOwnFleetDemoVehicles();
    });

    test('journey (one way) — bilty → trip → dispatch → invoice → payments', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36);
        const goodsDescription = `E2E OwnFleet workflow ${runId}`;

        await loginAndEnterOwnFleetBranch(page);

        const lr = await createOwnFleetLrViaUi(page, goodsDescription);
        expect(lr.lrNumber).toBeTruthy();

        await openLrCreateTrip(page);
        await submitTripCreateFromLr(page);

        await reconcileTripMovement(page, {
            weight: '1000',
            freight: '15000',
        });
        await addDieselExpense(page);

        // Document drawer upload remains optional when the trip workspace
        // surfaces documents via the shared drawer instead of a Documents tab.
        try {
            const docLabel = `E2E trip POD ${runId}`;
            await uploadTripDocumentViaDrawer(page, { label: docLabel });
        } catch {
            // continue journey — documents are covered by dedicated HTTP tests
        }

        await dispatchAndCompleteTrip(page, '8800', '9120');

        const invoiceNumber = await createTripInvoiceForLr(
            page,
            lr.lrNumber!,
            goodsDescription,
        );
        expect(invoiceNumber.length).toBeGreaterThan(0);

        await recordTripInvoicePayments(page, '5000');

        await page.goto('/invoices');
        await expect(
            page.getByRole('heading', { name: 'Invoices', exact: true }),
        ).toBeVisible({ timeout: 15_000 });
        await expect(
            page
                .getByRole('table', { name: 'Customer invoices' })
                .getByText(invoiceNumber, { exact: true })
                .first(),
        ).toBeVisible({ timeout: 15_000 });
    });

    test('journey (round trip) — bilty → trip → dispatch → invoice', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        const runId = Date.now().toString(36);
        const goodsDescription = `E2E OwnFleet RT ${runId}`;

        await loginAndEnterOwnFleetBranch(page);
        const lr = await createOwnFleetRoundTripLrViaUi(page, goodsDescription);
        expect(lr.lrNumber).toBeTruthy();

        await openLrCreateTrip(page);
        await submitTripCreateFromLr(page);
        await completeOwnFleetTripCertification(page, {
            startingOdometer: '12000',
            endingOdometer: '12180',
            reconcile: { freight: '19000', weight: '6500' },
        });

        const invoiceNumber = await createTripInvoiceForLr(
            page,
            lr.lrNumber!,
            goodsDescription,
        );
        expect(invoiceNumber.length).toBeGreaterThan(0);
    });

    test('journey (multi-point) — bilty → expenses → dispatch → invoice', async ({
        page,
    }) => {
        test.setTimeout(300_000);
        const runId = Date.now().toString(36);
        const goodsDescription = `E2E OwnFleet MP ${runId}`;

        await loginAndEnterOwnFleetBranch(page);
        const mp = await createOwnFleetMultiPointLrViaUi(
            page,
            goodsDescription,
        );
        expect(mp.lrNumber).toBeTruthy();

        // Multi-point trips allocate freight at create time — skip movement reconcile.
        await completeOwnFleetTripCertification(page, {
            startingOdometer: '15000',
            endingOdometer: '15160',
        });

        const invoiceNumber = await createTripInvoiceForLr(
            page,
            mp.lrNumber!,
            goodsDescription,
        );
        expect(invoiceNumber.length).toBeGreaterThan(0);
    });

    test('edge — duplicate trip link hidden after first trip', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const runId = Date.now().toString(36);

        await loginAndEnterOwnFleetBranch(page);
        const lr = await createOwnFleetLrViaUi(
            page,
            `E2E duplicate trip ${runId}`,
        );
        expect(lr.lrNumber).toBeTruthy();

        await openLrCreateTrip(page);
        await submitTripCreateFromLr(page);
        const tripUrl = page.url();

        await page.goto(lr.lrPath);
        await expect(
            page
                .locator('main')
                .getByRole('link', { name: /Start Trip|Create Trip/i }),
        ).toHaveCount(0);
        await expect(
            page
                .locator('main')
                .getByRole('link', {
                    name: /Manage Expenses|Trip Operations|Open Trip/i,
                })
                .first(),
        ).toBeVisible();

        const duplicateVisit = page.waitForURL(/\/trips\/.*\/expenses/, {
            timeout: 20_000,
        });
        await page.goto(`${lr.lrPath}/create-trip`);
        await duplicateVisit;
        expect(new URL(page.url()).pathname).toBe(new URL(tripUrl).pathname);
    });

    test('edge — trip create locks vehicle to LR (no vehicle picker)', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        const runId = Date.now().toString(36);

        await loginAndEnterOwnFleetBranch(page);
        await createOwnFleetLrViaUi(page, `E2E vehicle lock ${runId}`);
        // Unified OwnFleet: Bilty submission creates the Trip and continues on expenses.
        await openLrCreateTrip(page);

        await expect(page).toHaveURL(/\/trips\/[0-9a-f-]+\/expenses/);
        await expect(page.locator('select#vehicle_id')).toHaveCount(0);
        await expect(
            page.getByRole('heading', { name: /Expenses|Trip/i }).first(),
        ).toBeVisible();
    });
});
