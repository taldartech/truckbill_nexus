<?php

declare(strict_types=1);

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\CommunicationProviderUnavailableException;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\Providers\EmailCommunicationProvider;
use App\Domains\Communications\Providers\HttpSmsCommunicationProvider;
use App\Domains\Communications\Providers\MetaWhatsAppCommunicationProvider;
use App\Domains\Communications\Providers\SandboxSmsCommunicationProvider;
use App\Domains\Communications\Providers\SandboxWhatsAppCommunicationProvider;
use App\Domains\Communications\Providers\UnavailableCommunicationProvider;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\CommunicationProviderConfig;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

function makeGrantedConsent(Company $company, string $subjectId, string $channel): void
{
    CompanySubscriptionTrial::query()->firstOrCreate(
        ['company_id' => $company->id],
        [
            'owner_user_id' => $company->owner_user_id,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(13),
            'modules_json' => ['broker'],
        ],
    );

    CommunicationConsent::query()->create([
        'company_id' => $company->id,
        'subject_type' => 'party',
        'subject_id' => $subjectId,
        'channel' => $channel,
        'status' => 'granted',
        'consented_at' => now(),
    ]);
}

function makeInternalSettingsAdmin(): User
{
    app(RbacSeeder::class)->run();

    return User::factory()->internal()->create([
        'is_super_admin' => true,
        'password' => Hash::make('secret'),
        'email_verified_at' => now(),
    ]);
}

test('production environment never uses sandbox sms or whatsapp and consumes zero credits when unconfigured', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    $company = Company::factory()->create();
    makeGrantedConsent($company, 'party-1', 'sms');
    makeGrantedConsent($company, 'party-1', 'whatsapp');

    $credits = app(CommunicationCreditService::class);
    $credits->record($company, CommunicationChannel::Sms, CommunicationCreditEntryType::Included, 10_000_000);
    $credits->record($company, CommunicationChannel::WhatsApp, CommunicationCreditEntryType::Included, 10_000_000);

    $originalEnv = app()->environment();
    $originalMailer = config('mail.default');
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('mail.default', 'log');
    config()->set('communications.allow_sandbox', true); // Even if misconfigured on env, prod must block sandbox!

    try {
        $registry = app(CommunicationProviderRegistry::class);

        expect($registry->sandboxAllowed())->toBeFalse();
        expect($registry->forChannel(CommunicationChannel::Sms))->toBeInstanceOf(UnavailableCommunicationProvider::class);
        expect($registry->forChannel(CommunicationChannel::WhatsApp))->toBeInstanceOf(UnavailableCommunicationProvider::class);
        expect($registry->forChannel(CommunicationChannel::Email))->toBeInstanceOf(UnavailableCommunicationProvider::class);

        expect($registry->channelAvailability(CommunicationChannel::Sms)['available'])->toBeFalse();
        expect($registry->channelAvailability(CommunicationChannel::WhatsApp)['available'])->toBeFalse();

        // Dispatching must fail closed WITHOUT consuming credits or creating delivery requests
        expect(fn () => app(CommunicationDispatchService::class)->queue(
            $company,
            'document.manual_share',
            CommunicationChannel::Sms,
            ['to_mobile' => '9876543210', 'body' => 'Hello'],
            ['subject_type' => 'party', 'subject_id' => 'party-1'],
            creditMicros: 2_000_000,
        ))->toThrow(CommunicationProviderUnavailableException::class);

        expect($credits->availableMicros($company, CommunicationChannel::Sms))->toBe(10_000_000);
        expect(CommunicationDeliveryRequest::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
        config()->set('mail.default', $originalMailer);
    }
});

test('staging and non-opted-in local environments also block sandbox providers', function (): void {
    $originalEnv = app()->environment();
    $registry = app(CommunicationProviderRegistry::class);

    app()->detectEnvironment(static fn (): string => 'staging');
    config()->set('communications.allow_sandbox', true);
    try {
        expect($registry->sandboxAllowed())->toBeFalse();
        expect($registry->forChannel(CommunicationChannel::Sms))->toBeInstanceOf(UnavailableCommunicationProvider::class);
        expect($registry->forChannel(CommunicationChannel::WhatsApp))->toBeInstanceOf(UnavailableCommunicationProvider::class);
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
    }

    app()->detectEnvironment(static fn (): string => 'local');
    config()->set('communications.allow_sandbox', false);
    try {
        expect($registry->sandboxAllowed())->toBeFalse();
        expect($registry->forChannel(CommunicationChannel::Sms))->toBeInstanceOf(UnavailableCommunicationProvider::class);
        expect($registry->forChannel(CommunicationChannel::WhatsApp))->toBeInstanceOf(UnavailableCommunicationProvider::class);
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
    }
});

test('testing environment uses sandbox when live adapters are unconfigured and smtp works in production', function (): void {
    $registry = app(CommunicationProviderRegistry::class);

    expect($registry->sandboxAllowed())->toBeTrue();
    expect($registry->forChannel(CommunicationChannel::Sms))->toBeInstanceOf(SandboxSmsCommunicationProvider::class);
    expect($registry->forChannel(CommunicationChannel::WhatsApp))->toBeInstanceOf(SandboxWhatsAppCommunicationProvider::class);

    $originalEnv = app()->environment();
    $originalMailer = config('mail.default');
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('mail.default', 'smtp');

    try {
        expect($registry->forChannel(CommunicationChannel::Email))->toBeInstanceOf(EmailCommunicationProvider::class);
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
        config()->set('mail.default', $originalMailer);
    }
});

test('live http sms and meta whatsapp adapters work via contract tests and never expose credentials', function (): void {
    Mail::fake();
    $company = Company::factory()->create();

    CommunicationProviderConfig::query()->create([
        'channel' => 'sms',
        'provider_key' => 'http_sms',
        'display_name' => 'HTTP SMS',
        'is_enabled' => true,
        'is_sandbox' => false,
        'provider_account_ref' => 'acct-sms-01',
        'sender_identity' => 'TRKBIL',
        'credentials_encrypted' => [
            'endpoint' => 'https://sms.provider.test/v1/send',
            'api_key' => 'super-secret-sms-key-xyz',
            'sender_id' => 'TRKBIL',
        ],
    ]);

    CommunicationProviderConfig::query()->create([
        'channel' => 'whatsapp',
        'provider_key' => 'meta_whatsapp',
        'display_name' => 'Meta WA',
        'is_enabled' => true,
        'is_sandbox' => false,
        'provider_account_ref' => 'pnid-555',
        'credentials_encrypted' => [
            'graph_base_url' => 'https://graph.facebook.test/v21.0',
            'phone_number_id' => 'pnid-555',
            'access_token' => 'super-secret-meta-token-abc',
            'app_secret' => 'super-secret-meta-app-secret',
        ],
    ]);

    $originalEnv = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        $registry = app(CommunicationProviderRegistry::class);
        $smsProvider = $registry->forChannel(CommunicationChannel::Sms);
        $waProvider = $registry->forChannel(CommunicationChannel::WhatsApp);

        expect($smsProvider)->toBeInstanceOf(HttpSmsCommunicationProvider::class);
        expect($waProvider)->toBeInstanceOf(MetaWhatsAppCommunicationProvider::class);

        Http::fake([
            'sms.provider.test/*' => Http::response(['message_id' => 'sms-live-123'], 202),
            'graph.facebook.test/*' => Http::response(['messages' => [['id' => 'wamid.LIVE123']]], 200),
        ]);

        $smsReq = CommunicationDeliveryRequest::query()->create([
            'company_id' => $company->id,
            'event_code' => 'document.manual_share',
            'channel' => 'sms',
            'status' => 'processing',
            'dedupe_key' => 'live-sms-1',
            'payload' => ['to_mobile' => '9876543210', 'body' => 'LR Ready'],
            'recipient_snapshot' => ['mobile' => '9876543210'],
        ]);

        $smsResult = $smsProvider->dispatch($smsReq, ['to_mobile' => '9876543210', 'body' => 'LR Ready']);
        expect($smsResult->status)->toBe(CommunicationDeliveryStatus::Accepted);
        expect($smsResult->providerKey)->toBe('http_sms');
        expect($smsResult->providerAccountRef)->toBe('acct-sms-01');
        expect($smsResult->providerReference)->toBe('sms-live-123');

        $waReq = CommunicationDeliveryRequest::query()->create([
            'company_id' => $company->id,
            'event_code' => 'document.manual_share',
            'channel' => 'whatsapp',
            'status' => 'processing',
            'dedupe_key' => 'live-wa-1',
            'payload' => ['to_mobile' => '919876543210', 'body' => 'WA Hello'],
            'recipient_snapshot' => ['mobile' => '919876543210'],
        ]);

        $waResult = $waProvider->dispatch($waReq, ['to_mobile' => '919876543210', 'body' => 'WA Hello']);
        expect($waResult->status)->toBe(CommunicationDeliveryStatus::Accepted);
        expect($waResult->providerKey)->toBe('meta_whatsapp');
        expect($waResult->providerAccountRef)->toBe('pnid-555');
        expect($waResult->providerReference)->toBe('wamid.LIVE123');

        // Timeout / network exception marks outcome ambiguous (ReconciliationRequired) instead of silently failing/consuming
        Http::fake(static fn () => throw new ConnectionException('Read timed out'));
        $timeoutResult = $smsProvider->dispatch($smsReq, ['to_mobile' => '9876543210', 'body' => 'Timeout']);
        expect($timeoutResult->status)->toBe(CommunicationDeliveryStatus::ReconciliationRequired);
        expect($timeoutResult->ambiguousOutcome)->toBeTrue();
        expect($timeoutResult->transientFailure)->toBeTrue();
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
    }
});

test('internal admin provider UI manages configs safely without leaking encrypted secrets in props or audits', function (): void {
    $admin = makeInternalSettingsAdmin();
    $unprivilegedCustomer = User::factory()->customer()->create(['email_verified_at' => now()]);
    $this->actingAs($unprivilegedCustomer)
        ->get(route('admin.communication-providers.index'))
        ->assertForbidden();

    $this->actingAs($admin);

    $response = $this->get(route('admin.communication-providers.index'));
    $response->assertOk();

    $this->put(route('admin.communication-providers.update', 'http_sms'), [
        'is_enabled' => true,
        'provider_account_ref' => 'dlt-acct-88',
        'sender_identity' => 'TBILLN',
        'credentials' => [
            'endpoint' => 'https://sms.example.test/send',
            'api_key' => 'top-secret-token-value-999',
            'sender_id' => 'TBILLN',
            'webhook_secret' => 'top-secret-webhook-value-888',
        ],
    ])->assertRedirect(route('admin.communication-providers.index'));

    $page = $this->get(route('admin.communication-providers.index'));
    $page->assertOk();
    $rawContent = (string) $page->getContent();
    expect($rawContent)->not->toContain('top-secret-token-value-999');
    expect($rawContent)->not->toContain('top-secret-webhook-value-888');

    $audit = AuditEntry::query()->where('subject_type', 'communication_provider_config')->latest('id')->first();
    expect($audit)->not->toBeNull();
    $auditJson = json_encode($audit?->after, JSON_THROW_ON_ERROR);
    expect($auditJson)->not->toContain('top-secret-token-value-999');
    expect($auditJson)->not->toContain('top-secret-webhook-value-888');

    // Enabling sandbox provider in production is explicitly rejected
    $originalEnv = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');
    try {
        $this->withSession(['_token' => 'csrf-prod-check'])
            ->put(route('admin.communication-providers.update', 'sandbox_sms'), [
                '_token' => 'csrf-prod-check',
                'is_enabled' => true,
            ])
            ->assertSessionHasErrors('is_enabled');
    } finally {
        app()->detectEnvironment(static fn (): string => $originalEnv);
    }
});
