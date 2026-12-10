<?php

declare(strict_types=1);

/**
 * OwnFleet Parity Batch 4 — Customer Invoicing, GST, Consolidated/Bulk Invoices, TDS & Payments.
 *
 * Covers executable legacy OwnFleet scenarios across:
 * - Unit/Modules/InvoiceManagement/GstCalculatorTest.php (LEG-OWN-00450..00453)
 * - Feature/Api/InvoiceManagementTest.php (LEG-OWN-00790..00794, 00799..00816, 00820..00823)
 * - Feature/Api/BulkInvoiceTest.php (LEG-OWN-00875..00881)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceAuthorizationException;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\CustomerInvoice\UnifiedCustomerInvoiceReadFacade;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceParticularsMode;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\State;
use App\Models\User;
use App\Support\Files\FileScanStatus;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\IndiaGeographySeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new IndiaGeographySeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownFleetInvHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

function ownFleetDeliveredLrForCustomer(array $ctx, Party $customer): LorryReceipt
{
    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $customer]));
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);
    tripCompleteTrip($ctx, $trip->fresh());

    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);

    return $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function ownFleetLegacyFtlCreate(array $ctx, Party $customer, string $lrId, array $overrides = []): BrokerInvoice
{
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

    return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], array_merge([
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lrId],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ], $overrides));
}

test('[LEG-OWN-00450..00453, 00790..00791, 00809] unified FTL invoice applies CGST/SGST vs IGST, RCM freight-only billing, Unregistered/Composition zero GST, and branch GST override', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $rate18 = GstRate::query()->where('rate_percent', '18.000')->where('is_active', true)->first()
        ?? GstRate::query()->create([
            'rate_percent' => '18.000',
            'effective_from' => '2026-04-01',
            'version' => 1,
            'is_active' => true,
        ]);

    $mh = State::query()->where('code', 'MH')->firstOrFail();
    $gj = State::query()->where('code', 'GJ')->firstOrFail();
    $ctx['company']->forceFill([
        'state_id' => $mh->id,
        'state' => $mh->name,
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '27AABCU9603R1ZV',
        'gst_rate_id' => $rate18->id,
        'gst_rate_snapshot' => $rate18->toSnapshot(),
    ])->save();
    $customerMh = tripCreateBillingCustomer($ctx, 'AABCP1111A');
    $customerMh->forceFill(['state_id' => $mh->id, 'state' => $mh->name])->save();
    $lr1 = ownFleetDeliveredLrForCustomer($ctx, $customerMh);
    $invIntra = ownFleetLegacyFtlCreate($ctx, $customerMh, $lr1->id, ['invoice_number' => 'GST-INTRA-1']);
    expect($invIntra->gst_rate_snapshot['supply_type'])->toBe('intra_state')
        ->and($invIntra->gst_rate_snapshot['cgst_amount'])->toBe('1080.00')
        ->and($invIntra->gst_rate_snapshot['sgst_amount'])->toBe('1080.00')
        ->and($invIntra->gst_rate_snapshot['igst_amount'])->toBe('0.00')
        ->and($invIntra->gst_amount)->toBe('2160.00')
        ->and($invIntra->invoice_total)->toBe('14160.00');

    $customerGj = tripCreateBillingCustomer($ctx, 'AABCP2222B');
    $customerGj->forceFill(['state_id' => $gj->id, 'state' => $gj->name])->save();
    $lr2 = ownFleetDeliveredLrForCustomer($ctx, $customerGj);
    $invInter = ownFleetLegacyFtlCreate($ctx, $customerGj, $lr2->id, ['invoice_number' => 'GST-INTER-1']);
    expect($invInter->gst_rate_snapshot['supply_type'])->toBe('inter_state')
        ->and($invInter->gst_rate_snapshot['igst_amount'])->toBe('2160.00')
        ->and($invInter->gst_rate_snapshot['cgst_amount'])->toBe('0.00')
        ->and($invInter->invoice_total)->toBe('14160.00');

    $ctx['branch']->forceFill([
        'gst_mode' => BranchGstMode::Independent,
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Rcm,
        'gstin' => '24AABCU9603R1ZX',
        'gst_rate_id' => $rate18->id,
        'gst_rate_snapshot' => $rate18->toSnapshot(),
    ])->save();
    $customerNoGst = tripCreateBillingCustomer($ctx, 'AABCP3333C');
    $customerNoGst->forceFill(['gstin' => null])->save();
    $lr3 = ownFleetDeliveredLrForCustomer($ctx, $customerNoGst);
    $invRcm = ownFleetLegacyFtlCreate($ctx, $customerNoGst, $lr3->id, ['invoice_number' => 'GST-RCM-1']);
    expect($invRcm->gst_rate_snapshot['tax_liability'])->toBe(TaxLiability::Rcm->value)
        ->and($invRcm->gst_amount)->toBe('2160.00')
        ->and($invRcm->invoice_total)->toBe('12000.00');

    foreach ([GstRegistrationType::Composition, GstRegistrationType::Unregistered] as $idx => $regType) {
        $ctx['branch']->forceFill([
            'gst_mode' => BranchGstMode::Independent,
            'gst_registration_type' => $regType,
            'tax_liability' => TaxLiability::Fcm,
            'gstin' => $regType === GstRegistrationType::Composition ? '27AABCU9603R1ZV' : null,
            'gst_rate_id' => $rate18->id,
            'gst_rate_snapshot' => $rate18->toSnapshot(),
        ])->save();
        $lr = ownFleetDeliveredLrForCustomer($ctx, $customerMh);
        $inv = ownFleetLegacyFtlCreate($ctx, $customerMh, $lr->id, ['invoice_number' => 'GST-EXEMPT-'.$idx]);
        expect($inv->gst_amount)->toBe('0.00')
            ->and($inv->invoice_total)->toBe('12000.00');
    }
});

test('[LEG-OWN-00792..00794, 00799..00808, 00875..00881] consolidated billing, combined particulars, charges lifecycle, edit locks, cancellation unbilling, and HTTP pages', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ftl = app(FtlInvoiceService::class);
    $broker = app(BrokerInvoiceService::class);

    $custA = tripCreateBillingCustomer($ctx, 'AABCP4444D');
    $custB = tripCreateBillingCustomer($ctx, 'AABCP5555E');

    $lrA1 = ownFleetDeliveredLrForCustomer($ctx, $custA);
    $lrA2 = ownFleetDeliveredLrForCustomer($ctx, $custA);
    $lrB1 = ownFleetDeliveredLrForCustomer($ctx, $custB);

    $pendingTrip = tripCreatePendingTrip($ctx);
    $pendingLr = $pendingTrip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($pendingLr, $custA, $ctx);
    expect(fn () => ownFleetLegacyFtlCreate($ctx, $custA, $pendingLr->id))
        ->toThrow(FtlInvoiceConflictException::class);

    $eligibleA = $ftl->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $custA);
    expect($eligibleA->pluck('id')->all())->toContain($lrA1->id, $lrA2->id)
        ->and($eligibleA->pluck('id')->all())->not->toContain($lrB1->id, $pendingLr->id);

    expect(fn () => $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $custA->id,
        'lorry_receipt_ids' => [$lrA1->id, $lrA2->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'CONS-BAD-CHG',
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
        'charges' => [['charge_type' => 'detention', 'description' => '   ', 'amount' => '0']],
    ]))->toThrow(ValidationException::class);

    $consolidated = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $custA->id,
        'lorry_receipt_ids' => [$lrA1->id, $lrA2->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'CONS-1001',
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
        'particulars_mode' => TripInvoiceParticularsMode::CombinedFreight->value,
        'charges' => [['charge_type' => 'detention', 'description' => 'Yard detention', 'amount' => '1000']],
    ]);
    expect($consolidated->lines)->toHaveCount(2)
        ->and($consolidated->particulars_mode)->toBe(TripInvoiceParticularsMode::CombinedFreight->value)
        ->and($consolidated->taxable_total)->toBe('25000.00')
        ->and($consolidated->additional_charges_total)->toBe('1000.00');

    expect(fn () => ownFleetLegacyFtlCreate($ctx, $custB, $lrB1->id, ['invoice_number' => 'CONS-1001']))
        ->toThrow(ValidationException::class);

    $lrIds = $consolidated->lines()->pluck('lorry_receipt_id')->all();
    $updated = $ftl->update($ctx['member'], $consolidated, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => $consolidated->invoice_date?->toDateString() ?? tripCompanyToday($ctx),
        'edit_remark' => 'Updated halting',
        'charges' => [['charge_type' => 'halting', 'description' => 'Overnight halt', 'amount' => '500']],
    ]);
    expect($updated->additional_charges_total)->toBe('500.00');

    $cleared = $ftl->update($ctx['member'], $updated, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => $updated->invoice_date?->toDateString() ?? tripCompanyToday($ctx),
        'edit_remark' => 'Waived charges',
        'charges' => [],
    ]);
    expect($cleared->additional_charges_total)->toBe('0.00');

    $cancelled = $broker->cancel($cleared, $ctx['member'], 'Re-bill individually');
    expect($cancelled->status)->toBe(BrokerInvoiceStatus::Cancelled);
    expect(fn () => $ftl->update($ctx['member'], $cancelled, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => tripCompanyToday($ctx),
        'edit_remark' => 'Blocked on cancelled',
        'charges' => [],
    ]))->toThrow(FtlInvoiceConflictException::class);

    $reEligibleA = $ftl->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $custA);
    expect($reEligibleA->pluck('id')->all())->toContain($lrA1->id, $lrA2->id);

    expect(fn () => $ftl->create($ctx['viewer'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $custA->id,
        'lorry_receipt_ids' => [$lrA1->id, $lrA2->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => 'CONS-VIEWER',
        'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
    ]))->toThrow(FtlInvoiceAuthorizationException::class);

    ownFleetInvHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $custA->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/invoices/ftl/form'));

    ownFleetInvHttpAs($ctx['member'], $ctx);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $custA->id,
        'lorry_receipt_ids' => [$lrA1->id, $lrA2->id],
        'particulars_mode' => TripInvoiceParticularsMode::CombinedFreight->value,
        'invoice_number' => 'CONS-HTTP-2002',
        'suggested_invoice_number' => $suggested,
        'invoice_date' => tripCompanyToday($ctx),
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect(BrokerInvoice::query()->where('company_id', $ctx['company']->id)->where('invoice_number', 'CONS-HTTP-2002')->exists())->toBeTrue();

    ownFleetInvHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.invoices.index', ['source' => 'own_fleet']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/invoices/index'));

    tripActivate($ctx['company'], $ctx['branch']);
    $lrA1Fresh = $lrA1->fresh(['goodsRows']);
    expect(fn () => app(LorryReceiptService::class)->update($lrA1Fresh, $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $lrA1Fresh->vehicle_id,
        'lr_date' => $lrA1Fresh->lr_date->toDateString(),
        'from_station_id' => $lrA1Fresh->from_station_id,
        'to_station_id' => $lrA1Fresh->to_station_id,
        'billing_customer_party_id' => $custA->id,
        'edit_remark' => 'Attempt invoiced LR freight rewrite',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Updated Freight Attempt',
            'package_count' => 1,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 99999,
        ]],
    ]))->toThrow(ValidationException::class);
});

test('[LEG-OWN-00810..00816, 00820..00823] payments, TDS 194C cumulative cap, deductions, signature print, and latest-only soft-delete rules', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ftl = app(FtlInvoiceService::class);
    $broker = app(BrokerInvoiceService::class);
    $facade = app(UnifiedCustomerInvoiceReadFacade::class);

    $sig = StoredFile::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'disk' => 'local',
        'path' => 'companies/inv-sig.png',
        'original_name' => 'inv-sig.png',
        'mime_type' => 'image/png',
        'extension' => 'png',
        'size_bytes' => 128,
        'checksum_sha256' => hash('sha256', 'inv-sig'),
        'scan_status' => FileScanStatus::Available->value,
        'uploaded_by_user_id' => $ctx['owner']->id,
    ]);
    $ctx['company']->forceFill(['signature_file_id' => $sig->id])->save();

    $customer = tripCreateBillingCustomer($ctx, 'AABCP6666F');
    $lr1 = ownFleetDeliveredLrForCustomer($ctx, $customer);
    $lr2 = ownFleetDeliveredLrForCustomer($ctx, $customer);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01 10:00:00'));
    $inv1 = ownFleetLegacyFtlCreate($ctx, $customer, $lr1->id, ['invoice_number' => 'DEL-INV-1']);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-01 10:00:01'));
    $inv2 = ownFleetLegacyFtlCreate($ctx, $customer, $lr2->id, ['invoice_number' => 'DEL-INV-2']);
    CarbonImmutable::setTestNow();

    expect(fn () => $broker->softDelete($inv1, $ctx['member'], 'Not latest invoice'))
        ->toThrow(BrokerConflictException::class);

    $broker->recordPayment($inv1, $ctx['member'], [
        'amount_received' => '5000.00',
        'tds_amount' => '120.00',
        'deduction_amount' => '300.00',
        'deduction_reason' => 'Shortage and early settlement discount',
    ]);
    $inv1Fresh = $inv1->fresh(['payments']);
    expect($inv1Fresh->payment_status)->toBe(BrokerInvoicePaymentStatus::Partial)
        ->and($inv1Fresh->customer_tds_amount)->toBe('120.00');

    $lrIds = $inv1Fresh->lines()->pluck('lorry_receipt_id')->all();
    expect(fn () => $ftl->update($ctx['member'], $inv1Fresh, [
        'lorry_receipt_ids' => $lrIds,
        'invoice_date' => tripCompanyToday($ctx),
        'edit_remark' => 'Blocked after payment',
        'charges' => [['charge_type' => 'detention', 'description' => 'After pay', 'amount' => '100']],
    ]))->toThrow(FtlInvoiceConflictException::class);

    expect(fn () => $broker->recordPayment($inv1Fresh, $ctx['member'], [
        'amount_received' => '100.00',
        'tds_amount' => '-10.00',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $broker->recordPayment($inv1Fresh, $ctx['member'], [
        'amount_received' => '100.00',
        'deduction_amount' => '-5.00',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $broker->recordPayment($inv1Fresh, $ctx['member'], [
        'amount_received' => '0',
        'tds_amount' => '0',
        'deduction_amount' => '0',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $broker->recordPayment($inv1Fresh, $ctx['member'], [
        'amount_received' => '50000.00',
    ]))->toThrow(BrokerConflictException::class);

    expect(fn () => $broker->recordPayment($inv1Fresh, $ctx['member'], [
        'amount_received' => '0',
        'tds_amount' => '12000.00',
    ]))->toThrow(ValidationException::class);

    $broker->softDelete($inv2, $ctx['member'], 'Delete latest unpaid');
    expect(BrokerInvoice::query()->whereKey($inv2->id)->whereNull('deleted_at')->exists())->toBeFalse()
        ->and($facade->search($ctx['member'], $ctx['company'], $ctx['branch'], ['source' => 'own_fleet'], true)->total())->toBe(1);

    expect(fn () => $broker->softDelete($inv1Fresh, $ctx['member'], 'Has payments'))
        ->toThrow(BrokerConflictException::class);

    ownFleetInvHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.show', [$inv1Fresh]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.customer_tds_amount', '120.00')
            ->where('invoice.deduction_total', '300.00'));

    ownFleetInvHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.invoices.print', [$inv1Fresh]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('company.signature_url', fn ($u) => is_string($u) && $u !== ''));
});
