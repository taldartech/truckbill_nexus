<?php

declare(strict_types=1);

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\UlipService;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    config(['ulip.enabled' => true]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function gstExecutionContext(): UlipExecutionContext
{
    return new UlipExecutionContext(
        user: User::factory()->superAdmin()->create(),
        consumerType: UlipConsumerType::InternalAdmin,
        purpose: 'internal_staging_test',
        correlationId: 'gst:'.uniqid('', true),
    );
}

test('gst01 rejects an invalid gstin before a payload is built', function () {
    $result = app(UlipService::class)->gst01(gstExecutionContext(), '  bad  ');

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'GST_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('gst01 sends a lowercase gstin and normalizes a successful registration', function () {
    $result = app(UlipService::class)->gst01(gstExecutionContext(), ' 06aaxcs8821m1zf ');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['gstin'] ?? null)->toBe('06AAXCS8821M1ZF')
        ->and($result->data['legal_name'] ?? null)->toBe('SAVADIKA RETAIL PRIVATE LIMITED')
        ->and($result->data['principal']['city'] ?? null)->toBeNull()
        ->and($result->data['principal']['district'] ?? null)->toBe('Gurugram')
        ->and($result->data['principal']['line'] ?? '')->toContain('CENTRUM PLAZA')
        ->and($result->data['additional'] ?? [])->toHaveCount(1);

    Http::assertSent(function (Request $request): bool {
        if (! str_contains(strtolower($request->url()), '/gst/01')) {
            return true;
        }

        return ($request->data()['gstin'] ?? null) === '06AAXCS8821M1ZF';
    });

    $logged = UlipApiRequest::query()->where('api_code', 'GST_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('06AAXCS8821M1ZF')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('gst01 classifies a nested record-not-found envelope as no data', function () {
    $result = app(UlipService::class)->gst01(gstExecutionContext(), '29ABCDE1234F1Z5');

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('gst01 keeps a cancelled registration status', function () {
    $result = app(UlipService::class)->gst01(gstExecutionContext(), '07AABCU9603R1ZM');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['registration_status'] ?? null)->toBe('Cancelled')
        ->and($result->data['date_of_cancellation'] ?? null)->toBe('01/01/2024');
});

test('gst01 flags a returned gstin that does not match the request', function () {
    $result = app(UlipService::class)->gst01(gstExecutionContext(), '27AAPFU0939F1ZV');

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['gstin'] ?? null)->toBe('06AAXCS8821M1ZF')
        ->and($result->data['gstin'])->not->toBe('27AAPFU0939F1ZV');
});
