import { expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { e2eArtisanEnv } from '../e2e-environment';
import { loginAs } from './auth';

export type DirectPaymentActivationInput = {
    adminEmail: string;
    adminPassword: string;
    /** Prefer companyId when known — avoids ambiguous select labels. */
    companyId?: string;
    companyName?: string;
    /**
     * Module group label as rendered on Direct Payment create
     * (e.g. "Broker", "OwnFleet", "Partload", "Accounting").
     */
    moduleLabel: string;
    /**
     * Explicit plan checkbox accessible name (e.g. "Broker Micro").
     * When omitted, the first plan under the module group is selected.
     */
    planLabel?: string;
    addonLabels?: string[];
    promoCode?: string;
    paymentModeValue?: string;
    transactionReference: string;
};

/**
 * CRM Direct Payment browser helper for disposable test DBs.
 * Uses the real Internal Team Direct Payment UI — no simulate routes.
 *
 * Direct Payment create selects plans via checkbox-in-label cards under a
 * non-interactive module heading — not owner-purchase plan buttons.
 */
export async function activateSubscriptionViaDirectPayment(
    page: Page,
    input: DirectPaymentActivationInput,
): Promise<void> {
    await loginAs(page, input.adminEmail, input.adminPassword, {
        forceFreshLogin: true,
    });

    const createUrl = input.companyId
        ? `/admin/direct-payments/create?customer_company=${input.companyId}`
        : '/admin/direct-payments/create';
    await page.goto(createUrl, { waitUntil: 'networkidle' });
    await expect(
        page.getByRole('heading', {
            name: /^Record payment$/i,
        }),
    ).toBeVisible({ timeout: 20_000 });

    if (!input.companyId && input.companyName) {
        await page.locator('#company_id').selectOption({
            label: input.companyName,
        });
        await page.waitForURL(/customer_company=/, { timeout: 15_000 });
        await expect(
            page.getByRole('heading', {
                name: /^Record payment$/i,
            }),
        ).toBeVisible({ timeout: 15_000 });
    }

    await assertCompanyContext(page, input);

    const moduleKey = normalizeModuleKey(input.moduleLabel);
    const moduleSection = page.locator(
        `[data-testid="direct-payment-module"][data-module="${moduleKey}"]`,
    );
    await expect(
        moduleSection,
        `Module "${input.moduleLabel}" (${moduleKey}) must be available in the live catalogue`,
    ).toBeVisible({ timeout: 15_000 });

    const planCheckbox = resolvePlanCheckbox(moduleSection, page, input);
    await expect(
        planCheckbox,
        `Plan for module "${input.moduleLabel}" must be selectable`,
    ).toBeVisible({ timeout: 10_000 });
    await planCheckbox.check();
    await expect(planCheckbox).toBeChecked();

    for (const addon of input.addonLabels ?? []) {
        const addonCheckbox = page.getByRole('checkbox', {
            name: new RegExp(addon, 'i'),
        });
        await expect(
            addonCheckbox,
            `Required add-on "${addon}" must appear after plan selection`,
        ).toBeVisible({ timeout: 15_000 });
        await addonCheckbox.check();
        await expect(addonCheckbox).toBeChecked();
    }

    if (input.promoCode) {
        const promo = page.locator('#promo_code, input[name="promo_code"]');
        await expect(
            promo.first(),
            'Promo code field must be present when a coupon is requested',
        ).toBeVisible({ timeout: 10_000 });
        await promo.first().fill(input.promoCode);
        const apply = page.getByRole('button', { name: /apply/i });
        await expect(apply.first()).toBeVisible();
        await apply.first().click();
        await expect(
            page.getByText(/applied|discount|promo/i).first(),
        ).toBeVisible({
            timeout: 15_000,
        });
    }

    const quote = page.locator('#final_payable');
    await expect(quote).not.toHaveText('—', { timeout: 20_000 });
    await expect(quote).not.toHaveText(/^\s*$/);
    await expect(page.locator('input[name="amount_received"]')).toHaveCount(0);

    const gstBlock = page.getByText(/GST|tax|CGST|SGST|IGST/i).first();
    await expect(gstBlock).toBeVisible({ timeout: 10_000 });

    await page
        .locator('#payment_mode')
        .selectOption(input.paymentModeValue ?? 'neft');
    const receiving = page.locator('#receiving_account');
    const options = receiving.locator('option');
    const optionCount = await options.count();
    expect(
        optionCount,
        'Receiving bank account options must be seeded',
    ).toBeGreaterThan(1);
    const fundedAccount = receiving.locator('option', {
        hasText: /HDFC Bank/i,
    });
    if ((await fundedAccount.count()) > 0) {
        const value = await fundedAccount.first().getAttribute('value');
        if (value) {
            await receiving.selectOption(value);
        }
    } else {
        await receiving.selectOption({ index: 1 });
    }

    const today = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Kolkata',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
    await page.locator('#payment_date').fill(today);
    await page.locator('#invoice_date').fill(today);
    await page.locator('#subscription_start_date').fill(today);
    await page
        .locator('#transaction_reference')
        .fill(input.transactionReference);

    await page
        .getByRole('button', {
            name: /Verify Payment & Activate Subscription/i,
        })
        .first()
        .click();

    const confirmDialog = page.getByTestId('direct-payment-confirm-dialog');
    await expect(confirmDialog).toBeVisible({ timeout: 15_000 });
    await confirmDialog.locator('input[type="checkbox"]').check();
    await confirmDialog
        .getByRole('button', {
            name: /^Verify Payment & Activate Subscription$/i,
        })
        .click();

    await expect(page).toHaveURL(/\/admin\/direct-payments\/[^/]+$/, {
        timeout: 30_000,
    });
    // "not activated" contains the substring "activated", so a loose text match
    // can pass when the receipt was only recorded.
    await expect(
        page.getByRole('status').filter({
            hasText: 'Direct payment verified and subscription activated.',
        }),
    ).toBeVisible({ timeout: 20_000 });
    await expect(page.getByText('activated', { exact: true })).toBeVisible();
}

function resolvePlanCheckbox(
    moduleSection: ReturnType<Page['locator']>,
    page: Page,
    input: DirectPaymentActivationInput,
) {
    if (input.planLabel) {
        return page.getByRole('checkbox', {
            name: new RegExp(escapeRegExp(input.planLabel), 'i'),
        });
    }

    return moduleSection.getByRole('checkbox').first();
}

async function assertCompanyContext(
    page: Page,
    input: DirectPaymentActivationInput,
): Promise<void> {
    if (input.companyId) {
        const companySelect = page.locator('#company_id');
        if ((await companySelect.count()) > 0) {
            await expect(companySelect).toHaveValue(input.companyId);
        }
        await expect(page).toHaveURL(
            new RegExp(`customer_company=${input.companyId}`),
        );
        return;
    }

    if (input.companyName) {
        const selected = page.locator('#company_id option:checked');
        await expect(selected).toContainText(input.companyName);
    }
}

function normalizeModuleKey(moduleLabel: string): string {
    return moduleLabel
        .trim()
        .toLowerCase()
        .replace(/[\s_-]+/g, '');
}

function escapeRegExp(value: string): string {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

export function assertSimulateCheckoutRoutesRemoved(): void {
    const out = execFileSync(
        'php',
        [
            'artisan',
            'tinker',
            '--execute',
            "echo json_encode(['a'=>Illuminate\\Support\\Facades\\Route::has('owner.companies.subscription.checkout.simulate'),'b'=>Illuminate\\Support\\Facades\\Route::has('owner.subscription.checkout.simulate')]);",
        ],
        {
            cwd: process.cwd(),
            encoding: 'utf8',
            env: e2eArtisanEnv(),
            timeout: 60_000,
        },
    );
    if (out.includes('true')) {
        throw new Error('Simulate checkout routes must remain removed.');
    }
}
