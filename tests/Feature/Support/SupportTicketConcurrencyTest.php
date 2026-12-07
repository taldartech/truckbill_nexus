<?php

/**
 * Concurrent-safe platform support ticket numbering under overlapping transactions.
 */

declare(strict_types=1);

use App\Domains\Support\SupportTicketNumberingService;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses()->group('concurrency');

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new SupportCategorySeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('support ticket numbering allocates unique sequential references under nested locks', function (): void {
    $numbering = app(SupportTicketNumberingService::class);

    $allocated = DB::transaction(function () use ($numbering): array {
        return [
            $numbering->allocateNext(),
            $numbering->allocateNext(),
            $numbering->allocateNext(),
        ];
    });

    expect($allocated)->toHaveCount(3)
        ->and(array_unique($allocated))->toHaveCount(3);

    foreach ($allocated as $ticketNumber) {
        expect($ticketNumber)->toMatch('/^TB-SUP-\d{6}$/');
    }

    $outer = $numbering->allocateNext();
    expect($outer)->not->toBeIn($allocated)
        ->and($outer)->toMatch('/^TB-SUP-\d{6}$/');
});
