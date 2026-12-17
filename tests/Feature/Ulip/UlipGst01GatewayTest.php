<?php

declare(strict_types=1);

use App\Domains\Ulip\Adapters\Gst\Gst01Adapter;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipConsumerType;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Redis;

beforeEach(function (): void {
    Redis::flushdb();
    config(['ulip.enabled' => true]);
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

test('gst adapter rejects an invalid gstin before a payload is built', function () {
    expect(fn () => app(Gst01Adapter::class)->validate(['gstin' => 'not-a-gstin']))
        ->toThrow(InvalidArgumentException::class);

    $result = app(UlipGateway::class)->execute(
        gstExecutionContext(),
        'GST_01',
        ['gstin' => '  bad  '],
    );

    expect($result->status)->toBe(UlipResultStatus::ValidationRejected)
        ->and($result->wasDispatched)->toBeFalse()
        ->and(UlipApiRequest::query()->where('api_code', 'GST_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('gst adapter sends a lowercase gstin and normalizes a successful registration', function () {
    $adapter = app(Gst01Adapter::class);
    $validated = $adapter->validate(['gstin' => ' 06aaxcs8821m1zf ']);

    expect($adapter->buildPayload($validated))->toBe(['gstin' => '06AAXCS8821M1ZF']);

    $result = app(UlipGateway::class)->execute(
        gstExecutionContext(),
        'GST_01',
        ['gstin' => '06aaxcs8821m1zf'],
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data['gstin'] ?? null)->toBe('06AAXCS8821M1ZF')
        ->and($result->data['legal_name'] ?? null)->toBe('SAVADIKA RETAIL PRIVATE LIMITED')
        ->and($result->data['principal']['city'] ?? null)->toBeNull()
        ->and($result->data['principal']['district'] ?? null)->toBe('Gurugram')
        ->and($result->data['principal']['line'] ?? '')->toContain('CENTRUM PLAZA')
        ->and($result->data['additional'] ?? [])->toHaveCount(1);

    $logged = UlipApiRequest::query()->where('api_code', 'GST_01')->where('was_dispatched', true)->first();
    expect($logged)->not->toBeNull()
        ->and((string) $logged?->request_identifier_masked)->not->toBe('06AAXCS8821M1ZF')
        ->and((string) ($logged?->sanitized_message ?? ''))->not->toContain('Bearer');
});

test('gst adapter classifies a nested record-not-found envelope as no data', function () {
    $result = app(UlipGateway::class)->execute(
        gstExecutionContext(),
        'GST_01',
        ['gstin' => '29ABCDE1234F1Z5'],
    );

    expect($result->status)->toBe(UlipResultStatus::NoData)
        ->and($result->wasDispatched)->toBeTrue()
        ->and($result->data)->toBeNull();
});

test('gst adapter keeps a cancelled registration status', function () {
    $result = app(UlipGateway::class)->execute(
        gstExecutionContext(),
        'GST_01',
        ['gstin' => '07AABCU9603R1ZM'],
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['registration_status'] ?? null)->toBe('Cancelled')
        ->and($result->data['date_of_cancellation'] ?? null)->toBe('01/01/2024');
});

test('gst adapter flags a returned gstin that does not match the request', function () {
    $result = app(UlipGateway::class)->execute(
        gstExecutionContext(),
        'GST_01',
        ['gstin' => '27AAPFU0939F1ZV'],
    );

    expect($result->status)->toBe(UlipResultStatus::Success)
        ->and($result->data['gstin'] ?? null)->toBe('06AAXCS8821M1ZF')
        ->and($result->data['gstin'])->not->toBe('27AAPFU0939F1ZV');
});
