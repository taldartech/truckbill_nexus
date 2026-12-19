<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyBulkUploadService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\City;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Role;
use App\Models\State;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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

test('party bulk upload template download returns xlsx with conditional formatting', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = partyBulkUploadWorkspace();

    partyBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $response = $this->get(route('branch.parties.bulk-upload.template', [
        'roles' => ['customer', 'driver', 'transporter'],
    ]));

    $response->assertOk();
    $this->assertStringContainsString(
        'spreadsheetml.sheet',
        (string) $response->headers->get('content-type'),
    );
    $this->assertStringContainsString(
        'parties_bulk_upload_template.xlsx',
        (string) $response->headers->get('content-disposition'),
    );

    $bytes = $response->getContent();
    expect($bytes)->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'pbx');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $styles = $zip->getFromName('xl/styles.xml');
    $lists = $zip->getFromName('xl/worksheets/sheet3.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    $stateCount = State::query()
        ->where('country_code', 'IN')
        ->where('is_active', true)
        ->count();

    expect($sheet)->toBeString()
        ->and($sheet)->toContain('Party Name')
        ->and($sheet)->toContain('Roles')
        ->and($sheet)->toContain('License Number')
        ->and($sheet)->toContain('Driver Type')
        ->and($sheet)->toContain('Joining Date')
        ->and($sheet)->toContain('Aadhaar')
        ->and($sheet)->toContain('Emergency Contact Name')
        ->and($sheet)->toContain('Monthly Payment Base')
        ->and($sheet)->toContain('conditionalFormatting')
        ->and($sheet)->toContain('TDS Adjustment Remark')
        ->and($sheet)->toContain('SEARCH(&quot;driver&quot;')
        ->and($sheet)->toContain('SEARCH(&quot;transporter&quot;')
        ->and($sheet)->toContain('SEARCH(&quot;customer&quot;')
        ->and($sheet)->toContain('dxfId="0"')
        ->and($sheet)->toContain('dxfId="1"')
        ->and($sheet)->toContain('r="A1" t="inlineStr" s="1"')
        ->and($sheet)->not->toContain('s="2"')
        ->and($sheet)->toContain('A2:A201')
        ->and($sheet)->not->toContain('TRUE()')
        ->and($styles)->toBeString()
        ->and($styles)->toContain('FFFFC7CE')
        ->and($styles)->toContain('FFE0F2FE')
        ->and($sheet)->toContain('Lists!$A$1:$A$3')
        ->and($sheet)->toContain('Lists!$B$1:$B$'.$stateCount)
        ->and($lists)->toBeString()
        ->and($lists)->toContain('Customer')
        ->and($lists)->toContain('Transporter')
        ->and($lists)->toContain('Driver')
        ->and($lists)->not->toContain('Truck Owner')
        ->and($lists)->toContain('Maharashtra')
        ->and($sheet)->toContain('Lists!$C$1:$C$2')
        ->and($lists)->toContain('permanent')
        ->and($lists)->toContain('temporary');
});

test('resolveRolesForRow matches excel blank-roles fallback', function (): void {
    $service = app(PartyBulkUploadService::class);

    expect($service->resolveRolesForRow('transporter', ['customer', 'driver', 'transporter']))
        ->toBe(['transporter'])
        ->and($service->resolveRolesForRow('driver,transporter', ['customer']))
        ->toBe(['driver', 'transporter'])
        ->and($service->resolveRolesForRow('', ['driver', 'transporter', 'customer']))
        ->toBe(['driver', 'transporter', 'customer'])
        ->and($service->resolveRolesForRow('  ', []))
        ->toBe(['customer']);
});

test('party bulk upload imports a valid xlsx row', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $tmp = tempnam(sys_get_temp_dir(), 'pxu');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $headers = ['Party Name', 'Roles', 'State', 'City', 'Mobile'];
    $values = ['Xlsx Party Alpha', 'customer', $geo['state'], $geo['city'], '9829088888'];
    $shared = array_merge($headers, $values);
    $sharedXml = '';
    foreach ($shared as $value) {
        $sharedXml .= '<si><t>'.htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></si>';
    }
    $headerCells = '';
    $valueCells = '';
    foreach ($headers as $i => $header) {
        $col = chr(65 + $i);
        $headerCells .= '<c r="'.$col.'1" t="s"><v>'.$i.'</v></c>';
        $valueCells .= '<c r="'.$col.'2" t="s"><v>'.($i + count($headers)).'</v></c>';
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Parties" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$sharedXml.'</sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">'.$headerCells.'</row><row r="2">'.$valueCells.'</row></sheetData></worksheet>');
    $zip->close();

    $file = new UploadedFile($path, 'parties.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['customer'],
    ]);

    @unlink($path);
    @unlink($tmp);

    $response->assertOk()->assertJson(['success' => true, 'successful' => 1, 'failed' => 0]);
    expect(Party::query()->where('name', 'Xlsx Party Alpha')->exists())->toBeTrue();
});

test('party bulk upload imports a valid row with consignee and customer roles', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = "Party Name,Roles,Address,State,City,Mobile,Email,GST Number,Group,Bilty Charge\n"
        .'Bulk Party Alpha,customer,12 Industrial Area,'.$geo['state'].','.$geo['city'].',9829012345,contact@bulk.test,08AAAAA0000A1Z5,Ignored Group,50.00'."\n";

    $file = UploadedFile::fake()->createWithContent('parties.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['customer'],
    ]);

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

    expect($roles)->toContain(PartyRoleType::Customer->value)
        ->and($roles)->not->toContain(PartyRoleType::Driver->value);
});

test('party bulk upload applies row-level role mandatory fields in one file', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = implode("\n", [
        'Party Name,Roles,Address,State,City,Mobile,Email,PAN Number,GST Number,Driver Type,License Number,License Expiry,PAN Active,Declaration Given,TDS Percentage,Group,Bilty Charge',
        'Customer Only,customer,,'.$geo['state'].','.$geo['city'].',9829011111,,,,,,,,,,,',
        'Driver Only,driver,,'.$geo['state'].','.$geo['city'].',9829022222,,,,permanent,DL-RJ-01,,,,,,',
        'Bad Driver,driver,,'.$geo['state'].','.$geo['city'].',9829033333,,,,permanent,,,,,,,',
        'Transporter Only,transporter,,'.$geo['state'].','.$geo['city'].',9829044444,,ABCDE1234F,,,,,Yes,Yes,,,',
    ])."\n";

    $file = UploadedFile::fake()->createWithContent('mixed-roles.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['customer'],
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(3)
        ->and($response->json('failed'))->toBe(1);

    $errorFields = collect($response->json('errors'))->pluck('field')->all();
    expect($errorFields)->toContain('License Number')
        ->and($errorFields)->not->toContain('PAN Active');

    expect(Party::query()->where('name', 'Customer Only')->exists())->toBeTrue()
        ->and(Party::query()->where('name', 'Driver Only')->exists())->toBeTrue()
        ->and(Party::query()->where('name', 'Transporter Only')->exists())->toBeTrue()
        ->and(Party::query()->where('name', 'Bad Driver')->exists())->toBeFalse();
});

test('party bulk upload reports every mandatory blank and invalid pan on the same row', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = implode("\n", [
        'Party Name,Roles,State,City,Mobile,PAN Number,PAN Active,Declaration Given',
        'Missing Pan Transporter,transporter,'.$geo['state'].',,,9876787898,,,',
        'Bad Pan Transporter,transporter,'.$geo['state'].','.$geo['city'].',8769868976,BADPAN,Yes,Yes',
        'Duplicate Mobile A,customer,'.$geo['state'].','.$geo['city'].',9829012345,,,',
        'Duplicate Mobile B,customer,'.$geo['state'].','.$geo['city'].',9829012345,,,',
    ])."\n";

    $file = UploadedFile::fake()->createWithContent('full-row-validation.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['transporter'],
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(3);

    $errors = collect($response->json('errors'));
    $row2 = $errors->where('row', 2)->pluck('field')->all();
    $row3 = $errors->where('row', 3)->pluck('field')->all();
    $row5 = $errors->where('row', 5)->pluck('message')->all();

    expect($row2)->toContain('City')
        ->toContain('PAN Number')
        ->toContain('PAN Active')
        ->toContain('Declaration Given')
        ->and($row3)->toContain('PAN Number')
        ->and($row5)->toContain('Duplicate Mobile "9829012345" in uploaded file (first seen on row 4).');
});

test('party bulk upload uses UI default roles when Roles cell is blank', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = "Party Name,Roles,Address,State,City,Mobile,Driver Type,License Number,Joining Date,Aadhaar,Driver PAN,Emergency Contact Name,Emergency Contact Mobile,Monthly Payment Base\n"
        .'Blank Roles Driver,,Depot,'.$geo['state'].','.$geo['city'].',9829055555,permanent,DL-BLANK-1,2024-06-01,123412341234,ABCDE1234F,Kin Person,9829066666,15000'."\n";

    $file = UploadedFile::fake()->createWithContent('default-roles.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['driver'],
    ]);

    $response->assertOk()->assertJson(['success' => true, 'successful' => 1, 'failed' => 0]);

    $party = Party::query()->where('name', 'Blank Roles Driver')->first();
    expect($party)->not->toBeNull();

    $roles = PartyRole::query()
        ->where('party_id', $party->id)
        ->whereNull('deactivated_at')
        ->pluck('role')
        ->all();

    expect($roles)->toContain(PartyRoleType::Driver->value);

    $driverRole = PartyRole::query()
        ->where('party_id', $party->id)
        ->where('role', PartyRoleType::Driver->value)
        ->whereNull('deactivated_at')
        ->first();

    expect($driverRole)->not->toBeNull()
        ->and($driverRole->role_attributes['driver_type'] ?? null)->toBe('permanent')
        ->and($driverRole->role_attributes['joining_date'] ?? null)->toBe('2024-06-01')
        ->and($driverRole->role_attributes['aadhaar'] ?? null)->toBe('123412341234')
        ->and($driverRole->role_attributes['pan'] ?? null)->toBe('ABCDE1234F')
        ->and($driverRole->role_attributes['emergency_contact_name'] ?? null)->toBe('Kin Person')
        ->and($driverRole->role_attributes['emergency_contact_mobile'] ?? null)->toBe('9829066666')
        ->and((string) ($driverRole->role_attributes['monthly_payment_base'] ?? ''))->toBe('15000');
});

test('party bulk upload requires tds adjustment remark when transporter tds is filled', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = implode("\n", [
        'Party Name,Roles,Address,State,City,Mobile,PAN Number,PAN Active,Declaration Given,TDS Percentage,TDS Adjustment Remark',
        'Tds Missing Remark,transporter,Yard,'.$geo['state'].','.$geo['city'].',9829066666,ABCDE1234F,Yes,Yes,5,',
        'Tds With Remark,transporter,Yard,'.$geo['state'].','.$geo['city'].',9829077777,ABCDE1234F,Yes,Yes,5,Manual rate agreed',
    ])."\n";

    $file = UploadedFile::fake()->createWithContent('tds-remark.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['transporter'],
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(1);

    $errorFields = collect($response->json('errors'))->pluck('field')->all();
    expect($errorFields)->toContain('TDS Adjustment Remark');

    expect(Party::query()->where('name', 'Tds Missing Remark')->exists())->toBeFalse();

    $party = Party::query()->where('name', 'Tds With Remark')->first();
    expect($party)->not->toBeNull();

    $role = PartyRole::query()
        ->where('party_id', $party->id)
        ->where('role', PartyRoleType::Transporter->value)
        ->whereNull('deactivated_at')
        ->first();

    expect($role)->not->toBeNull()
        ->and($role->role_attributes['tds_override'] ?? null)->toBeTrue()
        ->and((string) ($role->role_attributes['tds_adjustment_remark'] ?? ''))->toBe('Manual rate agreed');
});

test('party bulk upload creates a missing city under an existing state', function (): void {
    $ctx = partloadWorkspace();
    $geo = geographyIdsFor('Rajasthan', 'Udaipur');
    $newCity = 'Bulk City '.Str::upper(Str::random(6));

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = "Party Name,Roles,Address,State,City,Mobile\n"
        .'City Create Party,customer,Yard,'.$geo['state'].','.$newCity.',9829092001'."\n"
        .'Unknown State Party,customer,Yard,NotARealState,'.$newCity.',9829092002'."\n";

    $file = UploadedFile::fake()->createWithContent('create-city.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['customer'],
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(1);

    $errorMessages = collect($response->json('errors'))->pluck('message')->all();
    expect($errorMessages)->toContain('State "NotARealState" was not found in state records.');

    $city = City::query()
        ->where('name', $newCity)
        ->where('is_active', true)
        ->first();
    expect($city)->not->toBeNull();

    $party = Party::query()->where('name', 'City Create Party')->first();
    expect($party)->not->toBeNull()
        ->and($party->city_id)->toBe($city->id)
        ->and($party->state_id)->toBe($city->state_id)
        ->and(Party::query()->where('name', 'Unknown State Party')->exists())->toBeFalse()
        ->and(State::query()->where('name', 'NotARealState')->exists())->toBeFalse();
});

test('party bulk upload allows blank state and city for driver and vendor rows', function (): void {
    $ctx = partloadWorkspace();

    partyBulkUploadActAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $csv = implode("\n", [
        'Party Name,Roles,Contact Person,State,City,Mobile,Driver Type,License Number',
        'Driver No Geo,driver,,,,9829091001,temporary,',
        'Vendor No Geo,general_vendor,Depot Contact,,,9829091002,,',
        'Customer No Geo,customer,,,,9829091003,,',
    ])."\n";

    $file = UploadedFile::fake()->createWithContent('optional-geo.csv', $csv);

    $response = $this->postJson(route('branch.parties.bulk-upload'), [
        'file' => $file,
        'roles' => ['driver'],
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(2)
        ->and($response->json('failed'))->toBe(1);

    $errorFields = collect($response->json('errors'))->where('row', 4)->pluck('field')->all();
    expect($errorFields)->toContain('State')
        ->toContain('City')
        ->and(Party::query()->where('name', 'Driver No Geo')->exists())->toBeTrue()
        ->and(Party::query()->where('name', 'Vendor No Geo')->exists())->toBeTrue()
        ->and(Party::query()->where('name', 'Customer No Geo')->exists())->toBeFalse();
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
