import { expect, test } from '@playwright/test';
import {
    createBrokerCustomerInvoice,
    createBrokerLrViaUi,
    createLorryHireFromLr,
    loginAndEnterBrokerBranch,
    markDeliveredFromHire,
    recordBrokerInvoicePayments,
    recordVoucherPaymentFromHire,
} from '../fixtures/broker-workflow';
import { demoCredentials, loginAs } from '../fixtures/auth';
import {
    DEMO_OWNER_EMAIL,
    enterDemoAlphaBranch,
} from '../fixtures/demo-workspace';
import {
    createAndDispatchPartloadChallan,
    createDeliveryReceiptFromPending,
    createInwardFromChallan,
    createPartloadInvoiceForLrs,
    createPartloadLrViaUi,
    loginAndEnterPartloadBranch,
    recordPartloadInvoicePayments,
} from '../fixtures/partload-workflow';
import {
    addDieselExpense,
    createOwnFleetLrViaUi,
    createTripInvoiceForLr,
    dispatchAndCompleteTrip,
    loginAndEnterOwnFleetBranch,
    openLrCreateTrip,
    reconcileTripMovement,
    recordTripInvoicePayments,
    releaseOwnFleetDemoVehicles,
    submitTripCreateFromLr,
} from '../fixtures/ownfleet-workflow';
import {
    collectUxJourneyMetrics,
    startUxJourneyMeter,
    writeUxMeasurements,
    type UxJourneyMeasurement,
} from '../fixtures/ux-journey-metrics';

const measurements: UxJourneyMeasurement[] = [];

test.describe.configure({ mode: 'serial' });

test.describe('UX workflow interaction measurement (after tree)', () => {
    test.beforeAll(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test.afterEach(() => {
        if (measurements.length === 0) {
            return;
        }
        writeUxMeasurements('measurements-after.json', measurements);
    });

    test('4 — Awaiting Lorry Hire (dashboard → filtered register)', async ({
        page,
    }) => {
        const meter = await startUxJourneyMeter(page);
        const { password } = demoCredentials();
        await loginAs(page, DEMO_OWNER_EMAIL, password);
        await enterDemoAlphaBranch(page);
        await page.goto('/operations');

        const awaiting = page.getByRole('link', {
            name: /Bilty awaiting Hire/i,
        });
        test.skip((await awaiting.count()) === 0, 'No broker attention card.');

        await awaiting.first().click();
        await expect(page).toHaveURL(/lorry-receipts/);

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'awaiting_lorry_hire',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                [
                    'Segment starts after login; includes branch entry navigation.',
                ],
            ),
        );
    });

    test('5 — Open Lorry Hires (dashboard → filtered register)', async ({
        page,
    }) => {
        const meter = await startUxJourneyMeter(page);
        const { password } = demoCredentials();
        await loginAs(page, DEMO_OWNER_EMAIL, password);
        await enterDemoAlphaBranch(page);
        await page.goto('/operations');

        const openHires = page.getByRole('link', { name: /Open Lorry Hires/i });
        test.skip((await openHires.count()) === 0, 'No open hires card.');

        await openHires.first().click();
        await expect(page).toHaveURL(/lorry-hires/);

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'open_lorry_hires',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                [
                    'Segment starts after login; includes branch entry navigation.',
                ],
            ),
        );
    });

    test('6 — Master Quick Add (party field on bilty create)', async ({
        page,
    }) => {
        const meter = await startUxJourneyMeter(page);
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');
        await expect(
            page.getByText(/Create|Lorry Receipt|Bilty/i).first(),
        ).toBeVisible({ timeout: 30_000 });

        const trigger = page.locator('#billing_customer_party_id-trigger');
        await expect(trigger).toBeVisible({ timeout: 20_000 });
        await trigger.click();
        const add = page
            .locator('#billing_customer_party_id-trigger')
            .locator(
                'xpath=ancestor::div[.//button[normalize-space()="+ Add"]][1]',
            )
            .getByRole('button', { name: '+ Add', exact: true })
            .first();
        if ((await add.count()) > 0) {
            await add.click();
            await page.keyboard.press('Escape');
        }

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'master_quick_add',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                [
                    'Opens Quick Add sheet when entitled; Escape closes without save.',
                ],
            ),
        );
    });

    test('1 — Broker settlement (LR → hire → voucher → deliver → invoice → payment)', async ({
        page,
    }) => {
        test.setTimeout(360_000);
        const runId = Date.now().toString(36);
        const meter = await startUxJourneyMeter(page);

        await loginAndEnterBrokerBranch(page);
        const lr = await createBrokerLrViaUi(
            page,
            `UX measure broker ${runId}`,
        );
        const hire = await createLorryHireFromLr(page);
        await recordVoucherPaymentFromHire(page, hire.hirePath, '2000');
        await markDeliveredFromHire(page, hire.hirePath);
        const invoiceNumber = await createBrokerCustomerInvoice(
            page,
            lr.lrNumber!,
        );
        expect(invoiceNumber.length).toBeGreaterThan(0);
        await recordBrokerInvoicePayments(page, '5000');

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'broker_settlement',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                ['Happy-path settlement without memo/POD assign detour.'],
            ),
        );
    });

    test('2 — OwnFleet settlement (bilty → trip → complete → invoice → payment)', async ({
        page,
    }) => {
        test.setTimeout(360_000);
        releaseOwnFleetDemoVehicles();
        const runId = Date.now().toString(36);
        const meter = await startUxJourneyMeter(page);

        await loginAndEnterOwnFleetBranch(page);
        const lr = await createOwnFleetLrViaUi(
            page,
            `UX measure ownfleet ${runId}`,
        );
        await openLrCreateTrip(page);
        await submitTripCreateFromLr(page);
        await reconcileTripMovement(page, {
            weight: '1000',
            freight: '15000',
        });
        await addDieselExpense(page);
        await dispatchAndCompleteTrip(page, '8800', '9120');
        await createTripInvoiceForLr(
            page,
            lr.lrNumber!,
            `UX measure ownfleet ${runId}`,
        );
        await recordTripInvoicePayments(page, '5000');

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'ownfleet_settlement',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                ['Uses complete-workflow helpers; diesel expense included.'],
            ),
        );
    });

    test('3 — Partload settlement (booking → challan → inward → DR → invoice → payment)', async ({
        page,
    }) => {
        test.setTimeout(480_000);
        const runId = Date.now().toString(36);
        const meter = await startUxJourneyMeter(page);

        await loginAndEnterPartloadBranch(page);
        const lr = await createPartloadLrViaUi(
            page,
            `UX measure partload ${runId}`,
        );
        const challanPath = await createAndDispatchPartloadChallan(page, [
            lr.lrNumber!,
        ]);
        await createInwardFromChallan(page, challanPath);
        await createDeliveryReceiptFromPending(page, [lr.lrNumber!]);
        await createPartloadInvoiceForLrs(page, [lr.lrNumber!]);
        await recordPartloadInvoicePayments(page, '2500');

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'partload_settlement',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                [
                    'Single-bilty partload path via existing complete-workflow helpers.',
                ],
            ),
        );
    });

    test('7 — Invoice creation (FTL create for delivered bilty)', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36);
        const meter = await startUxJourneyMeter(page);

        await loginAndEnterBrokerBranch(page);
        const lr = await createBrokerLrViaUi(page, `UX invoice only ${runId}`);
        const hire = await createLorryHireFromLr(page);
        await markDeliveredFromHire(page, hire.hirePath);
        await createBrokerCustomerInvoice(page, lr.lrNumber!);

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'invoice_creation',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                [
                    'Includes setup LR+hire+deliver before FTL invoice screen; not invoice form alone.',
                ],
            ),
        );
    });

    test('8 — Customer payment (receive payment on issued invoice)', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36);
        const meter = await startUxJourneyMeter(page);

        await loginAndEnterBrokerBranch(page);
        const lr = await createBrokerLrViaUi(page, `UX payment only ${runId}`);
        const hire = await createLorryHireFromLr(page);
        await markDeliveredFromHire(page, hire.hirePath);
        await createBrokerCustomerInvoice(page, lr.lrNumber!);
        await recordBrokerInvoicePayments(page, '3000');

        measurements.push(
            await collectUxJourneyMetrics(
                page,
                'customer_payment',
                'after',
                meter.startedAt,
                meter.inertiaVisits,
                meter.networkRequests,
                [
                    'Includes invoice setup; payment segment is receive-payment dialog + confirmation.',
                ],
            ),
        );
    });
});
