<?php

use App\Support\Presentation\AppFooterPresenter;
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
            ->where('appFooter.help.tickets_url', '/help/tickets')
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
        ->and($share['help']['tickets_url'])->toBe('/help/tickets')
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
