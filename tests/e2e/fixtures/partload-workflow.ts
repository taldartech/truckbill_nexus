import { expect, type Page } from '@playwright/test';
import { demoCredentials, loginAs } from './auth';
import { enterDemoAlphaBranch } from './demo-workspace';

export type PartloadLrContext = {
    goodsDescription: string;
    lrNumber: string | null;
    lrPath: string;
};

function todayIsoDate(): string {
    return new Date().toISOString().slice(0, 10);
}

async function confirmFormDialog(page: Page): Promise<void> {
    const confirm = page
        .getByTestId('confirmation-dialog')
        .getByTestId('confirmation-confirm');
    const visible = await confirm
        .waitFor({ state: 'visible', timeout: 5_000 })
        .then(() => true)
        .catch(() => false);
    if (!visible) {
        return;
    }
    await confirm.click();
}

export async function selectOptionAt(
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

export async function selectOptionByLabel(
    page: Page,
    selector: string,
    label: RegExp | string,
): Promise<void> {
    const trigger = page.locator(`${selector}-trigger`);
    if ((await trigger.count()) > 0) {
        await trigger.click();
        const option = page
            .getByRole('listbox')
            .getByRole('option', { name: label })
            .first();
        await expect(option).toBeVisible({ timeout: 10_000 });
        await option.click();

        return;
    }

    await page.locator(selector).selectOption({ label });
}

export async function loginAndEnterPartloadBranch(page: Page): Promise<void> {
    const { email, password } = demoCredentials();
    await loginAs(page, email, password);
    await enterDemoAlphaBranch(page);
}

export async function fillPartloadBiltyForm(
    page: Page,
    goodsDescription: string,
): Promise<void> {
    await page.goto('/partload/bilties/create');
    await expect(
        page.getByRole('heading', { name: /Add Partload Bilty/i }),
    ).toBeVisible({
        timeout: 20_000,
    });

    const date = page.locator('#lr_date');
    if ((await date.count()) > 0) {
        await date.fill(todayIsoDate());
    }

    // TBB derives Billing Customer from Consignor — Customer role is not required.
    if ((await page.locator('#consignor_party_id').count()) > 0) {
        await selectOptionByLabel(
            page,
            '#consignor_party_id',
            /Alpha Customer Consignor/i,
        ).catch(async () => {
            await selectOptionAt(page, '#consignor_party_id', 0);
        });
    }
    if ((await page.locator('#consignee_party_id').count()) > 0) {
        await selectOptionAt(page, '#consignee_party_id', 0);
    }

    // TBB keeps freight billable after delivery (To Pay settles at DR).
    const paymentTerm = page.locator('#freight_payment_term');
    if ((await paymentTerm.count()) > 0) {
        await paymentTerm.selectOption('tbb').catch(async () => {
            await paymentTerm.selectOption({ label: /To Be Billed|TBB/i });
        });
    }

    if ((await page.locator('#from_station_id').count()) > 0) {
        await selectOptionAt(page, '#from_station_id', 0);
    }
    if ((await page.locator('#to_station_id').count()) > 0) {
        await selectOptionAt(page, '#to_station_id', 1).catch(async () => {
            await selectOptionAt(page, '#to_station_id', 0);
        });
    }

    await selectOptionAt(page, 'select[name="goods[0][goods_type_id]"]', 0);
    await selectOptionAt(page, 'select[name="goods[0][package_type_id]"]', 0);
    await page
        .locator('input[name="goods[0][goods_description]"]')
        .fill(goodsDescription);
    await page
        .locator('input[name="goods[0][package_count]"]')
        .locator('visible=true')
        .fill('5');
    // Partload weights are KG (Broker/OwnFleet remain MT).
    await page.getByLabel('Actual weight KG row 1').fill('1000');
    await page.getByLabel('Charged weight KG row 1').fill('1000');
    await page
        .locator('select[name="goods[0][freight_rate_type]"]')
        .selectOption('fixed_amount')
        .catch(async () => {
            await page
                .locator('select[name="goods[0][freight_rate_type]"]')
                .selectOption({ label: /Fixed/i });
        });
    await page
        .locator('input[name="goods[0][freight_rate]"]')
        .locator('visible=true')
        .fill('1500');
}

export async function createPartloadLrViaUi(
    page: Page,
    goodsDescription: string,
): Promise<PartloadLrContext> {
    await fillPartloadBiltyForm(page, goodsDescription);
    await page.getByRole('button', { name: /Review & Save Bilty/i }).click();
    const dialog = page.getByTestId('confirmation-dialog');
    await expect(dialog).toBeVisible({ timeout: 10_000 });
    await dialog.getByRole('button', { name: 'Confirm & Create' }).click();

    return readCreatedPartloadLr(page, goodsDescription);
}

/** Waits for the post-create redirect and reads the Bilty number from the show page. */
export async function readCreatedPartloadLr(
    page: Page,
    goodsDescription: string,
): Promise<PartloadLrContext> {
    await expect(page).toHaveURL(/\/partload\/bilties\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });
    await expect(page.getByText(/Partload/i).first()).toBeVisible({
        timeout: 15_000,
    });
    const lrPath = page.url();
    const lrId = lrPath.split('/').pop() ?? '';
    const titleMatch = (await page.title()).match(
        /Partload Bilty\s+([^\s|–-]+)/i,
    );
    const bodyMatch = await page
        .getByText(/Partload Bilty\s+[^\s]+/i)
        .first()
        .textContent()
        .catch(() => null);
    const lrNumber =
        titleMatch?.[1] ??
        bodyMatch?.replace(/Partload Bilty\s+/i, '').trim() ??
        (lrId || null);

    return { goodsDescription, lrNumber, lrPath };
}

async function dismissAddAnotherLinePrompt(
    page: Page,
    addAnother: boolean,
): Promise<void> {
    const dialog = page
        .getByTestId('confirmation-dialog')
        .filter({ hasText: /Add another line/i });
    const visible = await dialog
        .waitFor({ state: 'visible', timeout: 2_000 })
        .then(() => true)
        .catch(() => false);
    if (!visible) {
        return;
    }

    if (addAnother) {
        await dialog.getByRole('button', { name: /^Add Line$/i }).click();
    } else {
        await dialog.getByRole('button', { name: /^No$/i }).click();
    }
    await expect(dialog).toBeHidden({ timeout: 5_000 });
}

async function selectChallanGrByNumber(
    page: Page,
    lrNumber: string,
    addAnother: boolean,
): Promise<void> {
    const trigger = page
        .locator('button[id^="gr_"][id$="-trigger"]')
        .filter({ hasText: /Search GR/i })
        .first();
    await expect(trigger).toBeVisible({ timeout: 20_000 });
    await trigger.click();

    const escaped = lrNumber.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const option = page
        .getByRole('listbox')
        .getByRole('option', { name: new RegExp(escaped, 'i') })
        .first();
    await expect(option).toBeVisible({ timeout: 15_000 });
    await option.click();
    await dismissAddAnotherLinePrompt(page, addAnother);
}

export async function fillPartloadChallanForm(
    page: Page,
    lrNumbers: string[],
): Promise<void> {
    // Line-based Loaded Items UI: stations first (reloads eligible pool), then
    // Select All / per-GR combobox — not the legacy eligible-row checkboxes.
    await page.goto('/partload/challans/create');
    await expect(page.getByText(/Create Challan/i).first()).toBeVisible({
        timeout: 20_000,
    });

    const date = page.locator('#challan_date');
    if ((await date.count()) > 0) {
        await date.fill(todayIsoDate());
    }

    if ((await page.locator('#from_station_id').count()) > 0) {
        await selectOptionAt(page, '#from_station_id', 0);
    }
    if ((await page.locator('#to_station_id').count()) > 0) {
        await selectOptionAt(page, '#to_station_id', 1).catch(async () => {
            await selectOptionAt(page, '#to_station_id', 0);
        });
    }

    const selectAll = page.getByRole('button', { name: /^Select All$/i });
    await expect(selectAll).toBeVisible({ timeout: 20_000 });
    await expect(selectAll).toBeEnabled({ timeout: 20_000 });

    if ((await page.locator('#vehicle_id').count()) > 0) {
        await selectOptionAt(page, '#vehicle_id', 0);
    }
    if ((await page.locator('#driver_party_id').count()) > 0) {
        await selectOptionAt(page, '#driver_party_id', 0);
    }

    const wanted = lrNumbers.filter((value) => value.trim() !== '');
    if (wanted.length > 0) {
        for (let index = 0; index < wanted.length; index++) {
            await selectChallanGrByNumber(
                page,
                wanted[index]!,
                index < wanted.length - 1,
            );
        }
    } else {
        await selectAll.click();
    }

    await expect(
        page.locator('table tbody tr').filter({ hasText: /\S/ }).first(),
    ).toBeVisible({ timeout: 10_000 });
    await expect(
        page.locator('input[name="lorry_receipt_ids[]"]').first(),
    ).toBeAttached({ timeout: 10_000 });

    const truckFreight = page.locator(
        '#truck_freight, input[name="truck_freight"]',
    );
    if ((await truckFreight.count()) > 0) {
        await truckFreight.first().fill('2500');
    }
}

export async function createAndDispatchPartloadChallan(
    page: Page,
    lrNumbers: string[],
): Promise<string> {
    await fillPartloadChallanForm(page, lrNumbers);

    await page.getByRole('button', { name: /Review & Save Challan/i }).click();
    await confirmFormDialog(page);

    await expect(page).toHaveURL(/\/partload\/challans\/(?!create$)[^/]+$/, {
        timeout: 30_000,
    });
    const challanPath = page.url();
    const heading = page.getByRole('heading', { name: /^Challan /i }).first();
    const challanNumber = ((await heading.textContent()) ?? '')
        .replace(/^Challan\s+/i, '')
        .trim();

    await page.goto('/partload/main-challans/create');
    await expect(page.getByText(/Create Main Challan/i).first()).toBeVisible({
        timeout: 20_000,
    });
    await selectOptionAt(page, '#from_station_id', 0);
    await selectOptionAt(page, '#to_station_id', 1).catch(async () => {
        await selectOptionAt(page, '#to_station_id', 0);
    });
    await selectOptionAt(page, '#vehicle_id', 0);
    await selectOptionAt(page, '#driver_party_id', 0);

    const addChallanTrigger = page.locator('#add_partload_challan-trigger');
    await expect(addChallanTrigger).toBeVisible({ timeout: 20_000 });
    await expect(addChallanTrigger).toBeEnabled({ timeout: 20_000 });
    await addChallanTrigger.click();
    const escapedChallan = challanNumber.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const challanOption = page
        .getByRole('listbox')
        .getByRole('option', { name: new RegExp(escapedChallan, 'i') })
        .first();
    await expect(challanOption).toBeVisible({ timeout: 15_000 });
    await challanOption.click();
    await expect(
        page.locator('table tbody tr').filter({ hasText: challanNumber }),
    ).toBeVisible({ timeout: 10_000 });

    const mainFreight = page.locator('#truck_freight');
    if ((await mainFreight.count()) > 0) {
        await mainFreight.fill('2500');
    }
    await page
        .getByRole('button', { name: /Review & Save Main Challan/i })
        .click();
    await confirmFormDialog(page);
    await expect(page).toHaveURL(
        /\/partload\/main-challans\/(?!create$)[^/]+$/,
        {
            timeout: 30_000,
        },
    );

    return challanPath;
}

export type ExternalInwardContext = {
    challanNumber: string;
    deliveryGrNumber: string;
    inwardPath: string;
};

/**
 * Create an independent Inward Register with a typed external challan reference
 * and one Delivery GR (line To Station = register To Station). No outgoing
 * TruckBill Challan is required or linked.
 */
export async function createExternalInwardRegister(
    page: Page,
): Promise<ExternalInwardContext> {
    await page.goto('/partload/inwards/create');
    await page.waitForLoadState('domcontentloaded');

    const main = page.locator('main');

    await expect(page).toHaveURL(/\/partload\/inwards\/create/, {
        timeout: 20_000,
    });
    await expect(
        main.getByRole('heading', { name: /Create Inward Register/i }),
    ).toBeVisible({ timeout: 15_000 });

    const challanNumber = `EXT-${Date.now().toString().slice(-8)}`;
    const deliveryGrNumber = `GR-D-${Date.now().toString().slice(-6)}`;

    await main.locator('#challan_number').fill(challanNumber);
    await selectOptionAt(page, '#from_station_id', 0);
    await selectOptionAt(page, '#to_station_id', 1).catch(async () => {
        await selectOptionAt(page, '#to_station_id', 0);
    });
    await selectOptionAt(page, '#vehicle_id', 0);
    await selectOptionAt(page, '#driver_party_id', 0);

    // Line To Station matches register To Station → Delivery disposition.
    await main.locator('#entry_gr_number').fill(deliveryGrNumber);
    await selectOptionAt(page, '#entry_from_station_id', 0);
    await selectOptionAt(page, '#entry_to_station_id', 1).catch(async () => {
        await selectOptionAt(page, '#entry_to_station_id', 0);
    });
    await selectOptionByLabel(
        page,
        '#entry_consignor_party_id',
        /Alpha Consignor Mills/i,
    ).catch(async () => {
        await selectOptionAt(page, '#entry_consignor_party_id', 0);
    });
    await selectOptionByLabel(
        page,
        '#entry_consignee_party_id',
        /Alpha Consignee Depot/i,
    ).catch(async () => {
        await selectOptionAt(page, '#entry_consignee_party_id', 0);
    });
    await selectOptionAt(page, '#entry_goods_type_id', 0);
    await main.locator('#entry_packages').fill('5');
    await main.locator('#entry_weight_kg').fill('100');
    await main.locator('#entry_freight').fill('500');
    await selectOptionByLabel(
        page,
        '#entry_agent_party_id',
        /Alpha Heavy Fleet Transporter/i,
    ).catch(async () => {
        await selectOptionAt(page, '#entry_agent_party_id', 0);
    });
    await main.getByRole('button', { name: /Add to List/i }).click();
    await expect(main.getByText(deliveryGrNumber, { exact: true })).toBeVisible(
        { timeout: 10_000 },
    );

    await main.getByRole('button', { name: /^Save$/i }).click();
    await expect(
        page.getByRole('button', { name: /Confirm Inward/i }),
    ).toBeVisible({ timeout: 15_000 });
    await confirmFormDialog(page);

    await expect(page).toHaveURL(/\/partload\/inwards\/(?!create)[^/]+$/, {
        timeout: 30_000,
    });

    return {
        challanNumber,
        deliveryGrNumber,
        inwardPath: page.url(),
    };
}

export async function createDeliveryReceiptFromPending(
    page: Page,
    lrIdentifier: string | null,
): Promise<void> {
    await page.goto('/partload/pending-delivery');
    await expect(page.getByText(/Pending Delivery/i).first()).toBeVisible({
        timeout: 20_000,
    });

    // Exact "Create DR" only — do not match toolbar "Create Delivery Receipt".
    const createDrControl = (scope: Page | ReturnType<Page['locator']>) =>
        scope
            .getByRole('link', { name: /^Create DR$/i })
            .or(scope.getByRole('button', { name: /^Create DR$/i }));

    const uuidMatch = lrIdentifier?.match(
        /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i,
    );
    const lrUuid = uuidMatch?.[0] ?? null;
    const isUuid =
        lrIdentifier !== null &&
        /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(
            lrIdentifier,
        );

    // Pending Delivery may omit GR text (Bilty column shows —); prefer a matching
    // row when the identifier is visible, otherwise open the newest Create DR.
    let opened = false;
    if (lrUuid) {
        const row = page
            .locator('table tbody tr')
            .filter({
                has: page.locator(
                    `a[href*="lorry_receipt_id=${lrUuid}"], a[href*="${lrUuid}"]`,
                ),
            })
            .first();
        if (
            await row
                .waitFor({ state: 'visible', timeout: 3_000 })
                .then(() => true)
                .catch(() => false)
        ) {
            await createDrControl(row).first().click();
            opened = true;
        }
    } else if (lrIdentifier && !isUuid) {
        const row = page
            .locator('table tbody tr')
            .filter({ hasText: lrIdentifier })
            .first();
        if (
            await row
                .waitFor({ state: 'visible', timeout: 3_000 })
                .then(() => true)
                .catch(() => false)
        ) {
            await createDrControl(row).first().click();
            opened = true;
        }
    }

    if (!opened) {
        const fallback = createDrControl(page).last();
        await expect(fallback).toBeVisible({ timeout: 20_000 });
        await fallback.click();
    }

    await expect(page.getByText(/Delivery Receipt/i).first()).toBeVisible({
        timeout: 20_000,
    });

    await expect(
        page.getByRole('heading', { name: /Create Delivery Receipt/i }),
    ).toBeVisible({ timeout: 20_000 });

    // Prefill from pending Create DR; otherwise pick the first eligible GR source.
    const grTrigger = page.locator(
        '#gr_source-trigger, #lorry_receipt_id-trigger',
    );
    if ((await grTrigger.count()) > 0) {
        const grLabel = (await grTrigger.first().textContent()) ?? '';
        if (/Select GR/i.test(grLabel)) {
            await grTrigger.first().click();
            const option = page
                .getByRole('listbox')
                .getByRole('option')
                .first();
            await expect(option).toBeVisible({ timeout: 10_000 });
            await option.click();
        }
    }

    const mode = page.locator('#payment_mode, select[name="payment_mode"]');
    if ((await mode.count()) > 0) {
        await mode
            .first()
            .selectOption({ label: /Due/i })
            .catch(async () => {
                await mode
                    .first()
                    .selectOption({ label: /Cash/i })
                    .catch(async () => {
                        await mode.first().selectOption('cash');
                    });
            });
    }

    if ((await page.locator('#payment_due_from_party_id').count()) > 0) {
        await selectOptionAt(page, '#payment_due_from_party_id', 0);
    }

    if ((await page.locator('#bank_cash_account_id').count()) > 0) {
        await selectOptionAt(page, '#bank_cash_account_id', 0).catch(
            () => undefined,
        );
    }

    const save = page.getByRole('button', { name: /^(Save|Review Delivery)/i });
    await expect(save).toBeVisible({ timeout: 10_000 });
    await save.click();
    await confirmFormDialog(page);
    await expect(page).toHaveURL(/\/partload\/delivery-receipts\/[0-9a-f-]+/, {
        timeout: 30_000,
    });
}

async function selectFtlPartloadBilties(
    page: Page,
    lrNumbers: string[],
): Promise<void> {
    const customerSelect = page.locator('#billing_customer_party_id');
    await expect(customerSelect).toBeVisible({ timeout: 20_000 });
    const customerOptions = customerSelect.locator(
        'option[value]:not([value=""])',
    );
    const customerCount = await customerOptions.count();
    let matchedCustomer = false;

    for (let i = 0; i < customerCount; i++) {
        await selectOptionAt(page, '#billing_customer_party_id', i);
        let visibleCount = 0;
        for (const lrNumber of lrNumbers) {
            const row = page.locator(
                `[data-testid="ftl-bilty-row"][data-bilty-number="${lrNumber}"]`,
            );
            if (
                await row
                    .waitFor({ state: 'visible', timeout: 1_500 })
                    .then(() => true)
                    .catch(() => false)
            ) {
                visibleCount++;
            }
        }
        if (visibleCount > 0) {
            matchedCustomer = true;
            break;
        }
    }

    if (!matchedCustomer) {
        throw new Error(
            `Partload bilties ${lrNumbers.join(', ')} missing from FTL eligible list.`,
        );
    }

    for (const lrNumber of lrNumbers) {
        const checkbox = page.getByRole('checkbox', {
            name: `Select Bilty ${lrNumber}`,
            exact: true,
        });
        const exactVisible = await checkbox
            .waitFor({ state: 'visible', timeout: 5_000 })
            .then(() => true)
            .catch(() => false);
        if (exactVisible) {
            await checkbox.check();
            continue;
        }

        const fallback = page.getByTestId('ftl-bilty-row').first();
        await expect(fallback).toBeVisible({ timeout: 20_000 });
        await fallback.getByRole('checkbox').check();
    }
}

/**
 * Issues a Partload customer invoice for the given bilty numbers via unified FTL create.
 */
export async function createPartloadInvoiceForLrs(
    page: Page,
    lrNumbers: string[],
): Promise<string> {
    await page.goto('/invoices/ftl/create');
    await expect(
        page.getByRole('heading', { name: 'Create Invoice', level: 1 }),
    ).toBeVisible({ timeout: 20_000 });

    await selectFtlPartloadBilties(page, lrNumbers);

    await expect(page.getByTestId('ftl-review-invoice')).toBeEnabled({
        timeout: 30_000,
    });
    await page.getByTestId('ftl-review-invoice').click();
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
    const title = (await heading.innerText()).trim();
    return title.replace(/^Invoice\s*/i, '').trim();
}

function parseInrAmount(label: string): number {
    const normalized = label.replace(/,/g, '').replace(/[^\d.-]/g, '');
    return Number(normalized);
}

/**
 * Records a partial receipt then clears remaining balance to zero outstanding.
 */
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
    const confirmError = dialog.getByTestId('confirmation-error');
    await expect
        .poll(
            async () => {
                if (await dialog.isHidden()) {
                    return 'hidden';
                }
                if (
                    (await confirmError.count()) > 0 &&
                    (await confirmError.isVisible())
                ) {
                    const message = (await confirmError.innerText()).trim();
                    throw new Error(
                        `Payment confirmation failed: ${message || 'unknown validation error'}`,
                    );
                }
                return 'pending';
            },
            { timeout: 30_000 },
        )
        .toBe('hidden');
}

export async function recordPartloadInvoicePayments(
    page: Page,
    partialAmount: string,
): Promise<void> {
    await openBrokerInvoicePayments(page);
    const amount = page.locator('#amount_received');
    await expect(amount).toBeVisible({ timeout: 15_000 });
    await amount.click();
    await amount.fill(partialAmount);
    const tds = page.locator('#tds_amount');
    if ((await tds.count()) > 0) {
        await tds.fill('0');
    }
    const deduction = page.locator('#deduction_amount');
    if ((await deduction.count()) > 0) {
        await deduction.fill('0');
    }
    const deductionReason = page.locator('#deduction_reason');
    if ((await deductionReason.count()) > 0) {
        await deductionReason.fill('');
    }
    await selectOptionAt(page, '#bank_cash_account_id', 0);
    await submitBrokerInvoicePayment(page);

    const remainingLabel = page
        .locator('#broker-invoice-payment-form')
        .getByText(/Remaining Balance:/i);
    await expect(remainingLabel).toBeVisible({ timeout: 15_000 });
    const remainingText =
        (await remainingLabel.innerText()).replace(
            /.*Remaining Balance:\s*/i,
            '',
        ) ?? '';
    const remaining = parseInrAmount(remainingText);
    expect(remaining).toBeGreaterThan(0);

    await page.getByRole('button', { name: 'Fill Net' }).click();
    const deductionAfterFill = page.locator('#deduction_amount');
    if ((await deductionAfterFill.count()) > 0) {
        await deductionAfterFill.fill('0');
    }
    const deductionReasonAfterFill = page.locator('#deduction_reason');
    if ((await deductionReasonAfterFill.count()) > 0) {
        await deductionReasonAfterFill.fill('');
    }
    await submitBrokerInvoicePayment(page);

    await expect(page.getByText(/\bpaid\b/i).first()).toBeVisible({
        timeout: 20_000,
    });
}
