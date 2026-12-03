<?php

declare(strict_types=1);

use App\Models\Company;
use App\Models\User;

it('serves official TruckBill branding favicon files in public directory without Laravel red icon', function (): void {
    $svgPath = public_path('favicon.svg');
    expect(is_file($svgPath))->toBeTrue();

    $svg = file_get_contents($svgPath);
    expect($svg)->not->toBeFalse();
    expect($svg)->not->toContain('#FF2D20');
    expect($svg)->toContain('#3ca58b');
    expect($svg)->toContain('#2a9bd7');

    foreach ([
        'favicon.ico',
        'favicon-16x16.png',
        'favicon-32x32.png',
        'apple-touch-icon.png',
        'android-chrome-192x192.png',
        'android-chrome-512x512.png',
        'site.webmanifest',
    ] as $asset) {
        expect(is_file(public_path($asset)))->toBeTrue();
        expect(filesize(public_path($asset)))->toBeGreaterThan(100);
    }
});

it('includes consistent TruckBill favicon links across guest and authenticated shells', function (): void {
    $this->get('/login')
        ->assertOk()
        ->assertSee('/favicon.svg?v=2', false)
        ->assertSee('/favicon-32x32.png?v=2', false)
        ->assertSee('/favicon-16x16.png?v=2', false)
        ->assertSee('/favicon.ico?v=2', false)
        ->assertSee('/apple-touch-icon.png?v=2', false)
        ->assertSee('/site.webmanifest', false);

    $this->get('/forgot-password')
        ->assertOk()
        ->assertSee('/favicon.svg?v=2', false);

    $internal = User::factory()->internal()->create();

    $this->actingAs($internal)
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('/favicon.svg?v=2', false);

    $customer = User::factory()->customer()->create();
    Company::factory()->create(['owner_user_id' => $customer->id]);

    $this->actingAs($customer)
        ->get('/management')
        ->assertOk()
        ->assertSee('/favicon.svg?v=2', false);
});
