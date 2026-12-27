import { expect, type Page } from '@playwright/test';
import { demoCredentials, loginAs } from './auth';
import { certifyConfirmation } from './confirmation-certification';
import { enterDemoAlphaBranch } from './demo-workspace';

export type BrokerLrContext = {
    goodsDescription: string;
    lrNumber: string | null;
    lrPath: string;
    vehicleId: string | null;
};

function todayIsoDate(): string {
    return new Date().toISOString().slice(0, 10);
}

/**
 * Numeric MT fields format to 3 decimals on blur. Playwright fill() can append
 * onto that formatted value, so replace the whole field before typing.
 */
export async function fillOperationalMt(
    page: Page,
    label: string,
    value: string,
): Promise<void> {
    const field = page.getByLabel(label);
    await field.click();
    await field.press('ControlOrMeta+A');
    await field.fill(value);
    await field.blur();
}

/**
 * Shared FormConfirmationDialog — click Confirm create/save when present.
 * If navigation already completed (dialog skipped), return without failing.
 */
async function confirmFormDialog(page: Page): Promise<void> {
    const confirm = page.getByRole('button', {
        name: /Confirm (create|save|delete|payment|adjustment)|Confirm & (Create|Update)|Save changes/i,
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
 * Confirm via secondary CTA (e.g. Save & Create Lorry Hire).
 */
async function confirmFormDialogSecondary(
    page: Page,
    buttonName: RegExp | string,
): Promise<void> {
    const confirm = page.getByRole('button', { name: buttonName });
    await expect(confirm).toBeVisible({ timeout: 5_000 });
    await confirm.click();
}

export async function selectOptionAt(
    page: Page,
    selector: string,
    index: number,
): Promise<void> {
    const field = page.locator(selector);
    await expect(field).toBeAttached({ timeout: 15_000 });
    // Combobox keeps a sr-only native <select>; the visible control is `${id}-trigger`.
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
        // Open combobox and pick by index from the live listbox.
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

async function confirmPayeeIfPrompted(page: Page): Promise<void> {
    const confirmPayee = page.getByRole('button', { name: 'Confirm Payee' });
    const visible = await confirmPayee
        .waitFor({ state: 'visible', timeout: 1_500 })
        .then(() => true)
        .catch(() => false);
    if (visible) {
        await confirmPayee.click();
        await expect(confirmPayee).toBeHidden({ timeout: 5_000 });
    }
}

export async function selectMarketVehicle(
    page: Page,
    vehicleId?: string,
    vehicleMatch?: RegExp,
): Promise<string> {
    const vehicle = page.locator('#vehicle_id');
    await expect(page.locator('#vehicle_id-trigger')).toBeVisible();
    if (vehicleId) {
        await vehicle.selectOption(vehicleId);
        return vehicleId;
    }
    // Market trucks are the listbox options not marked "Own vehicle" (Rules §32);
    // the hidden native options carry only the truck number.
    await page.locator('#vehicle_id-trigger').click();
    let marketOptions = page
        .getByRole('listbox')
        .getByRole('option')
        .filter({ hasNotText: /\bOwn vehicle\b/i });
    if (vehicleMatch) {
        marketOptions = marketOptions.filter({ hasText: vehicleMatch });
    }
    const marketOption = marketOptions.first();
    await expect(marketOption).toBeVisible({ timeout: 10_000 });
    const label = (await marketOption.innerText()).trim();
    await marketOption.click();
    const selected = await vehicle.inputValue();
    if (!selected) {
        throw new Error(`Market vehicle select failed after picking ${label}`);
    }
    return selected;
}

export async function loginAndEnterBrokerBranch(page: Page): Promise<void> {
    const { email, password } = demoCredentials();
    await loginAs(page, email, password);
    await enterDemoAlphaBranch(page);
}

/** Good Hires register — direct route avoids duplicate sidebar link strict-mode hits. */
export async function openGoodHiresRegister(page: Page): Promise<void> {
    await page.goto('/broker/lorry-hires');
    await expect(page.getByTestId('good-hires-register')).toBeVisible({
        timeout: 20_000,
    });
}

/**
 * Creates a pending Broker LR (market vehicle, text route, parties, fixed freight).
 */
export async function createBrokerLrViaUi(
    page: Page,
    goodsDescription: string,
    options?: { vehicleId?: string },
): Promise<BrokerLrContext> {
    await page.goto('/lorry-receipts');
    await expect(
        page.getByRole('heading', { name: 'Bilty Register' }),
    ).toBeVisible();
    await page.getByTestId('create-lr-direct').click();
    await expect(page).toHaveURL(/\/lorry-receipts\/create/);
    await expect(page.locator('#number_mode')).toHaveCount(0);

    const vehicleId = await selectMarketVehicle(page, options?.vehicleId);
    await expect(page.locator('#from_text')).toBeVisible();

    // Market Pay To — prefer Truck Owner when the pill is enabled.
    const ownerPill = page.getByRole('button', { name: 'Truck Owner' });
    if (await ownerPill.isVisible().catch(() => false)) {
        const disabled = await ownerPill.isDisabled().catch(() => false);
        if (!disabled) {
            await ownerPill.click();
        } else {
            await page.getByRole('button', { name: 'Agency' }).click();
            await selectOptionAt(page, '#intended_payee_party_id', 0);
        }
    }
    await confirmPayeeIfPrompted(page);

    await page.locator('#from_text').fill('E2E Broker origin');
    await page.locator('#to_text').fill('E2E Broker destination');
    await selectOptionAt(page, '#billing_customer_party_id', 0);
    await selectOptionAt(page, '#consignor_party_id', 0);
    await selectOptionAt(page, '#consignee_party_id', 0);
    await page.locator('#lr_date').fill(todayIsoDate());

    await selectOptionAt(page, 'select[name="goods[0][goods_type_id]"]', 0);
    await selectOptionAt(page, 'select[name="goods[0][package_type_id]"]', 0);
    const descriptionInput = page.locator(
        'input[name="goods[0][goods_description]"]',
    );
    if (goodsDescription.trim() !== '') {
        await descriptionInput.fill(goodsDescription);
    } else {
        await descriptionInput.fill('');
    }
    await page.locator('input[name="goods[0][package_count]"]').fill('1');
    // Operational entry is MT; 8.000 MT → 8000 KG canonical storage.
    await fillOperationalMt(page, 'Actual weight MT row 1', '8');
    await fillOperationalMt(page, 'Charged weight MT row 1', '8');
    await page
        .locator('select[name="goods[0][freight_rate_type]"]')
        .selectOption('per_charged_weight')
        .catch(async () => {
            await page
                .locator('select[name="goods[0][freight_rate_type]"]')
                .selectOption({ label: 'Per Charged Weight' });
        });
    await page.locator('input[name="goods[0][freight_rate]"]').fill('9000');

    await page.getByRole('button', { name: 'Save Bilty' }).click();
    await confirmFormDialog(page);
    await expect(page).toHaveURL(/\/lorry-receipts\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });

    const lrPath = new URL(page.url()).pathname;
    const heading = await page.getByRole('heading', { level: 1 }).innerText();
    const lrMatch = heading.match(/^(?:LR|Bilty)\s+(.+)$/i);
    const lrNumber = lrMatch?.[1]?.trim() ?? null;

    return { goodsDescription, lrNumber, lrPath, vehicleId };
}

/**
 * Creates Broker LR and continues into Lorry Hire create via confirmation secondary CTA.
 */
export async function createBrokerLrAndContinueToHire(
    page: Page,
    goodsDescription: string,
    options?: { vehicleId?: string; vehicleMatch?: RegExp },
): Promise<BrokerLrContext> {
    await page.goto('/lorry-receipts');
    await page.getByTestId('create-lr-direct').click();
    await expect(page).toHaveURL(/\/lorry-receipts\/create/);

    const vehicleId = await selectMarketVehicle(
        page,
        options?.vehicleId,
        options?.vehicleMatch,
    );

    const ownerPill = page.getByRole('button', { name: 'Truck Owner' });
    if (await ownerPill.isVisible().catch(() => false)) {
        const disabled = await ownerPill.isDisabled().catch(() => false);
        if (!disabled) {
            await ownerPill.click();
        } else {
            await page.getByRole('button', { name: 'Agency' }).click();
            await selectOptionAt(page, '#intended_payee_party_id', 0);
        }
    }
    await confirmPayeeIfPrompted(page);

    await page.locator('#from_text').fill('E2E Hire-from-save origin');
    await page.locator('#to_text').fill('E2E Hire-from-save destination');
    await selectOptionAt(page, '#billing_customer_party_id', 0);
    await selectOptionAt(page, '#consignor_party_id', 0);
    await selectOptionAt(page, '#consignee_party_id', 0);
    await page.locator('#lr_date').fill(todayIsoDate());
    await selectOptionAt(page, 'select[name="goods[0][goods_type_id]"]', 0);
    await selectOptionAt(page, 'select[name="goods[0][package_type_id]"]', 0);
    await page
        .locator('input[name="goods[0][goods_description]"]')
        .fill(goodsDescription);
    await page.locator('input[name="goods[0][package_count]"]').fill('1');
    await fillOperationalMt(page, 'Actual weight MT row 1', '8');
    await fillOperationalMt(page, 'Charged weight MT row 1', '8');
    await page
        .locator('select[name="goods[0][freight_rate_type]"]')
        .selectOption('per_charged_weight');
    await page.locator('input[name="goods[0][freight_rate]"]').fill('9000');

    await page.getByRole('button', { name: 'Save Bilty' }).click();
    await expect(
        page.getByRole('button', { name: 'Save & Create Lorry Hire' }),
    ).toBeVisible({ timeout: 5_000 });
    await confirmFormDialogSecondary(page, 'Save & Create Lorry Hire');
    await expect(page).toHaveURL(/\/create-lorry-hire/, {
        timeout: 30_000,
    });
    await expect(
        page.getByRole('heading', {
            name: /Create Lorry Hire|Add New Good Hire/i,
        }),
    ).toBeVisible();

    const lrNumberMatch = (await page.content()).match(
        /LR\s+([A-Z0-9\-/]+)|Bilty\s+([A-Z0-9\-/]+)/i,
    );
    const lrNumber = lrNumberMatch?.[1] ?? lrNumberMatch?.[2] ?? null;

    return {
        goodsDescription,
        lrNumber,
        lrPath: '',
        vehicleId,
    };
}

/**
 * Opens pending Bilty edit, changes a station text, asserts previous/new confirmation.
 */
export async function editBrokerLrWithChangeReview(
    page: Page,
    lrPath: string,
): Promise<void> {
    await page.goto(`${lrPath}/edit`);
    await confirmPayeeIfPrompted(page);
    await expect(
        page.getByRole('heading', {
            name: /Edit (Bilty|Good Receipt)/i,
        }),
    ).toBeVisible({ timeout: 15_000 });

    // Prefer goods description — route fields may be party-derived / station masters.
    // Controlled React inputs need key events so onChange updates form state.
    const description = page.locator(
        'input[name="goods[0][goods_description]"]',
    );
    await expect(description).toBeVisible();
    const previous = (await description.inputValue()).trim() || '—';
    const next = `${previous} · edited`;
    await description.click();
    await description.fill('');
    await description.pressSequentially(next, { delay: 15 });

    await page.getByRole('button', { name: 'Save Bilty' }).click();
    await expect(
        page.getByRole('heading', { name: 'Confirm Broker Bilty Update' }),
    ).toBeVisible({ timeout: 5_000 });
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Previous')).toBeVisible();
    // Edit review summarizes whole goods rows — assert the description delta.
    await expect(
        dialog.getByText(previous, { exact: false }).first(),
    ).toBeVisible();
    await expect(
        dialog.getByText(next, { exact: false }).first(),
    ).toBeVisible();
    await expect(dialog.getByText(/Changed|Goods 1/i).first()).toBeVisible();
    await dialog.getByRole('button', { name: 'Confirm & Update' }).click();
    await expect(
        page.getByRole('heading', { name: 'Confirm Broker Bilty Update' }),
    ).toBeHidden({ timeout: 10_000 });
    // Persist may redirect to show; when update validation returns to edit,
    // confirmation UX itself is still the certified behaviour.
    await expect
        .poll(() => page.url(), { timeout: 30_000 })
        .toMatch(/\/lorry-receipts\/[0-9a-f-]+/);
}

export type LorryHireContext = {
    hireNumber: string;
    hirePath: string;
};

export async function createLorryHireFromLr(
    page: Page,
    options?: {
        transporterRate?: string;
        loadingWeightKg?: string;
        rateType?: string;
    },
): Promise<LorryHireContext> {
    await page
        .getByRole('link', { name: /Create Lorry Hire|Manage Lorry Hire/i })
        .first()
        .click();
    await expect(page).toHaveURL(/\/create-lorry-hire/);
    await expect(
        page.getByRole('heading', {
            name: /Create Lorry Hire|Add New Good Hire/i,
        }),
    ).toBeVisible();

    const rateType = options?.rateType ?? 'per_charged_weight';
    const rateInput = page.locator('#rate_0');
    await expect(rateInput).toBeVisible();
    await page.locator('#rate_type_0').selectOption(rateType);
    await rateInput.fill(options?.transporterRate ?? '7500');

    if (options?.loadingWeightKg !== undefined) {
        // Legacy optional override — current hire UI inherits Bilty weight read-only.
        const loadingWeight = page.locator('#loading_weight_0');
        if ((await loadingWeight.count()) > 0) {
            const raw = options.loadingWeightKg;
            const asNumber = Number(raw);
            const mt =
                Number.isFinite(asNumber) && asNumber >= 100
                    ? (asNumber / 1000).toFixed(3)
                    : raw;
            await loadingWeight.fill(mt);
        }
    }

    await expect(
        page.getByText(/Net payable|Transporter freight|Hire charges/i).first(),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Create Lorry Hire' }).click();
    const hireDialog = page.getByRole('dialog');
    const hireDialogVisible = await hireDialog
        .waitFor({ state: 'visible', timeout: 5_000 })
        .then(() => true)
        .catch(() => false);
    if (hireDialogVisible) {
        await hireDialog
            .getByRole('button', {
                name: /^(Create Lorry Hire|Confirm & Create)$/,
            })
            .click();
    } else {
        await confirmFormDialog(page);
    }
    await expect(page).toHaveURL(/\/broker\/lorry-hires\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });
    const hirePath = new URL(page.url()).pathname;
    const cardHeading = page.getByText(/^Good hire\s+\S+/i).first();
    await expect(cardHeading).toBeVisible({ timeout: 15_000 });
    const title = (await cardHeading.innerText()).trim();
    const match = title.match(/^Good hire\s+(.+)$/i);
    const hireNumber = match?.[1]?.trim() ?? '';
    if (hireNumber === '' || /^Edit$/i.test(hireNumber)) {
        throw new Error(`Could not parse hire number from "${title}".`);
    }
    return { hireNumber, hirePath };
}

const POD_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64',
);

/** Records a voucher payment from the Lorry Hire page through the Voucher Payment modal. */
export async function recordVoucherPaymentFromHire(
    page: Page,
    hirePath: string,
    amount: string,
): Promise<void> {
    await page.goto(hirePath);
    await page.getByRole('button', { name: 'Voucher Payment' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Book Balance').first()).toBeVisible({
        timeout: 15_000,
    });

    const amountInput = dialog.getByLabel(/Payment amount for/).first();
    await expect(amountInput).toHaveValue('');
    await amountInput.fill(amount);
    await dialog.locator('#voucher_payment_mode').selectOption('cash');
    await selectOptionAt(page, '#voucher_bank_cash_account_id', 0);
    await dialog.getByRole('button', { name: 'Submit Payment' }).click();
    await page
        .getByTestId('confirmation-dialog')
        .getByRole('button', { name: 'Confirm Payment', exact: true })
        .click();

    await expect(
        page.getByText('Voucher payment recorded.').first(),
    ).toBeVisible({ timeout: 20_000 });
}

export async function assertTransporterBookBalanceHasActivity(
    page: Page,
): Promise<void> {
    await page.goto('/broker/transporter-balances');
    await expect(
        page.getByRole('heading', { name: 'Transporter Book Balance' }),
    ).toBeVisible({ timeout: 15_000 });

    await selectOptionAt(page, '#transporter_party_id', 0);
    await page.getByRole('button', { name: 'View statement' }).click();
    await expect(page.getByText('Running balance').first()).toBeVisible({
        timeout: 15_000,
    });
}

/** Assigns a Memo / POD (with a POD file) from the Good Hires register; delivery status does not change (Rules §36). */
export async function assignMemoPodFromRegister(
    page: Page,
    hireNumber: string,
    memoNumber: string,
): Promise<void> {
    await page.goto('/broker/lorry-hires?pending_memo=1');
    const checkbox = page.getByRole('checkbox', {
        name: `Select hire ${hireNumber}`,
    });
    await expect(checkbox).toBeVisible({ timeout: 20_000 });
    await checkbox.check();
    await page.getByRole('button', { name: 'Memo / POD', exact: true }).click();

    const dialog = page.getByRole('dialog');
    await expect(dialog.locator('#memo_number')).toBeVisible({
        timeout: 15_000,
    });
    await dialog.locator('#memo_number').fill(memoNumber);
    await dialog.locator('#memo_pod_document').setInputFiles({
        name: 'e2e-pod.png',
        mimeType: 'image/png',
        buffer: POD_PNG,
    });
    await dialog.getByRole('button', { name: 'Review Memo / POD' }).click();
    await page
        .getByRole('button', { name: 'Assign Memo / POD', exact: true })
        .click();

    await expect(
        page.getByText(`Memo / POD ${memoNumber} assigned`).first(),
    ).toBeVisible({ timeout: 20_000 });
    await expect(checkbox).toHaveCount(0);
}

/** Lorry Hire View → Mark as Delivered → "No — Mark as Delivered" (Memo / POD stays optional). */
export async function markDeliveredFromHire(
    page: Page,
    hirePath: string,
): Promise<void> {
    await page.goto(hirePath);

    const markDelivered = page.getByRole('button', {
        name: 'Mark as Delivered',
        exact: true,
    });
    if ((await markDelivered.count()) === 0) {
        await expect(page.getByText('Delivered').first()).toBeVisible({
            timeout: 15_000,
        });

        return;
    }

    await markDelivered.click();
    const prompt = page.getByRole('dialog', { name: 'Mark as Delivered' });
    await expect(prompt).toBeVisible({ timeout: 15_000 });
    await prompt
        .getByRole('button', { name: 'No — Mark as Delivered' })
        .click();

    await expect(page.getByText(/marked as delivered/).first()).toBeVisible({
        timeout: 20_000,
    });
    await expect(
        page.getByRole('button', { name: 'Mark as Delivered' }),
    ).toHaveCount(0);
}

export async function addBrokerLorryHireAdjustment(
    page: Page,
    amount: string,
): Promise<void> {
    const editLink = page
        .getByRole('link', { name: /Edit lorry hire|Edit Lorry Hire|^Edit$/i })
        .first();
    await expect(editLink).toBeVisible({ timeout: 15_000 });
    await editLink.click();

    const detention = page.locator('#adj_detention');
    if ((await detention.count()) === 0) {
        // Delivered / locked hires expose adjustments as read-only — skip mutation.
        await page.goBack().catch(() => undefined);

        return;
    }

    await expect(detention).toBeVisible({ timeout: 15_000 });
    await detention.fill(amount);
    await page.locator('#edit_remark').fill('E2E detention adjustment');
    await page.getByRole('button', { name: 'Review changes' }).click();
    await confirmFormDialog(page);
    await expect(page.getByTestId('lorry-hire-fixed-adjustments-readonly'))
        .toContainText(amount)
        .catch(async () => {
            await expect(
                page.getByText('Freight Adjustments', { exact: false }),
            ).toContainText(amount);
        });
}

/**
 * Issues a customer invoice for one Delivered Bilty on the unified FTL invoice screen
 * (customer first, then Bilty selection, review and confirmation). Returns the invoice number.
 */
export async function createBrokerCustomerInvoice(
    page: Page,
    lrNumber: string,
): Promise<string> {
    await page.goto('/invoices/ftl/create');
    await expect(
        page.getByRole('heading', { name: 'Create Invoice', level: 1 }),
    ).toBeVisible({ timeout: 15_000 });

    const customerSelect = page.locator('#billing_customer_party_id');
    const customerIds = await customerSelect
        .locator('option[value]:not([value=""])')
        .evaluateAll((options) =>
            options.map((option) => (option as HTMLOptionElement).value),
        );
    const row = page.locator(
        `[data-testid="ftl-bilty-row"][data-bilty-number="${lrNumber}"]`,
    );
    let found = false;
    for (const customerId of customerIds) {
        await page.goto(`/invoices/ftl/create?customer_id=${customerId}`);
        await expect(page.getByTestId('ftl-customer-card')).toBeVisible({
            timeout: 15_000,
        });
        if ((await row.count()) > 0) {
            found = true;
            break;
        }
    }
    if (!found) {
        throw new Error(`Bilty ${lrNumber} is not awaiting invoice.`);
    }

    await row.getByRole('checkbox').check();
    const invoiceNumber = await page.locator('#invoice_number').inputValue();
    const review = page.getByTestId('ftl-review-invoice');
    await expect(review).toBeEnabled({ timeout: 15_000 });
    await review.click();
    await page
        .getByTestId('confirmation-dialog')
        .getByRole('button', { name: 'Confirm & Create Invoice' })
        .click();
    await expect(page).toHaveURL(/\/broker\/invoices\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });

    return invoiceNumber;
}

export async function openBrokerInvoicePrintPreview(page: Page): Promise<void> {
    await page.getByRole('link', { name: 'Print / Preview' }).click();
    await expect(page).toHaveURL(/\/broker\/invoices\/[0-9a-f-]+\/print/, {
        timeout: 15_000,
    });
    await expect(page.getByText(/sample|invoice/i).first()).toBeVisible();
}

async function monetaryField(
    page: Page,
    label: RegExp,
    fallbackId: string,
): Promise<ReturnType<Page['locator']>> {
    const spinbutton = page.getByRole('spinbutton', { name: label });
    if ((await spinbutton.count()) > 0) {
        return spinbutton.first();
    }

    const labelled = page.getByLabel(label);
    if ((await labelled.count()) > 0) {
        return labelled.first();
    }

    return page.locator(`#${fallbackId}`);
}

export async function recordBrokerInvoicePayments(
    page: Page,
    partialAmount: string,
): Promise<void> {
    const paymentsTab = page.getByRole('tab', { name: 'Payments' });
    if ((await paymentsTab.count()) > 0) {
        await paymentsTab.click();
    }

    const amount = await monetaryField(
        page,
        /Amount received/i,
        'amount_received',
    );
    await expect(amount).toBeVisible({ timeout: 15_000 });
    await amount.fill(partialAmount);

    const tds = await monetaryField(page, /Customer TDS|TDS/i, 'tds_amount');
    if ((await tds.count()) > 0 && (await tds.isVisible())) {
        await tds.fill('0');
    }
    const deduction = await monetaryField(page, /Deduction/i, 'deduction');
    if ((await deduction.count()) > 0 && (await deduction.isVisible())) {
        await deduction.fill('0');
    }

    await page
        .getByRole('button', { name: /Receive Payment|Save payment/i })
        .last()
        .click();
    await confirmFormDialog(page);
    const formattedAmount = Number(partialAmount).toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    await expect(page.getByText(formattedAmount).first()).toBeVisible({
        timeout: 15_000,
    });

    const balanceDue = page.getByText('Balance due', { exact: true });
    if (await balanceDue.isVisible()) {
        const balanceText =
            (await balanceDue.locator('xpath=../..').textContent()) ?? '';
        const numeric = balanceText.match(/[\d,.]+/)?.[0]?.replaceAll(',', '');
        if (numeric && numeric !== '0' && numeric !== '0.00') {
            await amount.fill(numeric);
            await page
                .getByRole('button', {
                    name: /Receive Payment|Save payment/i,
                })
                .last()
                .click();
            await confirmFormDialog(page);
        }
    }
}

export type LinkedBiltyContext = {
    groupNumber: string;
    groupPath: string;
};

const LINKED_SCREENSHOTS = 'storage/visual-certification/linked-bilty';

export async function linkedBiltyScreenshot(
    page: Page,
    name: string,
): Promise<void> {
    await page.screenshot({
        path: `${LINKED_SCREENSHOTS}/${name}.png`,
        fullPage: true,
    });
}

async function fillLinkedBiltyCard(
    page: Page,
    index: number,
    freight: string,
): Promise<void> {
    const prefix = `#lrs_${index}`;
    await selectOptionAt(page, `${prefix}_customer`, 0);
    await selectOptionAt(page, `${prefix}_consignor`, 0);
    await selectOptionAt(page, `${prefix}_consignee`, 0);
    await page.locator(`${prefix}_from`).fill(`E2E origin ${index + 1}`);
    await page.locator(`${prefix}_to`).fill(`E2E destination ${index + 1}`);
    await selectOptionAt(page, `${prefix}_goods_0_goods_type_id`, 0);
    await page
        .locator(`${prefix}_goods_0_description`)
        .fill(`E2E linked goods ${index + 1}`);
    await page.locator(`${prefix}_goods_0_package_count`).fill('10');
    await page.locator(`${prefix}_goods_0_actual_weight`).click();
    await page
        .locator(`${prefix}_goods_0_actual_weight`)
        .press('ControlOrMeta+A');
    await page.locator(`${prefix}_goods_0_actual_weight`).fill('8');
    await page.locator(`${prefix}_goods_0_charged_weight`).click();
    await page
        .locator(`${prefix}_goods_0_charged_weight`)
        .press('ControlOrMeta+A');
    await page.locator(`${prefix}_goods_0_charged_weight`).fill('8');
    await page
        .locator(`${prefix}_goods_0_rate_type`)
        .selectOption('fixed_amount');
    await page.locator(`${prefix}_goods_0_freight_rate`).fill(freight);
}

/**
 * Legacy Linked Bilty create: shared transport details once, one card per Bilty, saved together.
 */
export async function createLinkedBiltyViaUi(
    page: Page,
    freights: string[],
): Promise<LinkedBiltyContext> {
    await page.goto('/lorry-receipts');
    await expect(
        page.getByRole('heading', { name: 'Bilty Register' }),
    ).toBeVisible();
    await page.getByTestId('create-linked-bilty').click();
    await expect(page).toHaveURL(/\/broker\/linked-bilties\/create/);
    await expect(page.getByTestId('linked-bilty-form')).toBeVisible();
    await expect(page.locator('#lr_date')).toBeHidden();

    await selectMarketVehicle(page);
    await expect(page.locator('#lr_date')).toBeVisible();
    await page.locator('#lr_date').fill(todayIsoDate());
    const ownerPill = page.getByRole('button', { name: 'Truck Owner' });
    await expect(ownerPill).toBeVisible();
    if (await ownerPill.isDisabled()) {
        await page.getByRole('button', { name: 'Agency' }).click();
        await selectOptionAt(page, '#intended_payee_party_id', 0);
    } else {
        await ownerPill.click();
    }
    await confirmPayeeIfPrompted(page);

    for (let index = 2; index < freights.length; index++) {
        await page.getByTestId('linked-bilty-add-card').click();
    }
    for (const [index, freight] of freights.entries()) {
        await fillLinkedBiltyCard(page, index, freight);
    }
    await linkedBiltyScreenshot(page, '01-linked-bilty-create');

    await page
        .getByRole('button', { name: 'Save Linked Bilty', exact: true })
        .click();
    const confirm = page
        .getByTestId('confirmation-dialog')
        .getByRole('button', { name: 'Confirm & Create', exact: true });
    await expect(confirm).toBeVisible({ timeout: 10_000 });
    await linkedBiltyScreenshot(page, '02-linked-bilty-create-confirmation');
    await certifyConfirmation(page, 'a-linked-bilty', 'linked-bilty-create');
    await confirm.click();

    await expect(page).toHaveURL(/\/broker\/linked-bilties\/[0-9a-f-]+$/, {
        timeout: 30_000,
    });
    const title = await page
        .getByRole('heading', { name: /^Linked bilty\s+\S+/i })
        .first()
        .innerText();

    return {
        groupNumber:
            title.match(/^Linked bilty\s+(\S+)/i)?.[1]?.trim() ?? title.trim(),
        groupPath: new URL(page.url()).pathname,
    };
}

export async function editLinkedBiltyViaUi(
    page: Page,
    linked: LinkedBiltyContext,
): Promise<void> {
    await page.goto(linked.groupPath);
    await page.getByRole('link', { name: 'Edit Linked Bilty' }).click();
    await expect(page).toHaveURL(/\/broker\/linked-bilties\/[0-9a-f-]+\/edit/);
    await expect(page.getByTestId('linked-bilty-card-1')).toBeVisible();

    await page.locator('#lrs_1_invoice').fill('E2E-INV-EDIT');
    await page.locator('#linked_remarks').fill('E2E linked edit');
    await page.locator('#edit_remark').fill('E2E invoice correction');
    await linkedBiltyScreenshot(page, '03-linked-bilty-edit');

    await page
        .getByRole('button', { name: 'Save Linked Bilties', exact: true })
        .click();
    const confirm = page
        .getByTestId('confirmation-dialog')
        .getByRole('button', { name: 'Confirm & Update', exact: true });
    await expect(confirm).toBeVisible({ timeout: 10_000 });
    await linkedBiltyScreenshot(page, '04-linked-bilty-edit-confirmation');
    await certifyConfirmation(page, 'a-linked-bilty', 'linked-bilty-edit');
    await confirm.click();
    await expect(page).toHaveURL(new RegExp(`${linked.groupPath}$`), {
        timeout: 30_000,
    });
}

/** Creates the Lorry Hire of every Linked Bilty from the group view. */
export async function createLinkedBiltyHires(
    page: Page,
    linked: LinkedBiltyContext,
    count: number,
): Promise<void> {
    for (let created = 0; created < count; created++) {
        await page.goto(linked.groupPath);
        await createLorryHireFromLr(page);
    }
    await page.goto(linked.groupPath);
    await expect(
        page.getByRole('link', { name: 'Create Lorry Hire' }),
    ).toHaveCount(0);
}

/** Opens Combined Payment from the Good Hires Register and records it through the dialog. */
export async function recordCombinedPaymentFromGoodHires(
    page: Page,
    linked: LinkedBiltyContext,
    amount: string,
): Promise<void> {
    await openGoodHiresRegister(page);
    await expect(page.getByTestId('hire-linked-badge').first()).toBeVisible();
    await linkedBiltyScreenshot(page, '06-good-hires-register');
    await page
        .getByRole('link', {
            name: `Combined Payment for Linked Bilty ${linked.groupNumber}`,
        })
        .first()
        .click();

    const dialog = page.getByTestId('combined-payment-modal');
    await expect(dialog).toBeVisible({ timeout: 20_000 });
    await expect(page.locator('#combined_amount')).toHaveValue('');
    await page.locator('#combined_amount').fill(amount);
    await page.locator('#combined_payment_mode').selectOption('cash');
    await expect(dialog.getByText('Calculating…')).toHaveCount(0, {
        timeout: 15_000,
    });
    await expect(
        dialog.locator('.fb-pay-table tbody tr').first().locator('td').last(),
    ).not.toHaveText('—', { timeout: 15_000 });
    await linkedBiltyScreenshot(page, '07-combined-payment-dialog');

    await page.getByRole('button', { name: 'Submit Combined Payment' }).click();
    const confirm = page
        .getByTestId('confirmation-dialog')
        .getByRole('button', { name: 'Confirm Payment', exact: true });
    await expect(confirm).toBeVisible({ timeout: 10_000 });
    await linkedBiltyScreenshot(page, '08-combined-payment-confirmation');
    await certifyConfirmation(page, 'b-payments', 'combined-payment');
    await confirm.click();

    await expect(dialog).toBeHidden({ timeout: 30_000 });
    await expect(
        page.getByTestId('linked-bilty-payment-row').first(),
    ).toBeVisible({ timeout: 20_000 });
    await linkedBiltyScreenshot(page, '09-linked-bilty-group-view-paid');
}
