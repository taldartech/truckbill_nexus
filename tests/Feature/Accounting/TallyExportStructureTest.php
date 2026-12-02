<?php

declare(strict_types=1);

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Tally\Presenters\TallyAccountGroupExportPresenter;
use App\Domains\Accounting\Tally\TallyNameMapper;
use App\Domains\Accounting\Tally\TallyPrimeTemplates;
use App\Models\Company;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

it('builds tally group xlsx with default template worksheet and headers', function (): void {
    $ctx = brokerWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);
    $company = Company::query()->findOrFail($ctx['company']->id);

    $presenter = new TallyAccountGroupExportPresenter(new TallyNameMapper);
    $result = $presenter->build($company, null);

    expect($result['count'])->toBeGreaterThan(0);

    $path = tempnam(sys_get_temp_dir(), 'tallyxlsx');
    file_put_contents($path, $result['binary']);

    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    $workbook = $zip->getFromName('xl/workbook.xml');
    expect($workbook)->toContain(TallyPrimeTemplates::WORKSHEET_GROUP);

    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    expect($sheet)->toContain('Name');
    expect($sheet)->toContain('Parent Group Name');

    $zip->close();
    @unlink($path);
});

it('denies tally export workspace without tally export permission', function (): void {
    $ctx = brokerWorkspace(['accounting']);
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    $this->get(route('branch.accounting.tally.index'))->assertForbidden();
});

it('allows tally export workspace for owner', function (): void {
    $ctx = brokerWorkspace(['accounting']);
    accountingActAs($ctx, $ctx['owner']);

    $this->get(route('branch.accounting.tally.index'))->assertOk();
});
