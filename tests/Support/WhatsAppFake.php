<?php

declare(strict_types=1);

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\CommunicationConsent;
use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppCompanySetting;
use App\Models\WhatsAppTemplate;
use App\Models\WhatsAppTemplateMapping;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Switch WhatsApp on with fake credentials. Any request that is not faked fails.
 */
function configureWhatsApp(bool $withCredentials = true): void
{
    config([
        // A running dev server would otherwise receive a page render request.
        'inertia.ssr.enabled' => false,
        'whatsapp.enabled' => true,
        'whatsapp.customer_messages_enabled' => true,
        'whatsapp.graph_version' => 'v27.0',
        'whatsapp.business_account_id' => 'waba-test',
        'whatsapp.phone_number_id' => $withCredentials ? 'phone-test' : null,
        'whatsapp.access_token' => $withCredentials ? 'token-test' : null,
        'whatsapp.app_secret' => 'secret-test',
        'whatsapp.webhook_verify_token' => 'verify-test',
    ]);

    Http::preventStrayRequests();
}

/**
 * Create an approved template that uses every variable of the purpose, and map it.
 *
 * @param  array<string, mixed>  $overrides
 */
function mapWhatsAppTemplate(WhatsAppMessagePurpose $purpose, array $overrides = []): WhatsAppTemplate
{
    $body = 'Hello '.implode(', ', array_map(
        static fn (string $variable): string => '{{'.$variable.'}}',
        $purpose->variables(),
    )).'. Thank you.';

    $template = WhatsAppTemplate::query()->create(array_merge([
        'business_account_id' => 'waba-test',
        'meta_template_id' => 'meta-'.$purpose->value,
        'name' => $purpose->value,
        'language' => 'en',
        'category' => 'UTILITY',
        'status' => 'APPROVED',
        'parameter_format' => 'NAMED',
        'header_format' => $purpose->requiresDocument() ? 'DOCUMENT' : null,
        'body_text' => $body,
        'components' => [],
        'synced_at' => now(),
    ], $overrides));

    WhatsAppTemplateMapping::query()->create([
        'purpose' => $purpose,
        'language' => $template->language,
        'whatsapp_template_id' => $template->id,
        'is_active' => true,
    ]);

    return $template;
}

/**
 * @param  list<User>  $authorizedUsers
 */
function enableWhatsAppForCompany(Company $company, array $authorizedUsers = []): WhatsAppCompanySetting
{
    return WhatsAppCompanySetting::query()->updateOrCreate(['company_id' => $company->id], [
        'customer_messages_enabled' => true,
        'alerts_enabled' => true,
        'alert_phone' => '919811100000',
        'authorized_user_ids' => array_map(static fn (User $user): int => (int) $user->id, $authorizedUsers),
        'enabled_purposes' => array_map(
            static fn (WhatsAppMessagePurpose $purpose): string => $purpose->value,
            WhatsAppMessagePurpose::cases(),
        ),
        'authorized_by_user_id' => $company->owner_user_id,
        'authorized_at' => now(),
    ]);
}

function grantWhatsAppConsent(Company $company, string $subjectType, string $subjectId): void
{
    CommunicationConsent::query()->updateOrCreate([
        'company_id' => $company->id,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'channel' => CommunicationChannel::WhatsApp->value,
    ], ['status' => 'granted', 'consented_at' => now(), 'revoked_at' => null]);
}

/**
 * @param  array<string, mixed>  $payload
 */
function postWhatsAppWebhook(TestCase $test, array $payload, string $secret = 'secret-test'): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);

    return $test->call('POST', '/api/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

/**
 * @param  array<string, mixed>  $value
 * @return array<string, mixed>
 */
function whatsAppWebhookPayload(array $value, string $field = 'messages'): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'waba-test',
            'changes' => [[
                'field' => $field,
                'value' => $field === 'messages'
                    ? ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => 'phone-test'], ...$value]
                    : $value,
            ]],
        ]],
    ];
}
