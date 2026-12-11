<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/PartloadHelpers.php';

function partyBulkUploadWorkspace(): array
{
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $company = $workspace->createCompany($owner, 'Bulk Party Co');
    $branch = $company->branches()->firstOrFail();

    $viewer = User::factory()->customer()->create(['password' => Hash::make('viewer-secret')]);
    $viewerMembership = $workspace->addMembership($company, $viewer, 'Join viewer');
    $viewerAssignment = $workspace->assignBranch($viewerMembership, $branch, 'Assign viewer');
    $rbac->assignCustomerBranchRole(
        $owner,
        $viewerMembership,
        $branch,
        $viewerAssignment,
        Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', 'customer.viewer')
            ->firstOrFail(),
        'Grant viewer',
    );

    return compact('owner', 'company', 'branch', 'viewer');
}

function partyBulkUploadActAs(User $user): void
{
    test()->flushSession();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    ensureIndiaGeography();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('party bulk upload template download returns legacy csv headers', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = partyBulkUploadWorkspace();

    partyBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $response = $this->get(route('branch.parties.bulk-upload.template'));

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
    $this->assertStringContainsString(
        'parties_bulk_upload_template.csv',
        (string) $response->headers->get('content-disposition'),
    );

    $content = $response->streamedContent();
    expect($content)->toContain('Party Name')
        ->and($content)->toContain('Bilty Charge');
});

test('party bulk upload imports a valid row with consignee and customer roles', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = "Party Name,Address,State,City,Mobile,Email,GST Number,Group,Bilty Charge\n"
        .'Bulk Party Alpha,12 Industrial Area,'.$geo['state'].','.$geo['city'].',9829012345,contact@bulk.test,08AAAAA0000A1Z5,Ignored Group,50.00'."\n";

    $file = UploadedFile::fake()->createWithContent('parties.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), ['file' => $file]);

    $response->assertOk();
    $response->assertJson([
        'success' => true,
        'successful' => 1,
        'failed' => 0,
        'summary' => [
            'total' => 1,
            'successful' => 1,
            'failed' => 0,
            'skipped' => 0,
        ],
        'errors' => [],
    ]);

    $party = Party::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', 'Bulk Party Alpha')
        ->first();

    expect($party)->not->toBeNull()
        ->and($party->contact_number)->toBe('9829012345')
        ->and($party->gstin)->toBe('08AAAAA0000A1Z5')
        ->and((string) $party->default_bilty_charge)->toBe('50.00');

    $roles = PartyRole::query()
        ->where('party_id', $party->id)
        ->whereNull('deactivated_at')
        ->pluck('role')
        ->all();

    expect($roles)->toContain(PartyRoleType::Consignee->value)
        ->and($roles)->toContain(PartyRoleType::Customer->value);
});

test('party bulk upload reports validation errors for invalid mobile', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = partyBulkUploadWorkspace();
    $geo = geographyIdsFor();

    partyBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $csv = "Party Name,Address,State,City,Mobile,Email,GST Number,Group,Bilty Charge\n"
        .'Invalid Mobile Party,1 Road,'.$geo['state'].','.$geo['city'].',12345,,,,'."\n";

    $file = UploadedFile::fake()->createWithContent('parties.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), ['file' => $file]);

    $response->assertOk();
    $response->assertJson([
        'success' => false,
        'successful' => 0,
        'failed' => 1,
    ]);

    expect($response->json('errors.0.field'))->toBe('Mobile')
        ->and(Party::query()->where('name', 'Invalid Mobile Party')->exists())->toBeFalse();
});

test('party bulk upload is forbidden without create permission', function (): void {
    ['viewer' => $viewer, 'company' => $company, 'branch' => $branch] = partyBulkUploadWorkspace();

    partyBulkUploadActAs($viewer);
    seedBranchSession($company, $branch);

    $file = UploadedFile::fake()->createWithContent('parties.csv', "Party Name\n");

    $this->postJson(route('branch.parties.bulk-upload'), ['file' => $file])
        ->assertForbidden();
});
