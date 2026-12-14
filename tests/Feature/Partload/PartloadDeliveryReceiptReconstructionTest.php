<?php

use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\GstRate;
use App\Models\PartloadDeliveryReceipt;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    config(['auth.customer_session_test_claim' => true]);
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('collects to pay freight on the delivery receipt and leaves the bilty undelivered', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $line = partloadDeliveryInwardLine($ctx, $lr);
    $cash = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'DR Counter Cash',
        'is_active' => true,
    ]);

    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $line->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'freight' => '1500.00',
        'demurrage' => '25.00',
    ]);

    expect($dr->dr_number)->not->toBe('')
        ->and($dr->status)->toBe('posted')
        ->and($dr->consignee_party_id)->toBe($lr->consignee_party_id)
        ->and((string) $dr->freight)->toBe('1500.00')
        ->and((string) $dr->final_amount)->toBe('1525.00')
        ->and($lr->fresh()->status)->not->toBe(LrStatus::Delivered)
        ->and($lr->fresh()->delivered_at)->toBeNull()
        ->and((string) $line->fresh()->packages)->not->toBe('');
});

it('rejects a second collection of paid, to be billed, and foc freight', function (): void {
    $ctx = partloadWorkspace(['accounting']);
    $service = app(PartloadDeliveryReceiptService::class);

    foreach ([
        [PartloadFreightPaymentTerm::Paid, 'Paid freight was collected at booking'],
        [PartloadFreightPaymentTerm::ToBeBilled, 'customer invoice'],
        [PartloadFreightPaymentTerm::Foc, 'FOC freight is not collected'],
    ] as [$term, $fragment]) {
        $lr = partloadCreateBilty($ctx, $term);
        $line = partloadDeliveryInwardLine($ctx, $lr);

        try {
            $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
                'lorry_receipt_id' => $lr->id,
                'partload_inward_line_id' => $line->id,
                'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
                'payment_due_from_party_id' => $ctx['customer']->id,
                'freight' => '1500.00',
            ]);
            $this->fail('Expected freight collection to be rejected.');
        } catch (ValidationException $e) {
            expect($e->errors()['freight'][0])->toContain($fragment);
        }
    }

    $paid = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $paidLine = partloadDeliveryInwardLine($ctx, $paid);
    $dr = $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $paid->id,
        'partload_inward_line_id' => $paidLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '0.00',
        'demurrage' => '40.00',
    ]);

    expect((string) $dr->freight)->toBe('0.00')
        ->and((string) $dr->final_amount)->toBe('40.00');

    $link = AccountingPostingLink::query()
        ->where('source_type', PartloadDeliveryReceipt::class)
        ->where('source_id', $dr->id)
        ->where('posting_purpose', 'partload_delivery_receipt')
        ->where('status', 'posted')
        ->first();

    if ($link !== null) {
        $voucher = AccountingVoucher::query()->findOrFail($link->accounting_voucher_id);
        expect((string) $voucher->total_debit)->toBe('40.00');
    }
});

it('offers only pending delivery inward lines and keeps the consignee from that gr', function (): void {
    $ctx = partloadWorkspace();
    $delivery = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $forward = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challan = partloadMoveChallanInProgress($ctx, app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$delivery->id, $forward->id],
    ]));
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [
            ['lorry_receipt_id' => $delivery->id, 'disposition' => PartloadInwardDisposition::Delivery->value],
            ['lorry_receipt_id' => $forward->id, 'disposition' => PartloadInwardDisposition::Forward->value],
        ],
    ]);
    $deliveryLine = $inward->lines->firstWhere('lorry_receipt_id', $delivery->id);
    $forwardLine = $inward->lines->firstWhere('lorry_receipt_id', $forward->id);
    $deliveryLine->forceFill(['private_marka' => 'Blue mark'])->save();

    $service = app(PartloadDeliveryReceiptService::class);
    $sources = $service->grSources($ctx['company'], $ctx['branch']);
    $keys = collect($sources)->pluck('key')->all();

    expect($keys)->toContain('inward:'.$deliveryLine->id)
        ->and($keys)->not->toContain('inward:'.$forwardLine->id);

    $lookup = $service->grLookup($ctx['company'], $ctx['branch'], 'inward:'.$deliveryLine->id);
    expect($lookup['consignee_party_id'])->toBe($delivery->consignee_party_id)
        ->and($lookup['haste'])->toBe($delivery->consignee?->name)
        ->and($lookup['freight_collectable'])->toBeTrue()
        ->and($lookup['packages'])->toBe((string) $deliveryLine->packages);

    $forwardLine->forceFill([
        'disposition' => PartloadInwardDisposition::Delivery,
        'status' => PartloadInwardLineStatus::Challaned,
    ])->save();

    expect(fn () => $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $forward->id,
        'partload_inward_line_id' => $forwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '10.00',
    ]))->toThrow(PartloadConflictException::class);
});

it('requires a cash account for cash and a bank account for bank', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $line = partloadDeliveryInwardLine($ctx, $lr);
    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
        'name' => 'DR Bank',
        'is_active' => true,
    ]);
    $service = app(PartloadDeliveryReceiptService::class);

    try {
        $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
            'lorry_receipt_id' => $lr->id,
            'partload_inward_line_id' => $line->id,
            'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
            'bank_cash_account_id' => $bank->id,
            'freight' => '10.00',
        ]);
        $this->fail('Expected a cash account.');
    } catch (ValidationException $e) {
        expect($e->errors()['bank_cash_account_id'][0])->toContain('cash account');
    }

    try {
        $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
            'lorry_receipt_id' => $lr->id,
            'partload_inward_line_id' => $line->id,
            'payment_mode' => PartloadDeliveryPaymentMode::Bank->value,
            'freight' => '10.00',
        ]);
        $this->fail('Expected a bank account.');
    } catch (ValidationException $e) {
        expect($e->errors()['bank_cash_account_id'][0])->toContain('Bank account');
    }
});

it('adds transporter gst to the payable total and keeps consignee gst out of it', function (): void {
    $ctx = partloadWorkspace();
    $rate = GstRate::query()->create([
        'code' => 'DR12',
        'label' => 'DR GST 12%',
        'rate_percent' => '12.0000',
        'effective_from' => '2020-01-01',
        'is_active' => true,
    ]);
    $gst = [
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '23AGIPD3853A1Z1',
        'gst_rate_id' => $rate->id,
        'gst_rate_snapshot' => $rate->toSnapshot(),
        'gst_exemption_limit' => '0.00',
    ];
    $ctx['company']->forceFill($gst)->save();
    $ctx['branch']->forceFill([...$gst, 'gst_mode' => 'independent'])->save();
    $lr = partloadCreateBilty($ctx);
    $line = partloadDeliveryInwardLine($ctx, $lr);
    $cash = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'GST Cash',
        'is_active' => true,
    ]);
    $service = app(PartloadDeliveryReceiptService::class);

    $transporter = $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $line->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'freight' => '1000.00',
        'delivery_charge' => '100.00',
        'gst_on' => 'delivery_charge',
        'gst_pay_by' => 'Transporter',
        'recompute_gst_from_config' => true,
    ]);

    expect((string) $transporter->gst_on)->toBe('delivery_charge')
        ->and((string) $transporter->gst_amount)->toBe('12.00')
        ->and((string) $transporter->final_amount)->toBe('1112.00');

    $second = partloadCreateBilty($ctx);
    $secondLine = partloadDeliveryInwardLine($ctx, $second);
    $consignee = $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $second->id,
        'partload_inward_line_id' => $secondLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'freight' => '1000.00',
        'delivery_charge' => '100.00',
        'gst_on' => 'other_charges',
        'gst_pay_by' => 'Consignee',
        'recompute_gst_from_config' => true,
    ]);

    expect((string) $consignee->gst_on)->toBe('delivery_charge')
        ->and((string) $consignee->gst_amount)->toBe('12.00')
        ->and((string) $consignee->final_amount)->toBe('1100.00')
        ->and($transporter->dr_number)->not->toBe($consignee->dr_number);
});

it('prints the delivery receipt with a gate pass for the same number', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $line = partloadDeliveryInwardLine($ctx, $lr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $line->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '1500.00',
        'cartage_charge' => '15.00',
    ]);

    partloadActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.delivery-receipts.print', $dr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/delivery-receipts/print')
            ->where('deliveryReceipt.dr_number', $dr->dr_number)
            ->where('deliveryReceipt.consignee_name', $ctx['customer']->name)
            ->where('deliveryReceipt.basis_of_booking', 'To Pay')
            ->where('deliveryReceipt.collection_timing', 'To Pay freight is collected on this Delivery Receipt.')
            ->where('deliveryReceipt.lr.lr_number', $lr->lr_number)
            ->where('deliveryReceipt.lr.packages', 5)
            ->has('deliveryReceipt.cartage_charge')
        );
});

it('stores and updates an external inward delivery gr over http without a lorry receipt', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);
    $deliveryLine = $inward->lines->first(
        fn ($line) => $line->disposition === PartloadInwardDisposition::Delivery
            && $line->lorry_receipt_id === null
    );
    expect($deliveryLine)->not->toBeNull();

    partloadActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.partload.delivery-receipts.store'), [
        'partload_inward_line_id' => $deliveryLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '500.00',
        'demurrage' => '25.00',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $dr = PartloadDeliveryReceipt::query()->latest('created_at')->firstOrFail();
    expect($dr->lorry_receipt_id)->toBeNull()
        ->and($dr->partload_inward_line_id)->toBe($deliveryLine->id)
        ->and((string) $dr->final_amount)->toBe('525.00');

    $updated = app(PartloadDeliveryReceiptService::class)->update($dr, $ctx['member'], [
        'dr_date' => $dr->dr_date?->toDateString(),
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '500.00',
        'demurrage' => '40.00',
        'edit_remark' => 'Adjusted demurrage on external GR',
    ]);

    expect((string) $updated->final_amount)->toBe('540.00')
        ->and($updated->lorry_receipt_id)->toBeNull();

    partloadActAsBranch($ctx, $ctx['member']);
    $this->put(route('branch.partload.delivery-receipts.update', $updated), [
        'dr_date' => $updated->dr_date?->toDateString(),
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '500.00',
        'demurrage' => '55.00',
        'edit_remark' => 'HTTP update on external GR',
    ])->assertSessionHasNoErrors()
        ->assertRedirect(route('branch.partload.delivery-receipts.show', $updated));

    expect((string) $updated->fresh()->final_amount)->toBe('555.00');
});

it('returns the inward line to eligible gr sources after delete', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $line = partloadDeliveryInwardLine($ctx, $lr);
    $service = app(PartloadDeliveryReceiptService::class);

    $dr = $service->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $line->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '100.00',
    ]);

    $key = 'inward:'.$line->id;
    expect(collect($service->grSources($ctx['company'], $ctx['branch']))->pluck('key'))
        ->not->toContain($key);

    $service->delete($dr, $ctx['member'], 'Wrong GR selected');

    expect(collect($service->grSources($ctx['company'], $ctx['branch']))->pluck('key'))
        ->toContain($key);
});
