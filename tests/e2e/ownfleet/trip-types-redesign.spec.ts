import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { expect, type Page, test } from '@playwright/test';
import { e2eArtisanEnv } from '../e2e-environment';
import {
    loginAndEnterBrokerBranch,
    selectOptionAt,
} from '../fixtures/broker-workflow';
import {
    addDieselExpense,
    createTripInvoiceForLr,
    dispatchAndCompleteTrip,
    selectFirstOwnVehicle,
} from '../fixtures/ownfleet-workflow';

const SCREENSHOT_DIR = path.resolve(
    process.cwd(),
    'storage/visual-certification/ownfleet-trip-types',
);

function todayIsoDate(): string {
    return new Date().toISOString().slice(0, 10);
}

function addDaysIsoDate(days: number): string {
    const dt = new Date();
    dt.setDate(dt.getDate() + days);
    return dt.toISOString().slice(0, 10);
}

function shotPath(filename: string): string {
    fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });
    return path.join(SCREENSHOT_DIR, filename);
}

function releaseFreeDemoVehicles(): void {
    try {
        execSync(
            `php artisan tinker --execute '${[
                'use App\\Models\\Trip;',
                '$rows = Trip::query()->whereIn("status", ["pending","in_progress"])->whereNull("deleted_at")->with("vehicle")->get();',
                'foreach ($rows as $trip) {',
                '  $reg = (string) ($trip->vehicle?->registration_number ?? "");',
                '  if (!str_contains($reg, "FREE") && !str_contains($reg, "DEMO")) { continue; }',
                '  $trip->forceFill(["status" => "cancelled", "cancelled_at" => now(), "cancellation_remark" => "E2E trip-types release"])->save();',
                '}',
            ].join(' ')}'`,
            {
                cwd: process.cwd(),
                stdio: 'ignore',
                timeout: 60_000,
                env: e2eArtisanEnv(),
            },
        );
    } catch {
        // Best-effort cleanup
    }
}

function queryTinkerJson(phpBody: string): Record<string, unknown> {
    const raw = execSync(`php artisan tinker --execute '${phpBody}'`, {
        cwd: process.cwd(),
        encoding: 'utf8',
        timeout: 60_000,
        env: e2eArtisanEnv(),
    });
    const jsonLine = raw
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line.startsWith('{') && line.endsWith('}'))
        .pop();
    if (!jsonLine) {
        throw new Error(`Expected JSON line from tinker, got:\n${raw}`);
    }
    return JSON.parse(jsonLine) as Record<string, unknown>;
}

async function selectVehicleByReg(page: Page, matcher: RegExp): Promise<void> {
    await page.locator('#vehicle_id-trigger').click();
    const listbox = page.getByRole('listbox');
    await expect(listbox).toBeVisible({ timeout: 10_000 });
    const opt = listbox.getByRole('option', { name: matcher }).first();
    await expect(opt).toBeVisible({ timeout: 10_000 });
    await opt.click();
    const switchBtn = page.getByRole('button', {
        name: 'Switch Truck',
        exact: true,
    });
    if (
        await switchBtn
            .waitFor({ state: 'visible', timeout: 1_000 })
            .then(() => true)
            .catch(() => false)
    ) {
        await switchBtn.click();
    }
}

async function selectStationByIndex(
    page: Page,
    selector: string,
    index: number,
): Promise<string> {
    const field = page.locator(selector);
    const trigger = page.locator(`${selector}-trigger`);
    if ((await trigger.count()) > 0) {
        await expect(trigger).toBeVisible({ timeout: 10_000 });
    } else {
        await expect(field).toBeVisible({ timeout: 10_000 });
    }
    const opt = field.locator('option[value]:not([value=""])').nth(index);
    const value = await opt.getAttribute('value');
    if (!value) {
        throw new Error(`Missing station option index ${index} on ${selector}`);
    }
    await field.selectOption(value);
    return value;
}

async function selectPartyOption(
    page: Page,
    fieldId: string,
    matcher?: RegExp,
): Promise<void> {
    const trigger = page.locator(`#${fieldId}-trigger`);
    await expect(trigger).toBeVisible({ timeout: 10_000 });
    await trigger.click();
    const listbox = page.getByRole('listbox');
    await expect(listbox).toBeVisible({ timeout: 10_000 });
    const option = matcher
        ? listbox.getByRole('option', { name: matcher }).first()
        : listbox.getByRole('option').first();
    await expect(option).toBeVisible({ timeout: 10_000 });
    await option.click();
}

async function fillStep1MetricsAndSection4(
    page: Page,
    options?: {
        startMeter?: string;
        endMeter?: string;
        dieselRate?: string;
        fuelAvg?: string;
        notes?: string;
    },
): Promise<void> {
    const tomorrow = addDaysIsoDate(1);
    await expect(page.getByTestId('trip-start-date-from-bilty')).toBeVisible();
    await page.locator('#trip_expected_end_at').fill(tomorrow);
    if (options?.startMeter) {
        await page
            .locator('#planned_starting_odometer')
            .fill(options.startMeter);
    }
    await page
        .locator('#diesel_rate_per_liter')
        .fill(options?.dieselRate ?? '95');
    await page
        .locator('#planned_mileage_km_per_liter')
        .fill(options?.fuelAvg ?? '4.50');

    // Open Section 4 (Reference, End Meter & Notes)
    const sec4Toggle = page
        .getByTestId('ownfleet-advanced-section')
        .locator('button')
        .first();
    if ((await sec4Toggle.getAttribute('aria-expanded')) !== 'true') {
        await sec4Toggle.click();
    }
    if (options?.endMeter) {
        await page.locator('#ending_odometer').fill(options.endMeter);
    }
    await page
        .locator('#planning_notes')
        .fill(options?.notes ?? 'E2E legacy aligned plan');
}

const CONFIRM_VIEWPORTS = [
    { width: 1280, height: 800, tag: '1280' },
    { width: 1366, height: 768, tag: '1366' },
    { width: 1440, height: 900, tag: '1440' },
    { width: 1920, height: 1080, tag: '1920' },
] as const;

async function assertDialogFitsViewport(page: Page): Promise<void> {
    const dialog = page.getByTestId('confirmation-dialog');
    await expect(dialog).toBeVisible({ timeout: 10_000 });
    const metrics = await dialog.evaluate((el) => ({
        clientHeight: el.clientHeight,
        scrollHeight: el.scrollHeight,
        boxHeight: el.getBoundingClientRect().height,
        viewportHeight: window.innerHeight,
    }));
    expect(metrics.boxHeight).toBeLessThanOrEqual(metrics.viewportHeight);
    expect(metrics.scrollHeight).toBeLessThanOrEqual(metrics.clientHeight + 48);
}

async function assertDialogAcrossViewports(
    page: Page,
    shotPrefix: string,
): Promise<void> {
    for (const viewport of CONFIRM_VIEWPORTS) {
        await page.setViewportSize({
            width: viewport.width,
            height: viewport.height,
        });
        await assertDialogFitsViewport(page);
        await page.screenshot({
            path: shotPath(`${shotPrefix}-${viewport.tag}.png`),
        });
    }
}

async function fillLoadedLeg(
    page: Page,
    index: number,
    values: {
        toStationIndex?: number;
        weight: string;
        rate: string;
        distance: string;
        goodsIndex?: number;
        units?: string;
        goodsValue?: string;
    },
): Promise<void> {
    const card = page.getByTestId(`round-trip-leg-${index}`);
    if ((await card.locator('.trf-leg__fields').isVisible()) === false) {
        await card.locator('.trf-leg__summary').click();
    }
    if (values.toStationIndex !== undefined) {
        await selectStationByIndex(
            page,
            `#leg_${index}_to_station`,
            values.toStationIndex,
        );
    }
    await selectOptionAt(
        page,
        `#leg_${index}_goods_type`,
        values.goodsIndex ?? 0,
    );
    if (values.goodsValue) {
        await page.locator(`#leg_${index}_goods_value`).fill(values.goodsValue);
    }
    if (values.units) {
        await page.locator(`#leg_${index}_package_count`).fill(values.units);
    }
    await page.locator(`#leg_${index}_actual_weight`).fill(values.weight);
    await page.locator(`#leg_${index}_rate`).fill(values.rate);
    await page.locator(`#leg_${index}_distance`).fill(values.distance);
}

test.describe('OwnFleet Bilty Legacy-Reconstructed Trip Types', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
        releaseFreeDemoVehicles();
    });

    test('One Way create, substitute driver, legacy metrics, diesel performance card, confirmation, edit & DB verification', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const runId = Date.now().toString(36);
        const lrNumber = `OW-E2E-${runId}`;

        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');

        await page.locator('#lr_number').fill(lrNumber);
        await page.locator('#lr_date').fill(todayIsoDate());
        await selectOptionAt(page, '#billing_customer_party_id', 0);

        await selectVehicleByReg(page, /MH12FREE/);

        await expect(page.getByText('Vehicle & Driver')).toBeVisible();
        await expect(page.getByText('Pay To')).toHaveCount(0);
        await expect(page.getByTestId('driver-primary-badge')).toBeVisible();
        await expect(page.getByTestId('trip-type-one_way')).toHaveAttribute(
            'aria-checked',
            'true',
        );

        // Select temporary substitute driver
        await selectPartyOption(page, 'driver_party_id', /Substitute/i);
        await expect(page.getByTestId('driver-substitute-badge')).toBeVisible();

        await expect(
            page.getByTestId('ownfleet-one-way-section'),
        ).toBeVisible();
        await expect(page.locator('input[type="time"]')).toHaveCount(0);
        await expect(page.getByText('Start Time', { exact: true })).toHaveCount(
            0,
        );
        await expect(
            page.getByText('Expected End Time', { exact: true }),
        ).toHaveCount(0);

        // Date ordering guard: Expected End Date < Bilty Date
        const laterDate = addDaysIsoDate(2);
        await page.locator('#lr_date').fill(laterDate);
        await page.locator('#trip_expected_end_at').fill(todayIsoDate());
        await expect(
            page.getByText('Expected end date cannot precede the Bilty Date.'),
        ).toBeVisible();
        await page.locator('#lr_date').fill(todayIsoDate());
        await page.locator('#trip_expected_end_at').fill('');

        await selectStationByIndex(page, '#leg_0_from_station', 0);
        await selectStationByIndex(page, '#leg_0_to_station', 1);
        await fillLoadedLeg(page, 0, {
            weight: '5',
            rate: '3000',
            distance: '360',
            units: '10',
            goodsValue: '150000',
        });

        await fillStep1MetricsAndSection4(page, {
            startMeter: '10000',
            endMeter: '10400',
            dieselRate: '95',
            fuelAvg: '4.50',
            notes: `One Way Legacy UI ${runId}`,
        });

        await expect(
            page.getByTestId('ownfleet-diesel-performance-card'),
        ).toBeVisible();
        await expect(page.getByTestId('ownfleet-trip-summary')).toContainText(
            '15,000.00',
        );

        await page.screenshot({
            path: shotPath('01-one-way-form-1440.png'),
            fullPage: true,
        });

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Confirm OwnFleet One Way Bilty'),
        ).toBeVisible();
        await assertDialogAcrossViewports(page, '02-one-way-confirm');

        await page.getByTestId('ownfleet-confirm-submit').click();
        await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });

        const showUrl = page.url();
        const lrId = showUrl.split('/').pop()!;
        await expect(page.getByText('One Way').first()).toBeVisible();

        const dbCreated = queryTinkerJson(
            [
                'use App\\Models\\LorryReceipt, App\\Models\\Trip, App\\Models\\TripExpense;',
                `$lr = LorryReceipt::findOrFail("${lrId}");`,
                `$trip = Trip::findOrFail($lr->trip_id);`,
                'echo json_encode([',
                '  "trip_type" => $trip->trip_type,',
                '  "freight_total" => $lr->freight_total,',
                '  "ending_odometer" => $trip->ending_odometer,',
                '  "expenses_count" => TripExpense::where("trip_id", $trip->id)->count(),',
                '  "is_sub" => $trip->substitute_driver_party_id !== null,',
                '  "primary_kept" => $trip->vehicle->primary_driver_party_id !== $trip->substitute_driver_party_id,',
                '])."\\n";',
            ].join(' '),
        );
        expect(dbCreated.trip_type).toBe('one_way');
        expect(dbCreated.freight_total).toBe('15000.00');
        expect(dbCreated.ending_odometer).toBe('10400.0');
        expect(dbCreated.expenses_count).toBe(0);
        expect(dbCreated.is_sub).toBe(true);
        expect(dbCreated.primary_kept).toBe(true);

        // Edit One Way: update weight to 6 MT
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(`${showUrl}/edit`);
        await expect(page.getByTestId('trip-type-one_way')).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await page.locator('#leg_0_actual_weight').fill('6');
        await page.screenshot({
            path: shotPath('03-one-way-edit-1440.png'),
            fullPage: true,
        });
        await page.getByRole('button', { name: 'Update', exact: true }).click();

        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Confirm OwnFleet One Way Update'),
        ).toBeVisible();
        await assertDialogAcrossViewports(page, '03-one-way-edit-confirm');

        await page.getByTestId('ownfleet-confirm-submit').click();
        await expect(page).toHaveURL(showUrl, { timeout: 30_000 });
        await expect(page.getByText('18,000.00').first()).toBeVisible();
    });

    test('Trip Type switch + Round Trip create (loaded return + stop-wise customer) + Print + Edit intermediate stop', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const runId = Date.now().toString(36);
        const lrNumber = `RT-E2E-${runId}`;

        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');

        await page.locator('#lr_number').fill(lrNumber);
        await page.locator('#lr_date').fill(todayIsoDate());
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await selectFirstOwnVehicle(page);

        await selectStationByIndex(page, '#leg_0_from_station', 0);
        await selectStationByIndex(page, '#leg_0_to_station', 1);
        await page.locator('#leg_0_actual_weight').fill('2');

        await page.getByTestId('trip-type-round_trip').click();
        await expect(
            page.getByRole('heading', { name: 'Switch Trip Type?' }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: 'Switch Trip Type', exact: true })
            .click();

        await expect(
            page.getByTestId('ownfleet-round-trip-section'),
        ).toBeVisible();

        // Leg 1 (Outward)
        await selectStationByIndex(page, '#leg_0_to_station', 2);
        await fillLoadedLeg(page, 0, {
            weight: '4',
            rate: '3000',
            distance: '160',
        });

        // Leg 2 (Loaded Return with Stop-wise Customer toggle)
        await page.getByTestId('round-trip-leg-1-empty-toggle').uncheck();
        await fillLoadedLeg(page, 1, {
            weight: '2.5',
            rate: '2800',
            distance: '160',
        });
        await page
            .getByTestId('round-trip-segment-1-billing-customer')
            .locator('button.trf-switch-pill')
            .click();
        await selectPartyOption(
            page,
            'leg_1_billing_customer',
            /Return Customer/i,
        );

        await fillStep1MetricsAndSection4(page, {
            dieselRate: '95',
            fuelAvg: '4.50',
        });

        await page.screenshot({
            path: shotPath('04-round-trip-form-1440.png'),
            fullPage: true,
        });

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Confirm OwnFleet Round Trip Bilty'),
        ).toBeVisible();
        await assertDialogAcrossViewports(page, '05-round-trip-confirm');

        await page.getByTestId('ownfleet-confirm-submit').click();
        await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });

        const showUrl = page.url();
        await expect(
            page.getByText('Round Trip Route Legs', { exact: false }),
        ).toBeVisible();

        // Edit Pending Round Trip: add intermediate stop (3 sequential closed-loop legs)
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(`${showUrl}/edit`);
        await page.getByTestId('round-trip-add-stop').click();
        await expect(page.getByTestId('round-trip-leg-2')).toBeVisible();
        await selectStationByIndex(page, '#leg_1_to_station', 1);
        await fillLoadedLeg(page, 1, {
            weight: '3',
            rate: '1500',
            distance: '90',
        });

        await page.getByRole('button', { name: 'Update', exact: true }).click();
        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Confirm OwnFleet Round Trip Update'),
        ).toBeVisible();
        await page.getByTestId('ownfleet-confirm-submit').click();
        await expect(page).toHaveURL(showUrl, { timeout: 30_000 });
        await expect(page.getByText('12,000.00').first()).toBeVisible();
        await expect(page.getByText('4,500.00').first()).toBeVisible();
    });

    test('Multi-Point N->N pickups & drops, weight balance, Save & Add Expenses, Edit, Complete & Invoice', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        const runId = Date.now().toString(36);
        const lrNumber = `MP-E2E-${runId}`;

        await page.setViewportSize({ width: 1440, height: 900 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');

        await page.locator('#lr_number').fill(lrNumber);
        await page.locator('#lr_date').fill(todayIsoDate());
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await selectFirstOwnVehicle(page);

        await page.getByTestId('trip-type-multi_point').click();
        await expect(
            page.getByTestId('ownfleet-multi-point-section'),
        ).toBeVisible();

        // Pickup 1: 5 MT, Pickup 2: 3 MT
        await selectStationByIndex(page, '#mp_pickup_0_station', 0);
        await selectOptionAt(page, '#mp_pickup_0_goods', 0);
        await page.locator('#mp_pickup_0_weight').fill('5');

        await page.getByTestId('mp-add-pickup').click();
        await selectStationByIndex(page, '#mp_pickup_1_station', 1);
        await selectOptionAt(page, '#mp_pickup_1_goods', 0);
        await page.locator('#mp_pickup_1_weight').fill('3');

        // Drop 1: 3 MT from P001 + 3 MT from P002
        await selectStationByIndex(page, '#mp_drop_0_station', 2);
        await page.locator('#mp_alloc_0_0_actual_wt').fill('3');
        await page.locator('#mp_alloc_0_0_rate').fill('3000');

        await page.getByTestId('mp-drop-0-add-alloc').click();
        const p2Opt = page
            .locator('#mp_alloc_0_1_pickup option')
            .filter({ hasText: /P002/ })
            .first();
        if ((await p2Opt.count()) > 0) {
            const p2Val = await p2Opt.getAttribute('value');
            if (p2Val) {
                await page.locator('#mp_alloc_0_1_pickup').selectOption(p2Val);
            }
        }
        await page.locator('#mp_alloc_0_1_actual_wt').fill('3');
        await page.locator('#mp_alloc_0_1_rate').fill('2500');

        await expect(page.getByTestId('mp-balance-bar')).toContainText(
            'Remaining 2 ton',
        );

        // Drop 2: Remaining 2 MT from P001 -> Balanced & 3 Bilties
        await page.getByTestId('mp-add-drop').click();
        await selectStationByIndex(page, '#mp_drop_1_station', 1);
        await page.locator('#mp_alloc_1_0_actual_wt').fill('2');
        await page.locator('#mp_alloc_1_0_rate').fill('2500');

        await expect(page.getByTestId('mp-balance-bar')).toContainText(
            'Remaining 0 ton',
        );
        await expect(page.getByTestId('mp-balance-bar')).toContainText(
            'Generates 3 Bilties',
        );

        await fillStep1MetricsAndSection4(page, {
            dieselRate: '95',
            fuelAvg: '4.50',
        });

        await page.screenshot({
            path: shotPath('06-multi-point-form-1440.png'),
            fullPage: true,
        });

        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Confirm OwnFleet Multi-Point Bilty'),
        ).toBeVisible();
        await assertDialogAcrossViewports(page, '07-multi-point-confirm');

        // Save & Add Expenses -> lands directly on Trip Expenses
        await page
            .getByRole('button', { name: 'Save & Add Expenses', exact: true })
            .click();
        await expect(page).toHaveURL(/\/trips\/[0-9a-f-]+\/expenses$/, {
            timeout: 30_000,
        });

        await page.setViewportSize({ width: 1440, height: 900 });
        await expect(page.getByText('Multi-Point').first()).toBeVisible();
        // Current Multi-Point persistence stores every allocation on one Bilty.
        await expect(page.getByText(`${lrNumber}-1`).first()).toBeVisible();
        await expect(page.getByText(`${lrNumber}-2`)).toHaveCount(0);
        await expect(page.getByText(`${lrNumber}-3`)).toHaveCount(0);

        const expensesUrl = page.url();
        await page
            .getByRole('link', { name: `${lrNumber}-1` })
            .first()
            .click();
        await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/);
        await page.goto(`${page.url()}/edit`);
        await expect(page.getByTestId('trip-type-multi_point')).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await page.screenshot({
            path: shotPath('08-multi-point-edit-1440.png'),
            fullPage: true,
        });

        await page.getByRole('button', { name: 'Update', exact: true }).click();
        await expect(
            page
                .getByTestId('confirmation-dialog')
                .getByText('Confirm OwnFleet Multi-Point Update'),
        ).toBeVisible();
        await page.getByTestId('ownfleet-confirm-submit').click();
        await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
            timeout: 30_000,
        });
        await page.goto(expensesUrl);
        await expect(page).toHaveURL(expensesUrl);

        await addDieselExpense(page);
        await dispatchAndCompleteTrip(page, '18400', '18760');
        const invoiceNumber = await createTripInvoiceForLr(
            page,
            `${lrNumber}-1`,
            'MP',
        );
        expect(invoiceNumber.length).toBeGreaterThan(0);
    });
});
