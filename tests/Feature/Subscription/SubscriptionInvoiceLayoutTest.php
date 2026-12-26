<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Pdf\HeadlessChromePdfRenderer;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Models\City;
use App\Models\Company;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function () {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @return array{admin: User, owner: User, company: Company, profile: PlatformBillingProfile}
 */
function layoutInvoiceFixture(string $companyState = 'MH'): array
{
    $mh = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN'],
    );
    $gj = State::query()->firstOrCreate(
        ['code' => 'GJ'],
        ['id' => (string) Str::uuid(), 'name' => 'Gujarat', 'gst_code' => '24', 'is_active' => true, 'country_code' => 'IN'],
    );
    $pune = City::query()->firstOrCreate(
        ['state_id' => $mh->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    City::query()->firstOrCreate(
        ['state_id' => $gj->id, 'name_normalized' => 'ahmedabad'],
        ['id' => (string) Str::uuid(), 'name' => 'Ahmedabad', 'is_active' => true],
    );
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );

    $admin = User::factory()->internal()->superAdmin()->create(['password' => Hash::make('secret123')]);
    $profiles = app(PlatformBillingProfileService::class);
    $profiles->updateSubscriptionGstRate($admin, $gst18->id);
    $profile = $profiles->create($admin, [
        'legal_name' => 'TruckBill Layout Supplier Pvt Ltd',
        'pan' => 'AABCT1111A',
        'contact_number' => '9876543210',
        'email' => 'layout@truckbill.test',
        'registered_address' => '12 Layout Road',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411001',
        'gstin' => '27AABCT1111A1Z5',
        'bank_name' => 'HDFC Bank',
        'bank_account_name' => 'TruckBill Layout Supplier Pvt Ltd',
        'bank_account_number' => '1234567890',
        'bank_ifsc' => 'HDFC0001234',
        'website' => 'https://layout.truckbill.test',
        'notes_terms' => 'Layout terms remain snapshot locked.',
    ]);

    $owner = User::factory()->customer()->create(['password' => Hash::make('secret123')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Layout Logistics Pvt Ltd');
    $state = $companyState === 'GJ' ? $gj : $mh;
    $company->forceFill([
        'registered_address' => '44 Customer Street',
        'state_id' => $state->id,
        'state' => $state->name,
        'city' => $companyState === 'GJ' ? 'Ahmedabad' : 'Pune',
        'pin' => $companyState === 'GJ' ? '380001' : '411001',
        'gstin' => $companyState === 'GJ' ? '24AAACL1111A1Z5' : '27AAACL1111A1Z5',
        'pan' => 'AAACL1111A',
        'contact_person' => 'Asha Patil',
        'mobile' => '9000010001',
        'email' => 'owner.layout@truckbill.test',
    ])->save();

    return compact('admin', 'owner', 'company', 'profile');
}

/**
 * @param  list<array<string, mixed>>  $lineItems
 * @param  array<string, mixed>  $quoteOverrides
 */
function layoutApproveInvoice(
    array $fixture,
    string $number,
    bool $interState = false,
    array $lineItems = [],
    array $quoteOverrides = [],
): SubscriptionInvoice {
    $taxable = (string) ($quoteOverrides['taxable_amount'] ?? '1000.00');
    $subtotal = (string) ($quoteOverrides['subtotal_amount'] ?? $taxable);
    $discount = (string) ($quoteOverrides['discount_amount'] ?? '0.00');
    $intentAmount = (string) ($quoteOverrides['intent_amount'] ?? '1180.00');

    $intent = (new PaymentIntentService(new HarnessPaymentGateway))->create(
        $fixture['company'],
        'renewal',
        $intentAmount,
        'layout-'.$number,
    );
    $intent->forceFill([
        'status' => 'paid',
        'verification_status' => 'verified',
        'gateway' => 'direct_payment',
        'gateway_payment_id' => 'pay_'.$number,
        'meta' => [
            'quote' => array_merge([
                'taxable_amount' => $taxable,
                'subtotal_amount' => $subtotal,
                'discount_amount' => $discount,
                'tenure' => 'monthly',
                'service_period_start' => '2026-08-07',
                'service_period_end' => '2026-09-06',
                'included_capacity' => [
                    'included_branches' => 2,
                    'branches_unlimited' => false,
                    'included_seats' => 6,
                    'seats_unlimited' => false,
                    'seats_per_included_branch' => 3,
                    'lr_credits_broker' => 300,
                    'broker_credits_unlimited' => false,
                    'lr_credits_partload' => 0,
                    'partload_credits_unlimited' => false,
                ],
                'gst' => [
                    'gst_rate_percent' => '18.00',
                    'cgst_amount' => $interState ? '0.00' : '90.00',
                    'sgst_amount' => $interState ? '0.00' : '90.00',
                    'igst_amount' => $interState ? '180.00' : '0.00',
                    'total_tax_amount' => '180.00',
                    'is_inter_state' => $interState,
                    'sac_code' => '998314',
                ],
            ], $quoteOverrides),
        ],
    ])->save();

    $invoice = app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment(
        $intent->fresh(),
        $lineItems !== [] ? $lineItems : [[
            'name' => 'TruckBill – Broker Module',
            'description' => 'Monthly subscription charges for TruckBill – Broker',
            'quantity' => 1,
            'amount' => $taxable,
            'sac_code' => '998314',
        ]],
    );

    return app(SubscriptionInvoiceService::class)->approveInvoice(
        $fixture['admin'],
        $invoice,
        $fixture['profile']->id,
        $number,
        CarbonImmutable::now('Asia/Kolkata')->toDateString(),
    );
}

test('approved subscription invoice html follows the sample tax invoice layout', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-07 10:00:00', 'Asia/Kolkata'));
    Carbon::setTestNow(CarbonImmutable::parse('2026-08-07 10:00:00', 'Asia/Kolkata'));
    $fixture = layoutInvoiceFixture('GJ');
    $invoice = layoutApproveInvoice($fixture, 'LAY-52254', interState: true);

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice);

    expect($html)
        ->toContain('TAX INVOICE')
        ->toContain('BILL TO')
        ->toContain('Invoice Number:')
        ->toContain('LAY-52254')
        ->toContain('Invoice Date:')
        ->toContain('August 7, 2026')
        ->toContain('SAC Code:')
        ->toContain('998315')
        ->toContain('Items')
        ->toContain('Quantity')
        ->toContain('Price')
        ->toContain('TruckBill – Broker Module')
        ->toContain('Includes:')
        ->toContain('300 LRs')
        ->toContain('2 branches')
        ->toContain('3 users per branch')
        ->toContain('Valid from 7 August 2026 to 6 September 2026.')
        ->toContain('( GSTIN 27AABCT1111A1Z5 )')
        ->toContain('IGST 18%:')
        ->toContain('₹1,180.00')
        ->toContain('www.truckbill.in')
        ->toContain('Notes / Terms')
        ->toContain('Layout terms remain snapshot locked.')
        ->toContain('Bank Details :')
        ->toContain('A/C No. : 1234567890 || IFSC : HDFC0001234')
        ->toContain('max-height: 120px')
        ->toContain('max-width: 290px')
        ->toContain('object-fit: contain')
        ->not->toContain('max-height: 90px')
        ->not->toContain('max-height: 68px')
        ->not->toContain('max-height: 52px')
        ->not->toContain('IGST 18% (GSTIN')
        ->not->toContain('Payment on')
        ->not->toContain('using a bank payment')
        ->not->toContain('https://layout.truckbill.test')
        ->not->toContain('https://www.truckbill.in')
        ->not->toContain('Fees are payable in advance and non-refundable once activated.')
        ->not->toContain('Payment Due:')
        ->not->toContain('Amount Due (INR)')
        ->not->toContain('998314')
        ->not->toContain('SAC 998315')
        ->not->toContain('Powered by Wave')
        ->not->toContain('Letter of Undertaking')
        ->not->toContain('Grand Total')
        ->not->toContain('Page 1 of 2')
        ->not->toContain('Page 2 of 2');

    expect(strpos($html, 'www.truckbill.in'))->toBeInt()
        ->toBeLessThan((int) strpos($html, 'BILL TO'));

    expect($invoice->fresh()->supplier_snapshot['website'])->toBe('https://layout.truckbill.test')
        ->and($invoice->fresh()->supplier_snapshot['notes_terms'])->toBe('Layout terms remain snapshot locked.')
        ->and($invoice->fresh()->paymentIntent?->status)->toBe('paid')
        ->and($invoice->fresh()->paymentIntent?->amount)->toBe('1180.00');
});

test('approved subscription credit note html uses the sample document layout', function () {
    $fixture = layoutInvoiceFixture();
    $invoice = layoutApproveInvoice($fixture, 'LAY-CN-INV');
    $creditNote = app(SubscriptionInvoiceService::class)->issueCreditNote(
        $fixture['admin'],
        $invoice,
        'Partial billing correction',
        '118.00',
    );

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($creditNote);

    expect($html)
        ->toContain('TAX CREDIT NOTE')
        ->toContain('Credit Note Reason:')
        ->toContain('Partial billing correction')
        ->toContain('BILL TO')
        ->toContain('SAC Code:')
        ->toContain('998315')
        ->not->toContain('Payment on ')
        ->not->toContain('Payment Due:')
        ->not->toContain('Amount Due (INR)');
});

test('intra-state subscription invoice html prints cgst and sgst instead of igst', function () {
    $fixture = layoutInvoiceFixture('MH');
    $invoice = layoutApproveInvoice($fixture, 'LAY-INTRA-1');

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice);

    expect($html)
        ->toContain('( GSTIN 27AABCT1111A1Z5 )')
        ->toContain('CGST 9%:')
        ->toContain('SGST 9%:')
        ->not->toContain('CGST 9% (GSTIN')
        ->not->toContain('SGST 9% (GSTIN')
        ->not->toContain('IGST 18%');
});

test('unapproved subscription invoices cannot be rendered as html', function () {
    $fixture = layoutInvoiceFixture();
    $intent = (new PaymentIntentService(new HarnessPaymentGateway))->create(
        $fixture['company'],
        'renewal',
        '1180.00',
        'layout-pending',
    );
    $intent->forceFill([
        'status' => 'paid',
        'verification_status' => 'verified',
        'gateway_payment_id' => 'pay_layout_pending',
    ])->save();
    $invoice = app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment($intent->fresh());

    expect(fn () => app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice))
        ->toThrow(SubscriptionDomainException::class);
});

test('subscription invoice html escapes customer snapshot names', function () {
    $fixture = layoutInvoiceFixture();
    $intent = (new PaymentIntentService(new HarnessPaymentGateway))->create(
        $fixture['company'],
        'renewal',
        '1180.00',
        'layout-xss',
    );
    $intent->forceFill([
        'status' => 'paid',
        'verification_status' => 'verified',
        'gateway_payment_id' => 'pay_layout_xss',
        'meta' => [
            'quote' => [
                'taxable_amount' => '1000.00',
                'subtotal_amount' => '1000.00',
                'discount_amount' => '0.00',
                'gst' => [
                    'gst_rate_percent' => '18.00',
                    'cgst_amount' => '90.00',
                    'sgst_amount' => '90.00',
                    'igst_amount' => '0.00',
                    'total_tax_amount' => '180.00',
                    'is_inter_state' => false,
                ],
            ],
        ],
    ])->save();
    $invoice = app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment($intent->fresh());
    $snapshot = is_array($invoice->customer_snapshot) ? $invoice->customer_snapshot : [];
    $snapshot['legal_name'] = '<script>alert("xss")</script>';
    $invoice->forceFill(['customer_snapshot' => $snapshot])->save();

    $approved = app(SubscriptionInvoiceService::class)->approveInvoice(
        $fixture['admin'],
        $invoice->fresh(),
        $fixture['profile']->id,
        'LAY-XSS-1',
        CarbonImmutable::now('Asia/Kolkata')->toDateString(),
    );

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($approved);

    expect($html)
        ->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;')
        ->not->toContain('<script>alert("xss")</script>');
});

test('owner preview and html download expose the sample invoice layout', function () {
    $fixture = layoutInvoiceFixture('GJ');
    $invoice = layoutApproveInvoice($fixture, 'LAY-OWNER-1', interState: true);

    $login = $this->post(route('login.store'), [
        'email' => $fixture['owner']->email,
        'password' => 'secret123',
    ]);
    $login->assertRedirect();
    foreach ($login->headers->getCookies() as $cookie) {
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
    enterManagementCompany($fixture['company'])->assertRedirect();

    $this->get(route('owner.companies.subscription.invoices.show', ['company' => $fixture['company'], 'invoice' => $invoice]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/subscription/invoice-preview')
            ->where('document.layout.heading', 'TAX INVOICE')
            ->where('document.layout.invoice_number', 'LAY-OWNER-1')
            ->has('document.layout.items', 1)
        );

    $download = $this->get(route('owner.companies.subscription.invoices.download', ['company' => $fixture['company'], 'invoice' => $invoice]));
    $download->assertOk()
        ->assertSee('BILL TO', false)
        ->assertSee('LAY-OWNER-1', false)
        ->assertSee('SAC Code:', false)
        ->assertSee('998315', false)
        ->assertSee('www.truckbill.in', false)
        ->assertSee('IGST 18%:', false)
        ->assertSee('Layout terms remain snapshot locked.', false)
        ->assertSee('max-height: 120px', false)
        ->assertSee('max-width: 290px', false)
        ->assertDontSee('Amount Due (INR)', false)
        ->assertDontSee('Payment Due:', false)
        ->assertDontSee('Payment on', false)
        ->assertDontSee('https://layout.truckbill.test', false);

    $print = $this->get(route('owner.companies.subscription.invoices.download', ['company' => $fixture['company'], 'invoice' => $invoice, 'print' => 1]));
    $print->assertOk()->assertSee('window.print()', false);

    if (! enableSubscriptionInvoiceChromeInTests()) {
        $this->get(route('owner.companies.subscription.invoices.download', ['company' => $fixture['company'], 'invoice' => $invoice, 'format' => 'pdf']))
            ->assertStatus(503)
            ->assertSee('The subscription invoice PDF could not be generated.', false);

        return;
    }

    $pdf = $this->get(route('owner.companies.subscription.invoices.download', ['company' => $fixture['company'], 'invoice' => $invoice, 'format' => 'pdf']));
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect((string) $pdf->headers->get('content-disposition'))
        ->toContain('attachment')
        ->toContain('LAY-OWNER-1.pdf');
    expect(subscriptionInvoiceChromePdfText((string) $pdf->getContent()))
        ->toContain('LAY-OWNER-1')
        ->toContain('TAX INVOICE')
        ->toContain('SAC Code:')
        ->toContain('www.truckbill.in')
        ->not->toContain('EMAILED')
        ->not->toContain('AMOUNT IN WORDS');
});

test('subscription invoice item names are printed once with a subscription period subtitle', function () {
    $fixture = layoutInvoiceFixture();
    $invoice = layoutApproveInvoice($fixture, 'LAY-ITEMS-1', lineItems: [
        [
            'name' => 'Broker Growth',
            'description' => 'Broker Growth (Yearly (12 months))',
            'quantity' => 1,
            'amount' => '400.00',
            'sac_code' => '998314',
        ],
        [
            'name' => 'Lorry Hire/Voucher',
            'description' => 'Lorry Hire/Voucher (Yearly (12 months))',
            'quantity' => 1,
            'amount' => '300.00',
        ],
        [
            'name' => 'Invoice',
            'description' => 'Invoice x 2 (Yearly (12 months))',
            'quantity' => 2,
            'amount' => '300.00',
        ],
    ]);

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice);
    $presentation = app(SubscriptionInvoiceDocumentService::class)->presentation($invoice);

    expect($invoice->sac_code)->toBe('998315')
        ->and($presentation['layout']['items'][0]['title'])->toBe('Broker Growth')
        ->and($presentation['layout']['items'][0]['subtitle'])->toBe('Yearly Subscription (12 months)')
        ->and($presentation['layout']['items'][1]['title'])->toBe('Lorry Hire/Voucher')
        ->and($presentation['layout']['items'][1]['subtitle'])->toBe('Yearly Subscription (12 months)')
        ->and($presentation['layout']['items'][2]['title'])->toBe('Invoice')
        ->and($presentation['layout']['items'][2]['subtitle'])->toBe('Yearly Subscription (12 months)')
        ->and($html)
        ->toContain('Broker Growth')
        ->toContain('Lorry Hire/Voucher')
        ->toContain('Yearly Subscription (12 months)')
        ->not->toContain('Broker Growth (Yearly (12 months))')
        ->not->toContain('Lorry Hire/Voucher (Yearly (12 months))')
        ->not->toContain('Invoice x 2 (Yearly (12 months))');
});

test('discounted subscription invoice html keeps discount and gst without payment or amount due lines', function () {
    $fixture = layoutInvoiceFixture('MH');
    $invoice = layoutApproveInvoice(
        $fixture,
        'LAY-DISC-1',
        quoteOverrides: [
            'subtotal_amount' => '1200.00',
            'discount_amount' => '200.00',
            'taxable_amount' => '1000.00',
            'intent_amount' => '1180.00',
        ],
    );

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice);

    expect($html)
        ->toContain('Subtotal:')
        ->toContain('Discount:')
        ->toContain('CGST 9%:')
        ->toContain('SGST 9%:')
        ->toContain('Total:')
        ->not->toContain('Payment on')
        ->not->toContain('Payment Due:')
        ->not->toContain('Amount Due (INR)');
});

test('issued historical invoices keep stored sac and flag a review without rewriting the snapshot', function () {
    $fixture = layoutInvoiceFixture();
    $invoice = layoutApproveInvoice($fixture, 'LAY-SAC-HIST');
    $invoice->forceFill(['sac_code' => '998314'])->save();

    $presentation = app(SubscriptionInvoiceDocumentService::class)->presentation($invoice->fresh());
    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice->fresh());

    expect($invoice->fresh()->sac_code)->toBe('998314')
        ->and($presentation['layout']['sac_code'])->toBe('998315')
        ->and($presentation['layout']['stored_sac_code'])->toBe('998314')
        ->and($presentation['layout']['sac_review'])->toContain('Historical SAC 998314')
        ->and($html)
        ->toContain('SAC Code:')
        ->toContain('998315')
        ->not->toContain('Historical SAC 998314')
        ->not->toContain('998314');

    $this->actingAs($fixture['admin'])
        ->get(route('admin.subscription-invoices.show', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/subscription-invoice-show')
            ->where('document.layout.sac_review', 'Historical SAC 998314 differs from current subscription SAC 998315. Issued invoice data was not rewritten.')
        );
});

test('subscription invoice pdf pagination stays on one page for a three item invoice and continues when items overflow', function () {
    $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    if (! is_executable($chrome) && ! is_executable('/usr/bin/google-chrome')) {
        $this->markTestSkipped('Headless Chrome is required to verify subscription invoice PDF pagination.');
    }

    config(['print.chrome_in_tests' => true]);

    $fixture = layoutInvoiceFixture();
    $threeItem = layoutApproveInvoice($fixture, 'LAY-PDF-3', lineItems: [
        ['name' => 'Broker Growth', 'description' => 'Broker Growth (Yearly (12 months))', 'quantity' => 1, 'amount' => '400.00'],
        ['name' => 'Lorry Hire/Voucher', 'description' => 'Lorry Hire/Voucher (Yearly (12 months))', 'quantity' => 1, 'amount' => '300.00'],
        ['name' => 'Invoice', 'description' => 'Invoice (Yearly (12 months))', 'quantity' => 1, 'amount' => '300.00'],
    ]);
    $overflowItems = [];
    for ($i = 1; $i <= 18; $i++) {
        $overflowItems[] = [
            'name' => 'Additional Feature '.$i,
            'description' => 'Additional Feature '.$i.' (Yearly (12 months))',
            'quantity' => 1,
            'amount' => '50.00',
        ];
    }
    $overflow = layoutApproveInvoice($fixture, 'LAY-PDF-MULTI', lineItems: $overflowItems, quoteOverrides: [
        'taxable_amount' => '900.00',
        'subtotal_amount' => '900.00',
        'intent_amount' => '1062.00',
        'gst' => [
            'gst_rate_percent' => '18.00',
            'cgst_amount' => '81.00',
            'sgst_amount' => '81.00',
            'igst_amount' => '0.00',
            'total_tax_amount' => '162.00',
            'is_inter_state' => false,
        ],
    ]);

    $renderer = new HeadlessChromePdfRenderer;
    $threePdf = $renderer->renderHtml(app(SubscriptionInvoiceDocumentService::class)->renderHtml($threeItem));
    $overflowPdf = $renderer->renderHtml(app(SubscriptionInvoiceDocumentService::class)->renderHtml($overflow));

    expect($threePdf)->toBeString()->toStartWith('%PDF')
        ->and($overflowPdf)->toBeString()->toStartWith('%PDF');

    $threePages = subscriptionInvoicePdfPageCount((string) $threePdf);
    $overflowPages = subscriptionInvoicePdfPageCount((string) $overflowPdf);

    expect($threePages)->toBe(1)
        ->and($overflowPages)->toBeGreaterThan(1)
        ->and($overflowPages)->toBeLessThan(5);
});

test('subscription invoice pdf download and email attachment use the approved html layout', function () {
    if (! enableSubscriptionInvoiceChromeInTests()) {
        $this->markTestSkipped('Headless Chrome is required to verify subscription invoice PDF layout.');
    }

    $fixture = layoutInvoiceFixture('GJ');
    $invoice = layoutApproveInvoice($fixture, 'LAY-PDF-LAYOUT', interState: true);
    $this->actingAs($fixture['admin']);

    $download = $this->get(route('admin.subscription-invoices.download', [
        'invoice' => $invoice,
        'format' => 'pdf',
    ]));
    $download->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $pdfText = subscriptionInvoiceChromePdfText((string) $download->getContent());
    expect($pdfText)
        ->toContain('LAY-PDF-LAYOUT')
        ->toContain('TAX INVOICE')
        ->toContain('Invoice Number:')
        ->toContain('Invoice Date:')
        ->toContain('SAC Code:')
        ->toContain('998315')
        ->toContain('www.truckbill.in')
        ->toContain('IGST 18%')
        ->toContain('Notes / Terms')
        ->not->toContain('EMAILED')
        ->not->toContain('APPROVED')
        ->not->toContain('AMOUNT IN WORDS')
        ->not->toContain('Payment Due')
        ->not->toContain('Amount Due');

    $emailPdf = app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($fixture['company']->id, [
        'attachment_subject_type' => 'subscription_invoice',
        'attachment_subject_id' => $invoice->id,
        'subject' => 'LAY-PDF-LAYOUT',
    ]);

    expect($emailPdf)->not->toBeNull()
        ->and($emailPdf['bytes'] ?? '')->toStartWith('%PDF')
        ->and(subscriptionInvoiceChromePdfText((string) ($emailPdf['bytes'] ?? '')))
        ->toContain('LAY-PDF-LAYOUT')
        ->toContain('www.truckbill.in')
        ->not->toContain('EMAILED');
});

test('subscription invoice pdf download fails closed when chrome is unavailable', function () {
    $fixture = layoutInvoiceFixture();
    $invoice = layoutApproveInvoice($fixture, 'LAY-PDF-NOCHROME');
    config([
        'print.chrome_in_tests' => true,
        'print.chrome_binary' => '/tmp/truckbill-missing-chrome-binary',
    ]);
    $this->actingAs($fixture['admin']);

    $download = $this->get(route('admin.subscription-invoices.download', [
        'invoice' => $invoice,
        'format' => 'pdf',
    ]));

    $download->assertStatus(503)
        ->assertSee('The subscription invoice PDF could not be generated.', false);
    expect((string) $download->getContent())
        ->not->toStartWith('%PDF')
        ->not->toContain('EMAILED')
        ->not->toContain('AMOUNT IN WORDS');
});

function subscriptionInvoicePdfPageCount(string $pdfBytes): int
{
    preg_match_all('/\/Type\s*\/Page(?!s)/', $pdfBytes, $matches);

    return count($matches[0]);
}

function enableSubscriptionInvoiceChromeInTests(): bool
{
    $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    if (! is_executable($chrome) && ! is_executable('/usr/bin/google-chrome') && ! is_executable('/usr/bin/chromium')) {
        return false;
    }

    config(['print.chrome_in_tests' => true]);

    return true;
}

function subscriptionInvoiceChromePdfText(string $pdfBytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'tb-invoice-pdf-');
    if ($path === false) {
        return '';
    }

    file_put_contents($path, $pdfBytes);
    $script = 'from pypdf import PdfReader; import sys; reader = PdfReader(sys.argv[1]); print("\\n".join((page.extract_text() or "") for page in reader.pages))';
    $output = shell_exec('python3 -c '.escapeshellarg($script).' '.escapeshellarg($path).' 2>/dev/null');
    @unlink($path);

    return is_string($output) ? $output : '';
}
