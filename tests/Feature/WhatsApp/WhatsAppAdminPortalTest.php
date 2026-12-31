<?php

declare(strict_types=1);

use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Models\WhatsAppTemplateMapping;
use App\Support\Audit\AuditEntry;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    configureWhatsApp();
    $this->seed(RbacSeeder::class);
});

function whatsAppPortalAdmin(bool $superAdmin = true): User
{
    $factory = $superAdmin ? User::factory()->superAdmin() : User::factory()->internal();

    return $factory->create([
        'email_verified_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function portalWhatsAppMessage(Company $company, array $attributes = []): CommunicationDeliveryRequest
{
    $message = new CommunicationDeliveryRequest([
        'company_id' => $company->id,
        'event_code' => 'broker.invoice.issued',
        'channel' => 'whatsapp',
        'status' => 'delivered',
        'dedupe_key' => fake()->uuid(),
        'payload' => ['to_whatsapp' => '+919876543210', 'subject' => 'INV-1'],
        'recipient_snapshot' => ['recipient_name' => 'Ravi'],
        'message_category' => 'UTILITY',
        ...$attributes,
    ]);
    if (isset($attributes['created_at'])) {
        $message->created_at = $attributes['created_at'];
    }
    $message->save();

    return $message;
}

test('the portal does not exist while WhatsApp is off', function (): void {
    config(['whatsapp.enabled' => false]);
    $this->actingAs(whatsAppPortalAdmin());

    foreach (['settings', 'templates', 'history', 'usage'] as $page) {
        $this->get(route('admin.whatsapp.'.$page))->assertNotFound();
    }
    $this->get(route('admin.communication-deliveries.index'))
        ->assertInertia(fn ($page) => $page->where('whatsapp.enabled', false));
});

test('only authorized internal users reach the portal', function (Closure $user, string $method, string $route): void {
    $this->actingAs($user());

    $this->call($method, route($route))->assertForbidden();
    Http::assertNothingSent();
})->with([
    'internal user without a role' => [fn () => whatsAppPortalAdmin(superAdmin: false)],
    'customer' => [fn () => User::factory()->customer()->create(['email_verified_at' => now()])],
])->with([
    'settings' => ['GET', 'admin.whatsapp.settings'],
    'history' => ['GET', 'admin.whatsapp.history'],
    'usage' => ['GET', 'admin.whatsapp.usage'],
    'template sync' => ['POST', 'admin.whatsapp.templates.sync'],
]);

test('testing the connection shows the business number and never a credential', function (): void {
    Http::fake(['graph.facebook.com/v27.0/waba-test/phone_numbers*' => Http::response(['data' => [[
        'id' => 'phone-test', 'display_phone_number' => '+91 98111 00000', 'verified_name' => 'TruckBill', 'quality_rating' => 'GREEN',
    ]]])]);
    $this->actingAs(whatsAppPortalAdmin());

    $this->post(route('admin.whatsapp.test-connection'))->assertRedirect()->assertSessionHas('success');

    $response = $this->get(route('admin.whatsapp.settings'))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/whatsapp/settings')
            ->where('connection.connected', true)
            ->where('connection.display_phone_number', '+91 98111 00000'));
    expect($response->getContent())->not->toContain('token-test')->not->toContain('secret-test')->not->toContain('verify-test');
});

test('a failed connection test explains the problem', function (): void {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Token abc expired']], 401)]);
    $this->actingAs(whatsAppPortalAdmin());

    $this->post(route('admin.whatsapp.test-connection'))
        ->assertSessionHas('error', 'Meta rejected the access token or its permissions.');
});

test('a manager maps an approved template and the change is audited', function (): void {
    $admin = whatsAppPortalAdmin();
    $template = mapWhatsAppTemplate(WhatsAppMessagePurpose::WelcomeMessage);
    WhatsAppTemplateMapping::query()->delete();
    $this->actingAs($admin);

    $this->put(route('admin.whatsapp.mappings.save'), ['purpose' => 'welcome_message', 'template_id' => $template->id])
        ->assertSessionHasNoErrors();

    $mapping = WhatsAppTemplateMapping::query()->sole();
    expect($mapping->whatsapp_template_id)->toBe($template->id)
        ->and($mapping->updated_by_user_id)->toBe($admin->id)
        ->and(AuditEntry::query()->where('subject_type', WhatsAppTemplateMapping::class)->count())->toBe(1);

    $this->delete(route('admin.whatsapp.mappings.remove', $mapping))->assertRedirect();
    expect(WhatsAppTemplateMapping::query()->count())->toBe(0);
});

test('a template that is not approved, not Utility or does not fit is refused', function (array $attributes): void {
    $template = mapWhatsAppTemplate(WhatsAppMessagePurpose::TransportInvoice, $attributes);
    WhatsAppTemplateMapping::query()->delete();
    $this->actingAs(whatsAppPortalAdmin());

    $this->put(route('admin.whatsapp.mappings.save'), ['purpose' => 'transport_invoice', 'template_id' => $template->id])
        ->assertSessionHasErrors('template_id');
    expect(WhatsAppTemplateMapping::query()->count())->toBe(0);
})->with([
    'pending' => [['status' => 'PENDING']],
    'marketing' => [['category' => 'MARKETING']],
    'no document header' => [['header_format' => null]],
    'unknown variable' => [['body_text' => 'Hi {{company_name}} {{secret_price}} ok.']],
]);

test('templates from another business account are not listed', function (): void {
    mapWhatsAppTemplate(WhatsAppMessagePurpose::WelcomeMessage);
    WhatsAppTemplate::query()->create([
        'business_account_id' => 'other', 'name' => 'foreign', 'language' => 'en', 'category' => 'UTILITY',
        'status' => 'APPROVED', 'body_text' => 'x', 'components' => [],
    ]);
    $this->actingAs(whatsAppPortalAdmin());

    $this->get(route('admin.whatsapp.templates'))->assertInertia(fn ($page) => $page->has('templates', 1));
});

test('history masks numbers and filters by company and status', function (): void {
    $alpha = Company::factory()->create(['name' => 'Alpha Roadways']);
    $beta = Company::factory()->create(['name' => 'Beta Carriers']);
    portalWhatsAppMessage($alpha);
    portalWhatsAppMessage($alpha, ['status' => 'failed', 'last_error_message' => 'Undeliverable']);
    portalWhatsAppMessage($beta);
    portalWhatsAppMessage($alpha, ['channel' => 'email']);
    $this->actingAs(whatsAppPortalAdmin());

    $response = $this->get(route('admin.whatsapp.history', ['company' => 'alpha', 'status' => 'failed']))
        ->assertInertia(fn ($page) => $page
            ->has('messages.data', 1)
            ->where('messages.data.0.company_name', 'Alpha Roadways')
            ->where('messages.data.0.problem', 'Undeliverable'));
    expect($response->getContent())->not->toContain('9876543210');
});

test('usage counts messages by company and by date inside the period', function (): void {
    $company = Company::factory()->create(['name' => 'Alpha Roadways']);
    portalWhatsAppMessage($company, ['is_billable' => true]);
    portalWhatsAppMessage($company, ['status' => 'failed']);
    portalWhatsAppMessage($company, ['created_at' => now()->subMonths(2)]);
    $this->actingAs(whatsAppPortalAdmin());

    $this->get(route('admin.whatsapp.usage', ['from' => now()->toDateString(), 'to' => now()->toDateString()]))
        ->assertInertia(fn ($page) => $page
            ->has('byCompany', 1)
            ->where('byCompany.0.label', 'Alpha Roadways')
            ->where('byCompany.0.total', 2)
            ->where('byCompany.0.delivered', 1)
            ->where('byCompany.0.failed', 1)
            ->where('byCompany.0.billable', 1)
            ->has('byDate', 1));
});
