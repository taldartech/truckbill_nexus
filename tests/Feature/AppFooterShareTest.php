<?php

require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Role;
use App\Models\User;
use App\Support\Presentation\AppFooterPresenter;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

test('login page shares centralized footer branding links contacts copyright and version', function () {
    Config::set('app.version', '2.4.1');

    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('auth/login')
            ->where('appFooter.product_name', 'TruckBill')
            ->where('appFooter.company_name', 'Fleetezee Private Limited')
            ->where('appFooter.privacy_url', 'https://www.truckbill.in/policies/privacy-policy.html')
            ->where('appFooter.terms_url', 'https://www.truckbill.in/policies/terms-and-conditions.html')
            ->where('appFooter.copyright_year', (int) now()->timezone(config('app.timezone'))->year)
            ->where('appFooter.version', '2.4.1')
            ->where('appFooter.version_label', 'v2.4.1')
            ->where('appFooter.help.tickets_url', null)
            ->where('appFooter.contact.email', 'support@truckbill.in')
            ->where('appFooter.contact.phones.0.display', '+91 97844 51256')
            ->where('appFooter.contact.phones.1.display', '+91 97849 46004')
            ->where('appFooter.contact.working_hours', 'Mon – Sat: 10:00 AM – 7:00 PM IST'));
});

test('footer presenter strips a leading v from the configured application version', function () {
    Config::set('app.version', 'v3.0.0');

    $share = app(AppFooterPresenter::class)->share(Request::create('/'));

    expect($share['version'])->toBe('3.0.0')
        ->and($share['version_label'])->toBe('v3.0.0')
        ->and($share['help']['tickets_url'])->toBeNull()
        ->and($share['contact']['email'])->toBe('support@truckbill.in')
        ->and($share['contact']['phones'][0]['display'])->toBe('+91 97844 51256')
        ->and($share['contact']['phones'][0]['tel'])->toBe('+919784451256')
        ->and($share['contact']['phones'][1]['display'])->toBe('+91 97849 46004')
        ->and($share['contact']['phones'][1]['tel'])->toBe('+919784946004');
})->group('no-db');

test('footer presenter uses configured primary and secondary contact phones', function () {
    Config::set('app-footer.contact.primary_phone', '+91 90000 00001');
    Config::set('app-footer.contact.secondary_phone', '+91 90000 00002');

    $share = app(AppFooterPresenter::class)->share(Request::create('/'));

    expect($share['contact']['phones'])->toBe([
        ['display' => '+91 90000 00001', 'tel' => '+919000000001'],
        ['display' => '+91 90000 00002', 'tel' => '+919000000002'],
    ]);
})->group('no-db');

test('owner panel footer help opens owner tickets', function () {
    $owner = User::factory()->customer()->create();
    app(CompanyWorkspaceService::class)->createCompany($owner, 'Footer Help Co');

    $this->actingAs($owner)
        ->get(route('owner.support.tickets.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('appFooter.help.tickets_url', '/help/tickets'));
});

test('branch panel footer help opens branch tickets', function () {
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Footer Branch Co');
    $branch = $company->branches()->firstOrFail();

    $this->actingAs($owner);
    seedBranchSession($company, $branch);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('appFooter.help.tickets_url', '/support/tickets'));
});

test('branch panel footer help is hidden without support view permission', function () {
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Footer Help Denied Co');
    $branch = $company->branches()->firstOrFail();
    $member = rbacCustomBranchPersona(
        ['owner' => $owner, 'company' => $company, 'branch' => $branch],
        'customer.footer.no_support',
        'Footer No Support',
        [PermissionCodes::PLATFORM_VIEW],
    );

    $this->actingAs($member);
    seedBranchSession($company, $branch);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('appFooter.help.tickets_url', null));
});

test('footer help is hidden for a customer who does not own a company', function () {
    $member = User::factory()->customer()->create();

    $this->actingAs($member)
        ->followingRedirects()
        ->get(route('workspace.landing'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('appFooter.help.tickets_url', null));
});

test('footer help is hidden for an internal user without support permission', function () {
    (new RbacSeeder)->run();
    $superAdmin = User::factory()->superAdmin()->create();
    $sales = User::factory()->internal()->create();
    app(RoleAssignmentService::class)->assignInternalRole(
        $superAdmin,
        $sales,
        Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail(),
        'Footer help check',
    );

    $this->actingAs($sales)
        ->followingRedirects()
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('appFooter.help.tickets_url', null));
});

test('footer policy links reject a non-https address', function () {
    Config::set('app-footer.privacy_url', 'javascript:alert(1)');

    $share = app(AppFooterPresenter::class)->share(Request::create('/'));

    expect($share['privacy_url'])->toBe('https://www.truckbill.in/policies/privacy-policy.html');
})->group('no-db');
