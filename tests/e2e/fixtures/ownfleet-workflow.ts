import { execSync } from 'node:child_process';
import { expect, type Page } from '@playwright/test';
import { e2eArtisanEnv } from '../e2e-environment';
import { demoCredentials, loginAs } from './auth';
import { enterDemoAlphaBranch } from './demo-workspace';

export const ownFleetDemoPassword = (): string => demoCredentials().password;

/**
 * Cancel leftover Pending/In Progress trips on FREE/DEMO plates so journeys are not
 * blocked by interrupted prior runs. Preserves the PEND overlap fixture.
 */
export function releaseOwnFleetDemoVehicles(): void {
    try {
        execSync(
            `php artisan tinker --execute '${[
                'use App\\Models\\Trip;',
                '$rows = Trip::query()->whereIn("status", ["pending","in_progress"])->whereNull("deleted_at")->with("vehicle")->get();',
                'foreach ($rows as $trip) {',
                '  $reg = (string) ($trip->vehicle?->registration_number ?? "");',
                '  if (!str_contains($reg, "FREE") && !str_contains($reg, "DEMO")) { continue; }',
                '  $trip->forceFill(["status" => "cancelled", "cancelled_at" => now(), "cancellation_remark" => "E2E fixture release"])->save();',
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
        // Best-effort cleanup — journey assertions still enforce overlap rules.
    }
}

/**
 * Shared FormConfirmationDialog — click Confirm create/save when present.
 */
async function confirmFormDialog(page: Page): Promise<void> {
    const dialog = page.getByRole('dialog');
    const confirm = dialog.getByRole('button', {
        name: /Confirm (create|save|delete)|Confirm & (Create|Update)/i,
    });
    const visible = await confirm
        .waitFor({ state: 'visible', timeout: 5_000 })
        .then(() => true)
        .catch(() => false);
    if (!visible) {
        return;
    }
    await confirm.click();
}

/**
 * Purpose-built OwnFleet confirmation (Rules §49) — click its specific action and wait for it to close.
 */
export async function confirmOwnFleetDialog(
    page: Page,
    confirmLabel: string | RegExp,
): Promise<void> {
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible({ timeout: 10_000 });
    await dialog.getByRole('button', { name: confirmLabel }).click();
    await expect(dialog).toBeHidden({ timeout: 30_000 });
}

export async function loginAndEnterOwnFleetBranch(page: Page): Promise<void> {
    const { email, password } = demoCredentials();
    await loginAs(page, email, password);
    await enterDemoAlphaBranch(page);
}

function todayIsoDate(): string {
    return new Date().toISOString().slice(0, 10);
}

/**
 * Prefer free Own demo vehicles (DEMO/FREE). Skip PEND — that plate is reserved
 * for the seeded active Pending-trip fixture and must stay locked for overlap tests.
 */
export async function selectFirstOwnVehicle(page: Page): Promise<void> {
    const vehicle = page.locator('#vehicle_id');
    await expect(page.locator('#vehicle_id-trigger')).toBeVisible();
    const options = vehicle.locator('option[value]:not([value=""])');
    const count = await options.count();

    const pick = async (matcher: RegExp): Promise<boolean> => {
        for (let i = 0; i < count; i += 1) {
            const text = (await options.nth(i).textContent()) ?? '';
            if (
                /\bOwn\b/i.test(text) &&
                !/\bMarket\b/i.test(text) &&
                !/PEND/i.test(text) &&
                matcher.test(text)
            ) {
                const value = await options.nth(i).getAttribute('value');
                if (value) {
                    await vehicle.selectOption(value);
                    return true;
                }
            }
        }
        return false;
    };

    // Prefer FREE (dedicated unlocked e2e vehicle) over DEMO (may hold completed
    // invoice history or leftover active trips from interrupted runs).
    if (await pick(/FREE/i)) {
        return;
    }
    if (await pick(/DEMO/i)) {
        return;
    }
    if (await pick(/.*/)) {
        return;
    }

    await page.locator('#vehicle_id-trigger').click();
    const listbox = page.getByRole('listbox');
    await expect(listbox).toBeVisible({ timeout: 10_000 });
    const preferred = listbox
        .getByRole('option')
        .filter({ hasText: /Own vehicle/i })
        .filter({ hasNotText: /PEND|Market/i })
        .filter({ hasText: /FREE/i })
        .first();
    if ((await preferred.count()) > 0) {
        await expect(preferred).toBeVisible({ timeout: 10_000 });
        await preferred.click();
        return;
    }
    const ownOption = listbox
        .getByRole('option')
        .filter({ hasText: /Own vehicle/i })
        .filter({ hasNotText: /PEND|Market/i })
        .first();
    await expect(ownOption).toBeVisible({ timeout: 10_000 });
    await ownOption.click();
}

async function selectOptionAt(
    page: Page,
    selector: string,
    index: number,
): Promise<void> {
    const field = page.locator(selector);
    await expect(field).toBeAttached({ timeout: 15_000 });
    const fieldId =
        selector.startsWith('#') && !selector.includes('[')
            ? selector.slice(1)
            : await field.getAttribute('id');
    const trigger = fieldId ? page.locator(`#${fieldId}-trigger`) : null;
    if (trigger && (await trigger.count()) > 0) {
        await expect(trigger).toBeVisible();
    }
    const options = field.locator('option[value]:not([value=""])');
    const optionCount = await options.count();
    const value =
        optionCount > index
            ? await options.nth(index).getAttribute('value')
            : null;
    if (!value) {
        if (trigger && (await trigger.count()) > 0) {
            await trigger.click();
            const live = page
                .getByRole('listbox')
                .getByRole('option')
                .nth(index);
            await expect(live).toBeVisible({ timeout: 10_000 });
            await live.click();
            return;
        }
        throw new Error(`No option at index ${index} for ${selector}`);
    }
    await field.selectOption(value);
}

async function selectStationByIndex(
    page: Page,
    selector: string,
    index: number,
): Promise<void> {
    const field = page.locator(selector);
    const trigger = page.locator(`${selector}-trigger`);
    if ((await trigger.count()) > 0) {
        await expect(trigger).toBeVisible({ timeout: 10_000 });
    } else {
        await expect(field).toBeVisible({ timeout: 10_000 });
    }
    const options = field.locator('option[value]:not([value=""])');
    const optionCount = await options.count();
    const value =
        optionCount > index
            ? await options.nth(index).getAttribute('value')
            : null;
    if (!value) {
        throw new Error(`Missing station option index ${index} on ${selector}`);
    }
    await field.selectOption(value);
}

/**
 * Expand a round-trip stop accordion without toggling an already-open panel shut.
 */
async function ensureRoundTripStopExpanded(
    page: Page,
    stopIndex: number,
): Promise<void> {
    const goods = page.locator(`#leg_${stopIndex}_goods_type`);
    if (await goods.isVisible().catch(() => false)) {
        return;
    }
    const header = page
        .locator('.trf-leg__summary')
        .filter({ hasText: new RegExp(`^Stop ${stopIndex + 1}\\b`) })
        .first();
    await expect(header).toBeVisible({ timeout: 10_000 });
    await header.click();
    await expect(goods).toBeVisible({ timeout: 15_000 });
}

async function confirmSaveOwnFleetBilty(page: Page): Promise<void> {
    const submit = page.getByTestId('ownfleet-confirm-submit');
    if (
        await submit
            .waitFor({ state: 'visible', timeout: 3_000 })
            .then(() => true)
            .catch(() => false)
    ) {
        await submit.click();
        return;
    }
    await confirmOwnFleetDialog(page, 'Yes, Save Bilty');
}

async function readOwnFleetLrFromShowPage(
    page: Page,
    goodsDescription: string,
): Promise<OwnFleetLrContext> {
    const lrPath = new URL(page.url()).pathname;
    const heading = await page.getByRole('heading', { level: 1 }).innerText();
    const lrMatch = heading.match(/^(?:LR|Bilty)\s+(.+)$/i);
    const lrNumber = lrMatch?.[1]?.trim() ?? null;

    return { goodsDescription, lrNumber, lrPath };
}

async function beginOwnFleetBiltyCreate(page: Page): Promise<void> {
    await page.goto('/lorry-receipts');
    await expect(
        page.getByRole('heading', { name: 'Bilty Register' }),
    ).toBeVisible();
    await page.getByTestId('create-lr-direct').click();
    await expect(page).toHaveURL(/\/lorry-receipts\/create/);
    await expect(page.locator('#number_mode')).toHaveCount(0);
    await selectFirstOwnVehicle(page);
    await selectOptionAt(page, '#billing_customer_party_id', 0);
    await page.locator('#lr_date').fill(todayIsoDate());
}

export type OwnFleetLrContext = {
    goodsDescription: string;
    lrNumber: string | null;
    lrPath: string;
};

/**
 * Creates a pending OwnFleet LR with billing customer, stations, and fixed freight.
 */
export async function createOwnFleetLrViaUi(
    page: Page,
    goodsDescription: string,
): Promise<OwnFleetLrContext> {
    await beginOwnFleetBiltyCreate(page);
    await expect(page.getByTestId('ownfleet-one-way-section')).toBeVisible();
    await selectStationByIndex(page, '#leg_0_from_station', 0);
    await selectStationByIndex(page, '#leg_0_to_station', 1);

    await selectOptionAt(
        page,
        'select[name="route_legs[0][goods_type_id]"]',
        0,
    );
    await page.locator('#leg_0_actual_weight').fill('1');
    await page.locator('#leg_0_rate').fill('15000');

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await confirmSaveOwnFleetBilty(page);
    await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });

    return readOwnFleetLrFromShowPage(page, goodsDescription);
}

/**
 * Round-trip OwnFleet bilty (unified architecture) — outward loaded leg + loaded return.
 */
export async function createOwnFleetRoundTripLrViaUi(
    page: Page,
    goodsDescription: string,
): Promise<OwnFleetLrContext> {
    await beginOwnFleetBiltyCreate(page);
    await page.getByTestId('trip-type-round_trip').click();
    const switchDialog = page.getByRole('heading', {
        name: 'Switch Trip Type?',
    });
    if (
        await switchDialog
            .waitFor({ state: 'visible', timeout: 2_000 })
            .then(() => true)
            .catch(() => false)
    ) {
        await page
            .getByRole('button', { name: 'Switch Trip Type', exact: true })
            .click();
    }

    await expect(page.getByTestId('ownfleet-round-trip-section')).toBeVisible();

    // Accordion headers are role=button divs labelled "Stop N". Switching to
    // round-trip often expands the return stop — only click when collapsed.
    await ensureRoundTripStopExpanded(page, 0);
    await selectStationByIndex(page, '#leg_0_from_station', 0);
    await selectStationByIndex(page, '#leg_0_to_station', 2);
    await selectOptionAt(page, '#leg_0_goods_type', 0);
    await page.locator('#leg_0_actual_weight').fill('4');
    await page.locator('#leg_0_rate').fill('3000');
    await page.locator('#leg_0_distance').fill('160');

    await ensureRoundTripStopExpanded(page, 1);
    await page.getByTestId('round-trip-leg-1-empty-toggle').uncheck();
    await expect(page.locator('#leg_1_goods_type')).toBeVisible({
        timeout: 15_000,
    });
    await selectOptionAt(page, '#leg_1_goods_type', 0);
    await page.locator('#leg_1_actual_weight').fill('2.5');
    await page.locator('#leg_1_rate').fill('2800');
    await page.locator('#leg_1_distance').fill('160');

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await confirmSaveOwnFleetBilty(page);
    await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });
    await expect(page.getByText('Round Trip').first()).toBeVisible();

    return readOwnFleetLrFromShowPage(page, goodsDescription);
}

/**
 * Multi-point OwnFleet bilty — balanced single pickup/drop; lands on trip expenses.
 */
export async function createOwnFleetMultiPointLrViaUi(
    page: Page,
    goodsDescription: string,
): Promise<OwnFleetLrContext & { expensesPath: string }> {
    await beginOwnFleetBiltyCreate(page);
    await page.getByTestId('trip-type-multi_point').click();
    await expect(
        page.getByTestId('ownfleet-multi-point-section'),
    ).toBeVisible();

    await selectStationByIndex(page, '#mp_pickup_0_station', 0);
    await selectOptionAt(page, '#mp_pickup_0_goods', 0);
    await page.locator('#mp_pickup_0_weight').fill('5');

    await selectStationByIndex(page, '#mp_drop_0_station', 1);
    await page.locator('#mp_alloc_0_0_actual_wt').fill('5');
    await page.locator('#mp_alloc_0_0_rate').fill('2500');
    await expect(page.getByTestId('mp-balance-bar')).toContainText(
        'Remaining 0 ton',
    );

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    const saveAndExpenses = page.getByRole('button', {
        name: 'Save & Add Expenses',
        exact: true,
    });
    await expect(saveAndExpenses).toBeVisible({ timeout: 10_000 });
    await saveAndExpenses.click();
    await expect(page).toHaveURL(/\/trips\/[0-9a-f-]+\/expenses$/, {
        timeout: 30_000,
    });
    await expect(page.getByText('Multi-Point').first()).toBeVisible();

    const expensesPath = new URL(page.url()).pathname;
    const biltyLabel = page
        .locator('main')
        .getByText(/\bBilty\s+\d+/i)
        .first();
    let lrNumber: string | null = null;
    if ((await biltyLabel.count()) > 0) {
        const labelText = (await biltyLabel.textContent())?.trim() ?? '';
        lrNumber = labelText.match(/\bBilty\s+(\d+)/i)?.[1] ?? null;
    }
    if (!lrNumber) {
        const subBiltyLink = page
            .locator('main a[href*="/lorry-receipts/"]')
            .filter({ hasText: /\d/ })
            .first();
        await expect(subBiltyLink).toBeVisible({ timeout: 15_000 });
        const biltyText = (await subBiltyLink.textContent())?.trim() ?? '';
        lrNumber = biltyText.match(/\b(\d{1,6})\b/)?.[1] ?? null;
    }

    return {
        goodsDescription,
        lrNumber,
        lrPath: expensesPath,
        expensesPath,
    };
}

/**
 * Certification close-out: optional movement reconcile, diesel, dispatch and delivery.
 */
export async function completeOwnFleetTripCertification(
    page: Page,
    options: {
        endingOdometer: string;
        reconcile?: { freight: string; weight: string };
        startingOdometer: string;
    },
): Promise<void> {
    if (options.reconcile) {
        await reconcileTripMovement(page, options.reconcile);
    }
    await addDieselExpense(page);
    await dispatchAndCompleteTrip(
        page,
        options.startingOdometer,
        options.endingOdometer,
    );
}

export async function openLrCreateTrip(page: Page): Promise<void> {
    // Prefer the Bilty show / register row action — never the sidebar filter link
    // "OwnFleet — Start Trip" which only opens the filtered register.
    const manageExpenses = page
        .locator('main')
        .getByRole('link', { name: /^Manage Expenses$/i });
    const startTrip = page
        .locator('main')
        .getByRole('link', { name: /Start Trip|Create Trip/i });
    if ((await manageExpenses.count()) > 0) {
        await manageExpenses.first().click();
    } else {
        await expect(startTrip.first()).toBeVisible({ timeout: 15_000 });
        await startTrip.first().click();
    }
    await expect(page).toHaveURL(
        /\/(create-trip|trips\/[0-9a-f-]+(\/(expenses|multi-point))?)/,
        { timeout: 20_000 },
    );
    if (/\/(expenses|multi-point)/.test(page.url())) {
        return;
    }
    await expect(
        page.getByRole('heading', { name: 'Create OwnFleet Trip' }),
    ).toBeVisible();
}

export async function submitTripCreateFromLr(page: Page): Promise<void> {
    if (/\/expenses/.test(page.url())) {
        return;
    }
    await expect(page.locator('#vehicle_display')).toHaveAttribute('readonly');
    await expect(page.locator('select#vehicle_id')).toHaveCount(0);
    await page
        .getByRole('button', { name: 'Create Trip', exact: true })
        .click();
    await confirmFormDialog(page);
    await expect(page).toHaveURL(/\/trips\/[0-9a-f-]+(\/expenses)?$/, {
        timeout: 30_000,
    });
    await expect(
        page.getByRole('heading', { name: /Manage Expenses|Trip/i }).first(),
    ).toBeVisible();
}

async function ensureTripShowWorkspace(page: Page): Promise<void> {
    if (/\/trips\/[0-9a-f-]+\/expenses/.test(page.url())) {
        await page.getByRole('link', { name: /Trip workspace/i }).click();
        await expect(page).toHaveURL(/\/trips\/[0-9a-f-]+$/);
    }
}

export async function reconcileTripMovement(
    page: Page,
    options: { freight: string; weight: string },
): Promise<void> {
    await ensureTripShowWorkspace(page);
    const movementTab = page.getByRole('tab', { name: 'Movement' });
    if ((await movementTab.count()) > 0) {
        await movementTab.click();
    }

    await selectOptionAt(page, '#pickup_station_id', 0);
    await page
        .locator('form[action*="/pickups"] input[name="goods_description"]')
        .fill('E2E pickup');
    await page
        .locator('form[action*="/pickups"] input[name="weight"]')
        .fill(options.weight);
    await page
        .locator('form[action*="/pickups"] input[name="pickup_date"]')
        .fill(todayIsoDate());
    await page
        .locator('form[action*="/pickups"]')
        .getByRole('button', { name: 'Add pickup' })
        .click();
    await confirmOwnFleetDialog(page, 'Add Pickup');
    await expect(page.getByText('E2E pickup')).toBeVisible({ timeout: 15_000 });

    await selectOptionAt(page, '#drop_station_id', 1);
    await page
        .locator('form[action*="/drops"]')
        .getByRole('button', { name: 'Add drop' })
        .click();
    await confirmOwnFleetDialog(page, 'Add Drop');
    await expect(page.locator('form[action*="/drops"]')).toBeVisible();

    await page
        .locator('form[action*="/allocations"] select[name="trip_pickup_id"]')
        .selectOption({ index: 1 });
    await page
        .locator('form[action*="/allocations"] select[name="trip_drop_id"]')
        .selectOption({ index: 1 });
    await page
        .locator('form[action*="/allocations"] input[name="allocation_weight"]')
        .fill(options.weight);
    await page
        .locator('form[action*="/allocations"] input[name="freight"]')
        .fill(options.freight);
    await page
        .locator('form[action*="/allocations"]')
        .getByRole('button', { name: 'Save allocation' })
        .click();
    await confirmOwnFleetDialog(page, /^(Save|Update) Allocation$/);
}

export async function dispatchAndCompleteTrip(
    page: Page,
    startingOdometer: string,
    endingOdometer: string,
): Promise<void> {
    await ensureTripShowWorkspace(page);
    const activityTab = page.getByRole('tab', { name: 'Activity' });
    if ((await activityTab.count()) > 0) {
        await activityTab.click();
    }
    await page.getByRole('button', { name: 'Dispatch trip' }).click();
    await page.locator('#trip-movement-odometer').fill(startingOdometer);
    await confirmOwnFleetDialog(page, 'Confirm Dispatch');
    await expect(
        page.getByRole('button', { name: 'Complete trip' }),
    ).toBeVisible({ timeout: 20_000 });

    await page.getByRole('button', { name: 'Complete trip' }).click();
    await page.locator('#trip-movement-odometer').fill(endingOdometer);
    await confirmOwnFleetDialog(page, 'Confirm Delivery');
    await expect(
        page
            .locator('[data-status="completed"]')
            .or(page.getByText('Completed'))
            .first(),
    ).toBeVisible({ timeout: 20_000 });
}

const e2eTinyPng = {
    name: 'e2e-trip-doc.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'base64',
    ),
};

/**
 * Uploads a file through the trip show DocumentDrawer (Documents tab).
 */
export async function uploadTripDocumentViaDrawer(
    page: Page,
    options: { label: string },
): Promise<void> {
    await ensureTripShowWorkspace(page);
    const documentsTab = page.getByRole('tab', { name: 'Documents' });
    if ((await documentsTab.count()) > 0) {
        await documentsTab.click();
    }

    const manageDocs = page.getByRole('button', {
        name: 'Manage trip documents',
    });
    await expect(manageDocs).toBeVisible({ timeout: 15_000 });
    await manageDocs.click();

    const drawer = page.getByRole('dialog', {
        name: 'POD & Supporting Documents',
    });
    await expect(drawer).toBeVisible({ timeout: 15_000 });

    await drawer
        .locator('#drawer-document-type')
        .selectOption({ label: 'Supporting Document' });
    await drawer.locator('#drawer-file').setInputFiles(e2eTinyPng);
    await drawer.locator('#drawer-label').fill(options.label);
    await drawer
        .locator('form:has(#drawer-file) button[type="submit"]')
        .click();

    await expect(drawer.getByText(options.label).first()).toBeVisible({
        timeout: 30_000,
    });

    await page.keyboard.press('Escape');
    await expect(drawer).toBeHidden({ timeout: 10_000 });

    const documentsPanel = page.getByRole('tabpanel').filter({
        has: page.getByRole('button', { name: 'Manage trip documents' }),
    });
    await expect(documentsPanel.getByText(options.label).first()).toBeVisible({
        timeout: 15_000,
    });
}

export async function addDieselExpense(page: Page): Promise<void> {
    if (!/\/expenses/.test(page.url())) {
        const expensesLink = page.getByRole('link', {
            name: /Manage expenses|Open expenses workspace/i,
        });
        if ((await expensesLink.count()) > 0) {
            await expensesLink.first().click();
            await expect(page).toHaveURL(/\/expenses/);
        }
    }
    const expensesTab = page.getByRole('tab', { name: 'Expenses' });
    if ((await expensesTab.count()) > 0) {
        await expensesTab.click();
    }
    const expenseForm = page.locator('form[action*="/expenses"]').first();
    await selectOptionAt(
        page,
        'form[action*="/expenses"] select[name="expense_category_id"]',
        0,
    );
    await expenseForm
        .locator('input[name="expense_date"]')
        .fill(todayIsoDate());
    await expenseForm.locator('input[name="is_diesel"]').check();
    await expenseForm.locator('input[name="diesel_litres"]').fill('40');
    await expenseForm.locator('input[name="diesel_rate_per_litre"]').fill('95');
    await expenseForm.locator('input[name="diesel_odometer"]').fill('8800');
    await expenseForm
        .getByRole('button', { name: /Save expense|Add expense/i })
        .click();
    await confirmOwnFleetDialog(page, 'Record Diesel Expense');
    await expect(page.getByText(/40(?:\.000)?|Diesel/i).first()).toBeVisible({
        timeout: 15_000,
    });
}

async function readSelectedBillingCustomerLabel(page: Page): Promise<string> {
    const customerSelect = page.locator('#billing_customer_party_id');
    const selectedValue = await customerSelect.inputValue();
    if (!selectedValue) {
        return '(none)';
    }
    const label =
        (await customerSelect
            .locator(`option[value="${selectedValue}"]`)
            .textContent()) ?? '';
    return label.trim() || selectedValue;
}

async function readVisibleFtlBiltyNumbers(page: Page): Promise<string[]> {
    const rows = page.getByTestId('ftl-bilty-row');
    const count = await rows.count();
    const numbers: string[] = [];
    for (let i = 0; i < count; i += 1) {
        const fromAttr = await rows.nth(i).getAttribute('data-bilty-number');
        if (fromAttr) {
            numbers.push(fromAttr);
            continue;
        }
        const text = (await rows.nth(i).textContent()) ?? '';
        const match = text.match(/\b(\d{1,8})\b/);
        if (match?.[1]) {
            numbers.push(match[1]);
        }
    }
    return numbers;
}

function billingCustomerIdForOwnFleetLr(lrNumber: string): string | null {
    try {
        const raw = execSync(
            `php artisan tinker --execute '${[
                '$company = App\\Models\\Company::query()->where("name", "Demo Logistics Alpha")->first();',
                `$lr = App\\Models\\LorryReceipt::query()->where("company_id", $company?->id)->where("workflow_context", "own_fleet")->where("lr_number", ${JSON.stringify(lrNumber)})->whereNull("deleted_at")->latest()->first();`,
                'echo $lr?->billing_customer_party_id ?? "";',
            ].join(' ')}'`,
            {
                cwd: process.cwd(),
                encoding: 'utf8',
                timeout: 60_000,
                env: e2eArtisanEnv(),
            },
        ).trim();
        const match = raw.match(
            /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i,
        );

        return match?.[0] ?? null;
    } catch {
        return null;
    }
}

async function selectFtlBiltyForInvoice(
    page: Page,
    lrNumber: string,
    goodsDescription?: string,
): Promise<void> {
    const biltyRow = page.locator(
        `[data-testid="ftl-bilty-row"][data-bilty-number="${lrNumber}"]`,
    );
    const legGroup = page.locator(
        `[data-testid="ftl-leg-bilty"][data-bilty-number="${lrNumber}"]`,
    );
    const customerSelect = page.locator('#billing_customer_party_id');
    await expect(
        page.locator('#billing_customer_party_id-trigger'),
    ).toBeVisible({ timeout: 20_000 });
    const preferredCustomerId = billingCustomerIdForOwnFleetLr(lrNumber);
    const customerIds = await customerSelect
        .locator('option[value]:not([value=""])')
        .evaluateAll((options) =>
            options.map((option) => (option as HTMLOptionElement).value),
        );
    const orderedCustomerIds = preferredCustomerId
        ? [
              preferredCustomerId,
              ...customerIds.filter((id) => id !== preferredCustomerId),
          ]
        : customerIds;
    let found = false;
    let lastCustomerLabel = '(none)';
    let lastVisibleBilties: string[] = [];

    for (const customerId of orderedCustomerIds) {
        await page.goto(`/invoices/ftl/create?customer_id=${customerId}`);
        await expect(page.getByTestId('ftl-customer-card')).toBeVisible({
            timeout: 15_000,
        });
        lastCustomerLabel = await readSelectedBillingCustomerLabel(page);
        lastVisibleBilties = await readVisibleFtlBiltyNumbers(page);
        const lrVisible = await biltyRow
            .waitFor({ state: 'visible', timeout: 2_000 })
            .then(() => true)
            .catch(() => false);
        if (lrVisible) {
            found = true;
            break;
        }
        const legVisible = await legGroup
            .waitFor({ state: 'visible', timeout: 1_500 })
            .then(() => true)
            .catch(() => false);
        if (legVisible) {
            await legGroup.getByRole('checkbox').check();
            return;
        }
        if (goodsDescription) {
            const byGoods = page
                .getByTestId('ftl-bilty-row')
                .filter({ hasText: goodsDescription })
                .first();
            const goodsVisible = await byGoods
                .waitFor({ state: 'visible', timeout: 1_500 })
                .then(() => true)
                .catch(() => false);
            if (goodsVisible) {
                await byGoods.getByRole('checkbox').check();
                return;
            }
        }
    }

    if (!found) {
        throw new Error(
            `Bilty ${lrNumber} missing from unified FTL invoice eligible list. ` +
                `Last selected billing customer: ${lastCustomerLabel}. ` +
                `Visible eligible bilty numbers: ${
                    lastVisibleBilties.length > 0
                        ? lastVisibleBilties.join(', ')
                        : '(none)'
                }.`,
        );
    }

    await biltyRow.getByRole('checkbox').check();
}

export async function createTripInvoiceForLr(
    page: Page,
    lrNumber: string,
    goodsDescription?: string,
): Promise<string> {
    await page.goto('/invoices/ftl/create');
    await expect(
        page.getByRole('heading', { name: 'Create Invoice', level: 1 }),
    ).toBeVisible({ timeout: 20_000 });

    await selectFtlBiltyForInvoice(page, lrNumber, goodsDescription);

    await page
        .getByTestId('ftl-invoice-preview-loading')
        .waitFor({ state: 'hidden', timeout: 20_000 })
        .catch(() => undefined);
    const review = page.getByTestId('ftl-review-invoice');
    await expect(review).toBeEnabled({ timeout: 20_000 });
    await review.click();

    const dialog = page.getByTestId('confirmation-dialog');
    await expect(dialog).toBeVisible({ timeout: 15_000 });
    await expect(dialog.getByTestId('ftl-invoice-confirmation')).toBeVisible();
    await dialog
        .getByRole('button', { name: 'Confirm & Create Invoice' })
        .click();

    await expect(page).toHaveURL(/\/broker\/invoices\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });
    const heading = page.getByRole('heading', { name: /Invoice/i }).first();
    await expect(heading).toBeVisible({ timeout: 20_000 });
    const title = (await heading.textContent()) ?? '';
    const match = title.match(/Invoice\s+(\S+)/i);
    return match?.[1] ?? title.replace(/^Invoice\s*/i, '').trim();
}

async function openBrokerInvoicePayments(page: Page): Promise<void> {
    await page.getByRole('tab', { name: 'Payments' }).click();
    await expect(page.locator('#broker-invoice-payment-form')).toBeVisible({
        timeout: 15_000,
    });
}

async function submitBrokerInvoicePayment(page: Page): Promise<void> {
    await page
        .locator('#broker-invoice-payment-form')
        .getByRole('button', { name: 'Receive Payment' })
        .click();
    const dialog = page.getByTestId('confirmation-dialog');
    await expect(dialog).toBeVisible({ timeout: 10_000 });
    await dialog.getByTestId('confirmation-confirm').click();
    await expect(dialog).toBeHidden({ timeout: 30_000 });
}

export async function recordTripInvoicePayments(
    page: Page,
    partialAmount: string,
): Promise<void> {
    await openBrokerInvoicePayments(page);
    await page.locator('#amount_received').fill(partialAmount);
    await page.locator('#tds_amount').fill('0');
    await submitBrokerInvoicePayment(page);
    const formattedAmount = Number(partialAmount).toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    await expect(
        page.getByRole('tabpanel').getByText(formattedAmount).first(),
    ).toBeVisible({
        timeout: 15_000,
    });

    await page.getByRole('button', { name: 'Fill Net' }).click();
    await submitBrokerInvoicePayment(page);

    await expect(page.getByText(/\bpaid\b/i).first()).toBeVisible({
        timeout: 30_000,
    });
}
