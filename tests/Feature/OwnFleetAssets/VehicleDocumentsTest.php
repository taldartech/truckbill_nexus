<?php

declare(strict_types=1);

use App\Domains\Company\CompanyAccessService;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentReminderService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentReminderLog;
use App\Models\VehicleDocumentType;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('configurable vehicle document types allow non-expiring documents and custom policy configuration', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    /** @var Vehicle $vehicle */
    $vehicle = $ctx['vehicle'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $typeService = app(VehicleDocumentTypeService::class);
    $docService = app(VehicleDocumentService::class);

    $types = $typeService->listForCompany($owner, $company, $branch);
    $rcType = $types->firstWhere('code', 'registration_certificate');
    $insuranceType = $types->firstWhere('code', 'insurance');

    expect($rcType)->not->toBeNull()
        ->and($rcType->is_expiry_applicable)->toBeFalse()
        ->and($rcType->is_number_required)->toBeTrue()
        ->and($insuranceType)->not->toBeNull()
        ->and($insuranceType->is_expiry_required)->toBeTrue();

    // RC does not require an expiry date
    $rcDoc = $docService->register($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $rcType->id,
        'document_number' => 'RC-MH12-9988',
        'issuing_authority' => 'RTO Pune',
        'issue_date' => '2026-01-01',
    ]);
    expect($rcDoc->expiry_date)->toBeNull()
        ->and($rcDoc->derivedStatus(CompanyBusinessClock::now($company)->startOfDay()))->toBe(VehicleDocumentStatus::Valid);

    // Insurance requires expiry date
    expect(fn () => $docService->register($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $insuranceType->id,
        'document_number' => 'POL-1122',
    ]))->toThrow(ValidationException::class);

    // Custom type creation with attachment requirement
    $custom = $typeService->create($owner, $company, $branch, [
        'name' => 'Hazmat Endorsement',
        'is_expiry_applicable' => true,
        'is_expiry_required' => true,
        'is_number_required' => true,
        'is_attachment_required' => true,
        'reminder_days' => [45, 15, 0],
        'compliance_policy' => DocumentCompliancePolicy::Block->value,
    ]);

    expect($custom->normalizedReminderDays())->toBe([45, 15, 0])
        ->and($custom->compliance_policy)->toBe(DocumentCompliancePolicy::Block);

    expect(fn () => $docService->register($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $custom->id,
        'document_number' => 'HAZ-001',
        'expiry_date' => CompanyBusinessClock::now($company)->startOfDay()->addMonths(6)->toDateString(),
    ]))->toThrow(ValidationException::class);
});

test('vehicle document upload, derived statuses, non-destructive renewal, reminders deduplication and storage reconciliation work end-to-end', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    /** @var Vehicle $vehicle */
    $vehicle = $ctx['vehicle'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        [
            'name' => 'National Shield Insurance Co',
            'contact_person' => 'Ramesh Shah',
            'contact_number' => '9820012345',
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $today = CompanyBusinessClock::now($company)->startOfDay();
    $typeService = app(VehicleDocumentTypeService::class);
    $docService = app(VehicleDocumentService::class);
    $reminderService = app(VehicleDocumentReminderService::class);

    $types = $typeService->listForCompany($owner, $company, $branch);
    /** @var VehicleDocumentType $insurance */
    $insurance = $types->firstWhere('code', 'insurance');

    // 1. Register expiring document (15 days remaining) with scanned PDF attachment
    $pdf1 = UploadedFile::fake()->createWithContent('insurance_v1.pdf', "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF");
    $v1 = $docService->register($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $insurance->id,
        'document_number' => 'INS-2026-001',
        'issuing_authority' => 'National Shield',
        'issue_date' => $today->subDays(350)->toDateString(),
        'effective_date' => $today->subDays(350)->toDateString(),
        'expiry_date' => $today->addDays(15)->toDateString(),
        'document_amount' => '24500.00',
        'vendor_party_id' => $vendor->id,
        'payment_status' => 'unpaid',
    ], $pdf1);

    expect($v1->version)->toBe(1)
        ->and($v1->is_current)->toBeTrue()
        ->and($v1->document_attachment_id)->not->toBeNull()
        ->and($v1->derivedStatus($today))->toBe(VehicleDocumentStatus::ExpiringSoon);

    // Reminder dispatch triggers once for 15d lead and deduplicates repeat runs
    $firstRun = $reminderService->dispatchDueForCompany($company, $today);
    $secondRun = $reminderService->dispatchDueForCompany($company, $today);
    expect($firstRun)->toHaveCount(1)
        ->and($firstRun[0]['lead_days'])->toBe(15)
        ->and($secondRun)->toHaveCount(0)
        ->and(VehicleDocumentReminderLog::query()->where('vehicle_document_id', $v1->id)->count())->toBe(1);

    // Mark Renewal Pending
    $pendingDoc = $docService->setRenewalPending($owner, $company, $branch, $v1, true, 'Submitted renewal cheque');
    expect($pendingDoc->derivedStatus($today))->toBe(VehicleDocumentStatus::RenewalPending);

    // 2. Renew non-destructively with new PDF attachment and renewal fee
    $pdf2 = UploadedFile::fake()->createWithContent('insurance_v2.pdf', "%PDF-1.4\n1 0 obj <<>> endobj\n%%EOF");
    $v2 = $docService->renew($owner, $company, $branch, $pendingDoc, [
        'document_number' => 'INS-2027-002',
        'issuing_authority' => 'National Shield',
        'issue_date' => $today->toDateString(),
        'effective_date' => $today->toDateString(),
        'expiry_date' => $today->addDays(365)->toDateString(),
        'document_amount' => '26200.00',
        'vendor_party_id' => $vendor->id,
        'payment_status' => 'unpaid',
        'remarks' => 'Renewed annual policy',
    ], $pdf2);

    $v1Fresh = $v1->fresh();
    expect($v1Fresh->is_current)->toBeFalse()
        ->and($v1Fresh->superseded_at)->not->toBeNull()
        ->and($v1Fresh->derivedStatus($today))->toBe(VehicleDocumentStatus::Superseded)
        ->and($v2->version)->toBe(2)
        ->and($v2->previous_document_id)->toBe($v1->id)
        ->and($v2->root_document_id)->toBe($v1->id)
        ->and($v2->is_current)->toBeTrue()
        ->and($v2->derivedStatus($today))->toBe(VehicleDocumentStatus::Valid);

    // Both historical and new attachments remain safely stored & reconciled
    $reconcile = app(DocumentAttachmentService::class)->reconcileStorage($company);
    expect($reconcile['delta_bytes'])->toBe(0);

    // Version history returns both v2 and v1
    $history = $docService->versionHistory($owner, $company, $branch, $v2);
    expect($history->pluck('version')->all())->toBe([2, 1]);

    // Renewed document has fresh reminder schedule (30d, 15d, 7d, 1d, 0d) with none sent yet
    $schedule = $reminderService->previewSchedule($v2->load('documentType'), $today);
    expect(count($schedule))->toBe(5)
        ->and(collect($schedule)->every(fn (array $item): bool => $item['already_sent'] === false))->toBeTrue();
});

test('document compliance warns without blocking by default and blocks only when type compliance policy is block', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    /** @var Vehicle $vehicle */
    $vehicle = $ctx['vehicle'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);
    $today = CompanyBusinessClock::now($company)->startOfDay();

    $typeService = app(VehicleDocumentTypeService::class);
    $docService = app(VehicleDocumentService::class);
    $types = $typeService->listForCompany($owner, $company, $branch);
    /** @var VehicleDocumentType $puc */
    $puc = $types->firstWhere('code', 'puc');

    // Register expired PUC with default `warn` policy
    $docService->register($owner, $company, $branch, [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $puc->id,
        'document_number' => 'PUC-EXP-1',
        'issue_date' => $today->subDays(200)->toDateString(),
        'expiry_date' => $today->subDays(2)->toDateString(),
    ]);

    // VehicleOptionQuery shows warning while keeping vehicle selectable (not silently blocked!)
    $options = app(VehicleOptionQuery::class)->forBranch($company, $branch, ownerships: [VehicleOwnership::Own], withTripEligibility: true);
    $opt = collect($options)->firstWhere('id', $vehicle->id);
    expect($opt['selectable'])->toBeTrue()
        ->and($opt['document_expired_count'])->toBe(1)
        ->and($opt['document_warnings'])->not->toBeEmpty();

    // LR + Trip succeed under default `warn` policy
    $lr = tripCreateOwnFleetLr($ctx);
    $trip = app(TripService::class)->createFromLorryReceipt($lr, $owner, ['vehicle_id' => $vehicle->id]);
    expect($trip->vehicle_id)->toBe($vehicle->id);

    // Switch PUC compliance policy to `block` and verify new LR/Trip allocation is blocked unless overridden
    $typeService->update($owner, $company, $branch, $puc, ['compliance_policy' => DocumentCompliancePolicy::Block->value], 'Enforce PUC compliance block');

    $optionsBlocked = app(VehicleOptionQuery::class)->forBranch($company, $branch, ownerships: [VehicleOwnership::Own], withTripEligibility: true);
    $optBlocked = collect($optionsBlocked)->firstWhere('id', $vehicle->id);
    expect($optBlocked['selectable'])->toBeFalse()
        ->and($optBlocked['document_blocking_issues'])->not->toBeEmpty();

    expect(fn () => tripCreateOwnFleetLr($ctx))
        ->toThrow(ValidationException::class);
});

test('vehicle document endpoints enforce permissions, market vehicle rejection, tenant isolation, and render Inertia page', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];
    /** @var Vehicle $vehicle */
    $vehicle = $ctx['vehicle'];

    $viewer = rbacBranchPersona($ctx, 'customer.viewer');
    tripGrantMany('customer.viewer', [PermissionCodes::FLEET_DOCUMENT_VIEW]);

    $other = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    /** @var Company $otherCompany */
    $otherCompany = $other['company'];

    // Market vehicle cannot receive OwnFleet asset vehicle documents
    $marketVehicle = Vehicle::query()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'registration_number' => 'MH14XY8888',
        'ownership' => VehicleOwnership::Market,
        'is_active' => true,
    ]);

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);
    $types = app(VehicleDocumentTypeService::class)->listForCompany($owner, $company, $branch);
    $insurance = $types->firstWhere('code', 'insurance');

    expect(fn () => app(VehicleDocumentService::class)->register($owner, $company, $branch, [
        'vehicle_id' => $marketVehicle->id,
        'vehicle_document_type_id' => $insurance->id,
        'expiry_date' => CompanyBusinessClock::now($company)->startOfDay()->addMonths(3)->toDateString(),
    ]))->toThrow(ValidationException::class);

    // Owner loads page and posts via HTTP with real session & workspace context
    accountingActAs($ctx, $owner);

    $this->get('/fleet/documents')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/fleet/documents/index')
            ->where('permissions.can_manage', true)
        );

    accountingActAs($ctx, $owner);
    $this->post('/fleet/documents', [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $insurance->id,
        'document_number' => 'HTTP-INS-99',
        'issue_date' => '2026-12-01',
        'expiry_date' => '2027-12-01',
    ])->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect();

    $doc = VehicleDocument::query()->where('company_id', $company->id)->where('document_number', 'HTTP-INS-99')->firstOrFail();

    // Viewer can view page but cannot mutate
    accountingActAs($ctx, $viewer);
    $this->get('/fleet/documents')->assertOk();

    accountingActAs($ctx, $viewer);
    $this->post('/fleet/documents', [
        'vehicle_id' => $vehicle->id,
        'vehicle_document_type_id' => $insurance->id,
        'expiry_date' => '2027-12-01',
    ])->assertForbidden();

    // Cross-tenant user gets 404/403
    accountingActAs($other, $other['owner']);
    $this->get("/fleet/documents/{$doc->id}/history")->assertNotFound();
});
