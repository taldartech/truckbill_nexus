import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page } from '@playwright/test';
import { e2eArtisanEnv } from '../e2e-environment';
import { demoCredentials, loginAs } from '../fixtures/auth';
import {
    createBrokerCustomerInvoice,
    loginAndEnterBrokerBranch,
    markDeliveredFromHire,
    recordBrokerInvoicePayments,
    recordVoucherPaymentFromHire,
} from '../fixtures/broker-workflow';

const SCREENSHOT_DIR = 'storage/visual-certification/enquiry-reconstruction';

type EnquiryE2eFixture = {
    company_id: string;
    branch_id: string;
    token: string;
    truck_type_id: string;
    goods_type_id: string;
    customer_name: string;
    customer_phone: string;
    operator_email: string;
    viewer_email: string;
};

function provisionFixture(): EnquiryE2eFixture {
    const root = process.cwd();
    const out = execFileSync(
        'php',
        [
            'artisan',
            'tinker',
            '--execute',
            `
$company = App\\Models\\Company::where('name', Database\\Seeders\\LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->firstOrFail();
$owner = App\\Models\\User::findOrFail($company->owner_user_id);
$branch = $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->firstOrFail();
$cred = app(App\\Domains\\Enquiry\\Webhook\\EnquiryWebhookCredentialService::class)->create($company, $owner, 'pw-suite-' . Illuminate\\Support\\Str::random(6), $branch->id);
$truck = App\\Models\\OwnerCatalogueItem::where('owner_user_id', $owner->id)->where('catalogue_type', 'truck_type')->where('is_active', true)->firstOrFail();
$goods = App\\Models\\OwnerCatalogueItem::where('owner_user_id', $owner->id)->where('catalogue_type', 'goods_type')->where('is_active', true)->firstOrFail();
$customer = App\\Models\\Party::where('company_id', $company->id)->whereHas('roles', fn($q) => $q->where('role', 'customer'))->firstOrFail();
echo '__E2E_FIXTURE__' . json_encode([
    'company_id' => $company->id,
    'branch_id' => $branch->id,
    'token' => $cred['plain_token'],
    'truck_type_id' => $truck->id,
    'goods_type_id' => $goods->id,
    'customer_name' => $customer->name,
    'customer_phone' => $customer->contact_number,
    'operator_email' => Database\\Seeders\\LocalDemoWorkspaceSeeder::OPERATOR_A_EMAIL,
    'viewer_email' => Database\\Seeders\\LocalDemoWorkspaceSeeder::VIEWER_A_EMAIL,
]);
            `.trim(),
        ],
        {
            cwd: root,
            encoding: 'utf8',
            timeout: 60_000,
            env: e2eArtisanEnv(),
        },
    );

    const marker = '__E2E_FIXTURE__';
    const idx = out.indexOf(marker);
    if (idx === -1) {
        throw new Error(`Failed to provision E2E fixture:\n${out}`);
    }
    const jsonText = out
        .slice(idx + marker.length)
        .trim()
        .split('\n')[0];
    return JSON.parse(jsonText) as EnquiryE2eFixture;
}

async function capture(page: Page, name: string): Promise<void> {
    fs.mkdirSync(path.resolve(process.cwd(), SCREENSHOT_DIR), {
        recursive: true,
    });
    await page.screenshot({
        path: `${SCREENSHOT_DIR}/${name}.png`,
        fullPage: true,
    });
}

async function pickRemoteComboboxOption(
    page: Page,
    triggerSelector: string,
    query?: string,
    matchText?: RegExp,
): Promise<void> {
    const trigger = page.locator(triggerSelector);
    await expect(trigger).toBeVisible({ timeout: 15_000 });
    await trigger.click();

    const panel = page.locator('[data-searchable-combobox-panel]').last();
    if (query) {
        const searchInput = panel.locator('input[type="search"]');
        await expect(searchInput).toBeVisible({ timeout: 10_000 });
        await searchInput.fill(query);
    }

    const listbox = panel.getByRole('listbox');
    await expect(listbox).toBeVisible({ timeout: 10_000 });
    await expect(listbox.getByText('Searching…')).toHaveCount(0, {
        timeout: 15_000,
    });

    const option = matchText
        ? listbox.getByRole('option', { name: matchText }).first()
        : listbox.getByRole('option').first();
    await expect(option).toBeVisible({ timeout: 15_000 });
    await option.click();
    await expect(panel).toHaveCount(0, { timeout: 10_000 });
}

async function selectBookingVehicle(page: Page): Promise<void> {
    const trigger = page.locator('#bd-vehicle-trigger');
    await expect(trigger).toBeVisible({ timeout: 15_000 });
    await trigger.click();

    const listbox = page.getByRole('listbox').last();
    await expect(listbox).toBeVisible({ timeout: 10_000 });
    await expect(listbox.getByText('Searching…')).toHaveCount(0, {
        timeout: 15_000,
    });

    const marketOption = listbox
        .getByRole('option')
        .filter({ hasNotText: /\bOwn vehicle\b/i })
        .first();
    await expect(marketOption).toBeVisible({ timeout: 15_000 });
    await marketOption.click();
}

test.describe('Enquiry reconstruction — end-to-end booking workflow', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('Scenario 1, 4, 7 & 8 — API intake → quotation requests → 3 manual quotes → finalize negotiated freight → pending details → atomic Bilty & Lorry Hire → operational continuation & RBAC', async ({
        page,
        request,
    }) => {
        test.setTimeout(360_000);
        page.on('pageerror', (err) => console.error('BROWSER PAGEERROR:', err));
        page.on('response', (res) => {
            if (res.status() >= 500) {
                console.error('HTTP 500:', res.status(), res.url());
            }
        });
        const fixture = provisionFixture();
        const runKey = Date.now().toString(36);
        const externalRef = `E2E-API-${runKey}`;

        // Scenario 8 (API security): invalid bearer token must reject 401 cleanly.
        const badRes = await request.post('/api/v1/enquiries', {
            headers: {
                Authorization: 'Bearer tb_enq_invalid_secret_key',
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'Idempotency-Key': crypto.randomUUID(),
                'X-TruckBill-Timestamp': String(Math.floor(Date.now() / 1000)),
                'X-TruckBill-Nonce': crypto.randomUUID(),
            },
            data: {
                external_reference: `${externalRef}-BAD`,
                customer_name: fixture.customer_name,
                customer_phone: fixture.customer_phone,
                pickup_location: 'Mumbai',
                delivery_location: 'Pune',
                vehicle_type_id: fixture.truck_type_id,
                vehicle_quantity: 1,
                goods: [
                    {
                        goods_type_id: fixture.goods_type_id,
                        goods_description: 'Rejected API Cargo',
                        actual_weight: 5000,
                    },
                ],
            },
        });
        expect(badRes.status()).toBe(401);

        // Scenario 1 Step 1: submit valid API enquiry via /api/v1/enquiries.
        const apiIdemKey = crypto.randomUUID();
        const apiPayload = {
            external_reference: externalRef,
            customer_name: fixture.customer_name,
            customer_phone: fixture.customer_phone,
            pickup_location: 'Mumbai Port',
            delivery_location: 'Pune Chakan',
            vehicle_type_id: fixture.truck_type_id,
            vehicle_quantity: 1,
            expected_loading_date: new Date(Date.now() + 86_400_000 * 2)
                .toISOString()
                .slice(0, 10),
            special_requirements: 'Tarpaulin covered, side loading',
            instructions: 'Priority E2E API booking test',
            goods: [
                {
                    goods_type_id: fixture.goods_type_id,
                    goods_description: `Industrial Steel Coils ${runKey}`,
                    package_count: 10,
                    actual_weight: 10000,
                    charged_weight: 10000,
                },
            ],
        };

        const apiRes = await request.post('/api/v1/enquiries', {
            headers: {
                Authorization: `Bearer ${fixture.token}`,
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'Idempotency-Key': apiIdemKey,
                'X-TruckBill-Timestamp': String(Math.floor(Date.now() / 1000)),
                'X-TruckBill-Nonce': crypto.randomUUID(),
            },
            data: apiPayload,
        });
        expect(apiRes.status()).toBe(201);
        const apiJson = (await apiRes.json()) as {
            data: { id: string; enquiry_number: string };
        };
        const enquiryNumber = apiJson.data.enquiry_number;
        const enquiryId = apiJson.data.id;

        // Duplicate API submission with same Idempotency-Key returns replay cleanly without creating a second enquiry.
        const replayRes = await request.post('/api/v1/enquiries', {
            headers: {
                Authorization: `Bearer ${fixture.token}`,
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'Idempotency-Key': apiIdemKey,
                'X-TruckBill-Timestamp': String(Math.floor(Date.now() / 1000)),
                'X-TruckBill-Nonce': crypto.randomUUID(),
            },
            data: apiPayload,
        });
        expect(replayRes.status()).toBe(200);

        // Scenario 1 Step 2-4: log in, inspect compact Enquiry Register, open Enquiry Detail.
        await loginAndEnterBrokerBranch(page);
        await page.goto('/enquiries');
        await expect(
            page.getByRole('heading', { name: 'Enquiries', exact: true }),
        ).toBeVisible({ timeout: 20_000 });

        await capture(page, '01-enquiry-register');

        await page.locator('#filter-q').fill(enquiryNumber);
        await page.getByRole('button', { name: 'Apply Filters' }).click();
        await page.waitForURL(
            (url) => url.searchParams.get('q') === enquiryNumber,
            {
                timeout: 20_000,
            },
        );
        await expect(
            page.getByRole('link', { name: enquiryNumber, exact: true }),
        ).toBeVisible({ timeout: 20_000 });

        await page
            .getByRole('link', { name: enquiryNumber, exact: true })
            .click();
        await expect(page).toHaveURL(new RegExp(`/enquiries/${enquiryId}$`), {
            timeout: 20_000,
        });
        await expect(
            page.getByRole('heading', { name: enquiryNumber }),
        ).toBeVisible();
        await expect(
            page.getByText('Tarpaulin covered, side loading'),
        ).toBeVisible();
        // Pre-finalization: Booking Details and Linked Documents cards must NOT clutter the screen.
        await expect(
            page.getByRole('heading', { name: 'Booking Details' }),
        ).toHaveCount(0);
        await capture(page, '02-enquiry-detail');

        // Scenario 1 Step 5-7: Request Quotations via explicit transporter search + authorized sandbox providers.
        await page
            .getByRole('button', { name: 'Request Quotations' })
            .first()
            .click();
        await expect(page).toHaveURL(
            /\/enquiries\/[0-9a-f-]+\/request-quotations$/,
            {
                timeout: 15_000,
            },
        );
        await expect(
            page.getByRole('heading', { name: /Request Quotations/i }),
        ).toBeVisible({ timeout: 15_000 });

        // Active transporters loaded via remote search; verify none are auto-selected initially.
        await expect(page.getByText('Konkan Transporters').first()).toBeVisible(
            {
                timeout: 15_000,
            },
        );
        await expect(
            page.getByRole('button', { name: /Confirm & Send/i }),
        ).toHaveCount(0);

        for (const transporterName of [
            'Konkan Transporters',
            'Demo Beta Transporters',
            'Demo Gamma Roadlines',
        ]) {
            await page
                .locator('#transporter-search-input')
                .fill(transporterName);
            const rowLabel = page
                .locator('label')
                .filter({ hasText: transporterName })
                .first();
            await expect(rowLabel).toBeVisible({ timeout: 15_000 });
            await rowLabel.click();
        }
        await page.locator('#transporter-search-input').fill('');
        await expect(page.getByText(/^\d+ eligible transporters/)).toBeVisible({
            timeout: 15_000,
        });
        await expect(page.getByText('Loading transporters...')).toHaveCount(0, {
            timeout: 15_000,
        });
        await capture(page, '03-transporter-selection');

        await page.getByRole('button', { name: /^Review \(3\)/i }).click();
        const reqDialog = page.getByRole('dialog');
        await expect(
            reqDialog.getByRole('button', { name: 'Confirm & Send Requests' }),
        ).toBeVisible({ timeout: 10_000 });
        await reqDialog
            .getByRole('button', { name: 'Confirm & Send Requests' })
            .click();

        await expect(reqDialog).toBeHidden({ timeout: 20_000 });
        await expect(page.getByText('Quotation Requested').first()).toBeVisible(
            {
                timeout: 15_000,
            },
        );
        await expect(
            page.getByText('Requested Transporters (3)'),
        ).toBeVisible();
        await expect(
            page.locator('#quotations').getByText('Failed'),
        ).toHaveCount(0);
        await expect(
            page
                .locator('#quotations')
                .getByText(/Accepted|Sent/i)
                .first(),
        ).toBeVisible();

        // Scenario 1 Step 8: Manually record three quotations.
        const quotes = [
            {
                name: 'Konkan Transporters',
                freight: '22000',
                availability: 'Tomorrow 9 AM',
                remarks: 'Tarpaulin included',
            },
            {
                name: 'Demo Beta Transporters',
                freight: '20500',
                availability: 'Ready at Mumbai',
                remarks: 'Lowest initial bid',
            },
            {
                name: 'Demo Gamma Roadlines',
                freight: '23500',
                availability: 'In 2 days',
                remarks: '20ft closed container',
            },
        ];

        for (const [idx, q] of quotes.entries()) {
            const row = page
                .getByRole('row')
                .filter({ hasText: q.name })
                .filter({
                    has: page.getByRole('button', { name: 'Record Quotation' }),
                })
                .first();
            await row.getByRole('button', { name: 'Record Quotation' }).click();
            const qDialog = page.getByRole('dialog', {
                name: 'Record Transporter Quotation',
            });
            await expect(qDialog).toBeVisible({ timeout: 10_000 });
            await expect(qDialog.getByText(q.name).first()).toBeVisible();
            await qDialog.locator('#quotation-freight').fill(q.freight);
            await qDialog.locator('#quotation-freight').blur();
            await qDialog
                .locator('#quotation-availability')
                .fill(q.availability);
            await qDialog.locator('#quotation-remarks').fill(q.remarks);
            await expect(
                qDialog.getByRole('button', { name: 'Record Quotation' }),
            ).toBeEnabled({ timeout: 10_000 });
            if (idx === 0) {
                await capture(page, '04-quotation-entry');
            }
            await qDialog
                .getByRole('button', { name: 'Record Quotation' })
                .click();
            await expect(qDialog).toBeHidden({ timeout: 15_000 });
        }

        // Scenario 1 Step 9: Compare quotations — Demo Beta Transporters highlighted as Lowest Comparable without auto-selecting.
        await expect(page.getByText('Quotation Comparison (3)')).toBeVisible();
        await expect(page.getByText('Lowest Comparable')).toBeVisible();
        await expect(
            page.getByText('Quotations Received').first(),
        ).toBeVisible();
        await capture(page, '05-quotation-comparison');

        // Scenario 1 Step 10-11: Operator deliberately finalizes Konkan Transporters with negotiated freight ₹19,500.
        const konkanRow = page
            .locator('#quotations table')
            .last()
            .locator('tr', { hasText: 'Konkan Transporters' });
        await konkanRow
            .getByRole('button', { name: 'Finalize Transporter' })
            .click();

        const finDialog = page.getByRole('dialog');
        await expect(finDialog).toBeVisible({ timeout: 10_000 });
        await finDialog.locator('#final-agreed-freight').fill('19500');
        await finDialog
            .locator('#finalize-remark')
            .fill('Negotiated final hire rate down to 19500');
        await finDialog
            .getByRole('button', { name: 'Review Confirmation' })
            .click();
        await capture(page, '06-transporter-finalization');
        await finDialog
            .getByRole('button', { name: 'Confirm Finalize Transporter' })
            .click();
        await expect(finDialog).toBeHidden({ timeout: 20_000 });

        // Scenario 4: Missing details keep Create Bilty & Lorry Hire disabled and clearly highlight Pending sections.
        await expect(
            page.getByRole('heading', { name: 'Booking Details' }),
        ).toBeVisible({ timeout: 15_000 });
        await expect(
            page.getByRole('button', { name: 'Create Bilty & Lorry Hire' }),
        ).toBeDisabled();
        await expect(page.getByText('Pending').first()).toBeVisible();

        // Scenario 1 Step 12-13: Send Request Pending Details via communication system.
        await page
            .getByRole('button', { name: 'Request Pending Details' })
            .click();
        const pendDialog = page.getByRole('dialog');
        await expect(pendDialog).toBeVisible({ timeout: 10_000 });
        await expect(
            pendDialog.locator('#pending-details-message'),
        ).not.toContainText('28500');
        await pendDialog
            .getByRole('button', { name: 'Review Request' })
            .click();
        await pendDialog
            .getByRole('button', { name: 'Confirm & Send Request' })
            .click();
        await expect(pendDialog).toBeHidden({ timeout: 20_000 });
        await expect(
            page.getByText('Booking Details Pending').first(),
        ).toBeVisible();

        // Scenario 1 Step 14-16: Complete Vehicle, Driver, Consignor, Consignee & SEPARATE Customer Freight (₹28,500 vs ₹19,500).
        await pickRemoteComboboxOption(page, '#bd-consignor-trigger', 'Alpha');
        await pickRemoteComboboxOption(page, '#bd-consignee-trigger', 'Alpha');
        await selectBookingVehicle(page);
        await pickRemoteComboboxOption(page, '#bd-driver-trigger');
        await page.locator('#bd-cust-rate-type-0').selectOption('fixed_amount');
        await page.locator('#bd-cust-rate-0').fill('28500');

        // Financial Summary verifies separation: Customer Freight ₹28,500 vs Transporter Freight ₹19,500 = Profit ₹9,000.
        await expect(page.getByText('28,500.00').first()).toBeVisible();
        await expect(page.getByText('19,500.00').first()).toBeVisible();
        await expect(page.getByText('9,000.00').first()).toBeVisible();
        await capture(page, '07-booking-details');

        // Save Draft Details first to verify BookingDetailsService persistence cleanly.
        await page.getByRole('button', { name: 'Save Details' }).click();
        await expect(
            page.getByText('Booking details saved.').first(),
        ).toBeVisible({ timeout: 15_000 });

        // Scenario 1 Step 17-19: Combined Confirmation → Create Bilty & Lorry Hire atomically.
        const createCombinedBtn = page.getByRole('button', {
            name: 'Create Bilty & Lorry Hire',
        });
        await expect(createCombinedBtn).toBeEnabled({ timeout: 10_000 });
        await createCombinedBtn.click();

        const convDialog = page.getByRole('dialog');
        await expect(
            convDialog.getByRole('heading', {
                name: 'Confirm Create Bilty & Lorry Hire',
            }),
        ).toBeVisible({ timeout: 10_000 });
        await expect(
            convDialog.getByText('Konkan Transporters').first(),
        ).toBeVisible();
        await expect(convDialog.getByText('28,500.00').first()).toBeVisible();
        await expect(convDialog.getByText('19,500.00').first()).toBeVisible();
        await capture(page, '08-combined-confirmation');

        await convDialog
            .getByRole('button', { name: 'Create Bilty & Lorry Hire' })
            .click();
        await expect(convDialog).toBeHidden({ timeout: 30_000 });

        // Verify Converted status & linked Bilty + Lorry Hire cards.
        await expect(
            page.getByRole('heading', { name: 'Linked Operational Booking' }),
        ).toBeVisible({ timeout: 20_000 });
        await expect(page.getByText('Converted').first()).toBeVisible();
        await capture(page, '09-converted-enquiry');

        const viewBiltyLink = page.getByRole('link', { name: 'View Bilty' });
        const viewHireLink = page.getByRole('link', {
            name: 'View Lorry Hire',
        });
        await expect(viewBiltyLink).toBeVisible();
        await expect(viewHireLink).toBeVisible();
        const biltyHref = (await viewBiltyLink.getAttribute('href'))!;
        const hireHref = (await viewHireLink.getAttribute('href'))!;
        const lrNumber = (
            await page
                .locator('#linked-documents .font-mono.font-bold')
                .first()
                .innerText()
        ).trim();

        // Scenario 1 Step 20: Open Created Bilty and verify customer freight & payee.
        await page.goto(biltyHref);
        await expect(page.getByText('28,500.00').first()).toBeVisible({
            timeout: 15_000,
        });
        await expect(
            page.getByText('Konkan Transporters').first(),
        ).toBeVisible();
        await capture(page, '10-created-bilty');

        // Scenario 1 Step 21: Open Created Lorry Hire and verify agreed transporter freight.
        await page.goto(hireHref);
        await expect(page.getByText('19,500.00').first()).toBeVisible({
            timeout: 15_000,
        });
        await expect(
            page.getByText('Konkan Transporters').first(),
        ).toBeVisible();
        await capture(page, '11-created-lorry-hire');

        // Scenario 7: Continue Enquiry-generated operational records through Voucher Payment → Delivery → Invoice → Payment.
        await recordVoucherPaymentFromHire(page, hireHref, '3000');
        await markDeliveredFromHire(page, hireHref);
        const invoiceNumber = await createBrokerCustomerInvoice(page, lrNumber);
        expect(invoiceNumber.length).toBeGreaterThan(0);
        await recordBrokerInvoicePayments(page, '5000');

        // Scenario 8 (RBAC in Browser): operator.alpha@demo.test (enquiry.view/create only) cannot finalize or convert.
        const creds = demoCredentials();
        await page.context().clearCookies();
        await loginAs(page, fixture.operator_email, creds.password);
        await page.goto(`/enquiries/${enquiryId}`);
        await expect(
            page.getByRole('heading', { name: enquiryNumber }),
        ).toBeVisible({ timeout: 20_000 });
        await expect(
            page.getByRole('button', { name: 'Request Quotations' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Create Bilty & Lorry Hire' }),
        ).toHaveCount(0);
    });

    test('Scenario 2 & 3 — Direct quotation without prior request & transporter change resets transporter-specific details cleanly', async ({
        page,
    }) => {
        test.setTimeout(240_000);
        await loginAndEnterBrokerBranch(page);

        // Create manual enquiry via UI.
        await page.goto('/enquiries/create');
        await expect(
            page.getByRole('heading', { name: 'Create enquiry' }),
        ).toBeVisible({ timeout: 20_000 });
        await pickRemoteComboboxOption(
            page,
            '#customer_party_id-trigger',
            'Alpha',
        );
        await pickRemoteComboboxOption(
            page,
            '#consignor_party_id-trigger',
            'Alpha',
        );
        await pickRemoteComboboxOption(
            page,
            '#consignee_party_id-trigger',
            'Alpha',
        );

        // Consignor/Consignee masters carry Maharashtra city/state, so create.tsx auto-derives From/To cleanly.
        await expect(page.getByText(/from consignor/i)).toBeVisible();
        await expect(page.getByText(/from consignee/i)).toBeVisible();

        await page.locator('#vehicle_type_id-trigger').click();
        await page
            .getByRole('listbox')
            .last()
            .getByRole('option')
            .first()
            .click();
        await page.locator('#goods_type_id-trigger').click();
        await page
            .getByRole('listbox')
            .last()
            .getByRole('option')
            .first()
            .click();
        await page.locator('#weight_mt').fill('9');
        await page.getByRole('button', { name: 'Save enquiry' }).click();
        await page
            .getByRole('button', { name: /Confirm create|Confirm & Create/i })
            .click();

        await expect(page).toHaveURL(/\/enquiries\/[0-9a-f-]+$/, {
            timeout: 25_000,
        });

        // Scenario 2: Record two direct quotations WITHOUT any prior communication request.
        for (const q of [
            {
                query: 'Beta',
                label: /Demo Beta Transporters/,
                freight: '18000',
            },
            { query: 'Gamma', label: /Demo Gamma Roadlines/, freight: '19000' },
        ]) {
            await page
                .getByRole('button', { name: 'Record Quotation' })
                .first()
                .click();
            const qDialog = page.getByRole('dialog', {
                name: 'Record Transporter Quotation',
            });
            await expect(qDialog).toBeVisible();
            await pickRemoteComboboxOption(
                page,
                '#quotation-transporter-select-trigger',
                q.query,
                q.label,
            );
            await expect(
                page.locator('#quotation-transporter-select-trigger'),
            ).toContainText(q.label);
            await qDialog.locator('#quotation-freight').fill(q.freight);
            await qDialog.locator('#quotation-freight').blur();
            await expect(
                qDialog.getByRole('button', { name: 'Record Quotation' }),
            ).toBeEnabled({ timeout: 10_000 });
            await qDialog
                .getByRole('button', { name: 'Record Quotation' })
                .click();
            await expect(qDialog).toBeHidden({ timeout: 15_000 });
        }

        await expect(page.getByText('Direct Quote').first()).toBeVisible();

        // Finalize Demo Beta Transporters first, enter vehicle + Customer Freight ₹26,000, and Save Details.
        await page
            .locator('#quotations table')
            .last()
            .locator('tr', { hasText: 'Demo Beta Transporters' })
            .getByRole('button', { name: 'Finalize Transporter' })
            .click();
        let finDialog = page.getByRole('dialog');
        await finDialog
            .getByRole('button', { name: 'Review Confirmation' })
            .click();
        await finDialog
            .getByRole('button', { name: 'Confirm Finalize Transporter' })
            .click();
        await expect(finDialog).toBeHidden({ timeout: 15_000 });

        await selectBookingVehicle(page);
        await page.locator('#bd-cust-rate-type-0').selectOption('fixed_amount');
        await page.locator('#bd-cust-rate-0').fill('26000');
        await page.getByRole('button', { name: 'Save Details' }).click();
        await expect(
            page.getByText('Booking details saved.').first(),
        ).toBeVisible({ timeout: 15_000 });

        // Scenario 3: Switch Transporter to Demo Gamma Roadlines with mandatory change remark.
        await page
            .locator('#quotations table')
            .last()
            .locator('tr', { hasText: 'Demo Gamma Roadlines' })
            .getByRole('button', { name: 'Switch Transporter' })
            .click();
        finDialog = page.getByRole('dialog');
        await expect(finDialog).toBeVisible();
        await finDialog
            .locator('#finalize-remark')
            .fill('Beta truck broke down; switching to Gamma');
        await finDialog
            .getByRole('button', { name: 'Review Confirmation' })
            .click();
        await finDialog
            .getByRole('button', { name: 'Confirm Transporter Change' })
            .click();
        await expect(finDialog).toBeHidden({ timeout: 20_000 });

        // Verify obsolete vehicle was invalidated (Vehicle & Driver Pending) while Customer Freight (₹26,000) survived.
        await expect(
            page.getByRole('button', { name: 'Create Bilty & Lorry Hire' }),
        ).toBeDisabled();
        await expect(page.locator('#bd-cust-rate-0')).toHaveValue(
            /^26000(\.00)?$/,
        );
        await expect(page.locator('#bd-hire-rate-0')).toHaveValue(
            /^19000(\.00)?$/,
        );

        // Re-select vehicle and complete combined conversion with new finalized transporter.
        await selectBookingVehicle(page);
        const convertBtn = page.getByRole('button', {
            name: 'Create Bilty & Lorry Hire',
        });
        await expect(convertBtn).toBeEnabled({ timeout: 10_000 });
        await convertBtn.click();
        const convDialog = page.getByRole('dialog');
        await expect(
            convDialog.getByText('Demo Gamma Roadlines').first(),
        ).toBeVisible();
        await convDialog
            .getByRole('button', { name: 'Create Bilty & Lorry Hire' })
            .click();
        await expect(convDialog).toBeHidden({ timeout: 30_000 });
        await expect(page.getByText('Converted').first()).toBeVisible({
            timeout: 20_000,
        });
    });
});
