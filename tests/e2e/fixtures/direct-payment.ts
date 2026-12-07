import { expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { loginAs } from './auth';

export type DirectPaymentActivationInput = {
    adminEmail: string;
    adminPassword: string;
    /** Prefer companyId when known — avoids ambiguous select labels. */
    companyId?: string;
    companyName?: string;
    moduleLabel: string;
    addonLabels?: string[];
    promoCode?: string;
    paymentModeValue?: string;
    transactionReference: string;
};

/**
 * CRM Direct Payment browser helper for disposable test DBs.
 * Uses the real Internal Team Direct Payment UI — no simulate routes.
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
            name: /Record Payment & Activate Subscription/i,
        }),
    ).toBeVisible({ timeout: 20_000 });

    if (!input.companyId && input.companyName) {
        await page.locator('#company_id').selectOption({
            label: input.companyName,
        });
        await page.waitForURL(/customer_company=/, { timeout: 15_000 });
        await expect(
            page.getByRole('heading', {
                name: /Record Payment & Activate Subscription/i,
            }),
        ).toBeVisible({ timeout: 15_000 });
    }

    await page
        .locator('button')
        .filter({ hasText: new RegExp(input.moduleLabel, 'i') })
        .first()
        .click();

    for (const addon of input.addonLabels ?? []) {
        const label = page.locator('label').filter({
            hasText: new RegExp(addon, 'i'),
        });
        if ((await label.count()) > 0) {
            await label.first().click();
        }
    }

    if (input.promoCode) {
        const promo = page.locator('#promo_code, input[name="promo_code"]');
        if ((await promo.count()) > 0) {
            await promo.first().fill(input.promoCode);
            const apply = page.getByRole('button', { name: /apply/i });
            if ((await apply.count()) > 0) {
                await apply.first().click();
            }
        }
    }

    await expect(page.locator('#final_payable')).not.toHaveText('—', {
        timeout: 20_000,
    });
    await expect(page.locator('input[name="amount_received"]')).toHaveCount(0);

    await page
        .locator('#payment_mode')
        .selectOption(input.paymentModeValue ?? 'neft');
    const receiving = page.locator('#receiving_account');
    const options = receiving.locator('option');
    const optionCount = await options.count();
    if (optionCount > 1) {
        await receiving.selectOption({ index: 1 });
    }

    const today = new Date().toISOString().slice(0, 10);
    await page.locator('#payment_date').fill(today);
    await page
        .locator('#transaction_reference')
        .fill(input.transactionReference);

    await page
        .getByRole('button', {
            name: /Verify Payment & Activate Subscription/i,
        })
        .first()
        .click();

    const confirm = page.getByText(
        /I confirm that the payment has been received/i,
    );
    if (await confirm.isVisible().catch(() => false)) {
        await page.locator('input[type="checkbox"]').last().check();
        await page
            .getByRole('button', {
                name: /^Verify Payment & Activate Subscription$/i,
            })
            .click();
    }

    await expect(page).toHaveURL(/\/admin\/direct-payments\/[^/]+$/, {
        timeout: 30_000,
    });
    await expect(
        page.getByText(/applied|activated|verified|active/i).first(),
    ).toBeVisible({ timeout: 20_000 });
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
            env: process.env,
            timeout: 60_000,
        },
    );
    if (out.includes('true')) {
        throw new Error('Simulate checkout routes must remain removed.');
    }
}
