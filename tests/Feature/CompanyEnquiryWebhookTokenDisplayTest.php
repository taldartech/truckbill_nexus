<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Enquiry\Webhook\EnquiryWebhookCredentialService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Models\Company;
use App\Models\CompanyEnquiryWebhookCredential;
use App\Models\OwnerCatalogueItem;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    TenantContextHolder::clear();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @return array{owner: User, company: Company, truck: OwnerCatalogueItem, goodsType: OwnerCatalogueItem, packageType: OwnerCatalogueItem}
 */
function webhookTokenDisplayCompany(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Webhook Token Co');

    return [
        'owner' => $owner,
        'company' => $company,
        'truck' => OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $owner->id,
            'catalogue_type' => OwnerCatalogueType::TruckType->value,
            'code' => null,
            'name' => 'Token Truck',
        ]),
        'goodsType' => OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $owner->id,
            'catalogue_type' => OwnerCatalogueType::GoodsType->value,
            'code' => null,
            'name' => 'Token Goods',
        ]),
        'packageType' => OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $owner->id,
            'catalogue_type' => OwnerCatalogueType::PackageType->value,
            'code' => null,
            'name' => 'Token Package',
        ]),
    ];
}

/**
 * @param  array{truck: OwnerCatalogueItem, goodsType: OwnerCatalogueItem, packageType: OwnerCatalogueItem}  $ctx
 * @return array<string, mixed>
 */
function webhookTokenDisplayPayload(array $ctx): array
{
    return [
        'external_reference' => 'web-ref-'.Str::lower(Str::random(8)),
        'customer_name' => 'Website Customer',
        'customer_phone' => '9876501234',
        'customer_email' => 'customer@example.com',
        'pickup_location' => 'Ahmedabad',
        'delivery_location' => 'Jaipur',
        'vehicle_type_id' => $ctx['truck']->id,
        'vehicle_quantity' => 1,
        'expected_loading_date' => '2026-12-15',
        'instructions' => 'Call on arrival',
        'goods' => [
            [
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Tiles',
                'package_count' => 20,
                'actual_weight' => 200,
                'charged_weight' => 220,
            ],
        ],
    ];
}

/**
 * @return array<string, string>
 */
function webhookTokenDisplayHeaders(string $token): array
{
    return [
        'Authorization' => 'Bearer '.$token,
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'Idempotency-Key' => (string) Str::uuid(),
        'X-TruckBill-Timestamp' => (string) time(),
        'X-TruckBill-Nonce' => (string) Str::uuid(),
    ];
}

test('generating a webhook token flashes the plaintext once and hashes it at rest', function () {
    $sa = User::factory()->superAdmin()->create();
    $ctx = webhookTokenDisplayCompany();
    $show = route('admin.companies.show', $ctx['company']);

    $store = $this->actingAs($sa)
        ->from($show)
        ->post(route('admin.companies.enquiry-webhook-credentials.store', $ctx['company']), [
            'label' => 'Production website',
        ]);

    $store->assertRedirect($show)
        ->assertSessionHas('success', 'Enquiry webhook token generated.')
        ->assertSessionHas('enquiry_webhook_plain_token');

    $plainToken = (string) $store->getSession()->get('enquiry_webhook_plain_token');
    $credential = CompanyEnquiryWebhookCredential::query()
        ->where('company_id', $ctx['company']->id)
        ->first();

    expect($plainToken)->toStartWith('tb_enq_')
        ->and($credential)->not->toBeNull()
        ->and($credential?->token_hash)->toBe(app(EnquiryWebhookCredentialService::class)->hashToken($plainToken))
        ->and($credential?->token_hash)->not->toBe($plainToken)
        ->and($credential?->getAttributes())->not->toHaveKey('plain_token');

    $this->actingAs($sa)
        ->get($show)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/companies/show')
            ->where('flash.success', 'Enquiry webhook token generated.')
            ->where('flash.enquiry_webhook_plain_token', $plainToken)
            ->where('enquiry_webhook_endpoint', route('webhooks.enquiries'))
            ->where('enquiry_webhook_credentials.0.token_prefix', substr($plainToken, 0, 12))
            ->missing('enquiry_webhook_credentials.0.token_hash')
            ->missing('enquiry_webhook_credentials.0.plain_token'));

    $this->actingAs($sa)
        ->get($show)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/companies/show')
            ->where('flash.enquiry_webhook_plain_token', null)
            ->where('enquiry_webhook_credentials.0.token_prefix', substr($plainToken, 0, 12)));

    $this->postJson(
        route('webhooks.enquiries'),
        webhookTokenDisplayPayload($ctx),
        webhookTokenDisplayHeaders($plainToken),
    )->assertCreated();
});

test('rotating a webhook token flashes the replacement plaintext once', function () {
    $sa = User::factory()->superAdmin()->create();
    $ctx = webhookTokenDisplayCompany();
    $created = app(EnquiryWebhookCredentialService::class)->create($ctx['company'], $sa, 'rotate-me');
    $show = route('admin.companies.show', $ctx['company']);

    $rotate = $this->actingAs($sa)
        ->from($show)
        ->post(route('admin.companies.enquiry-webhook-credentials.rotate', [$ctx['company'], $created['credential']]));

    $rotate->assertRedirect($show)
        ->assertSessionHas('enquiry_webhook_plain_token');

    $plainToken = (string) $rotate->getSession()->get('enquiry_webhook_plain_token');

    expect($plainToken)->toStartWith('tb_enq_')
        ->and($plainToken)->not->toBe($created['plain_token']);

    $this->actingAs($sa)
        ->get($show)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('flash.enquiry_webhook_plain_token', $plainToken));

    $this->actingAs($sa)
        ->get($show)
        ->assertInertia(fn (Assert $page) => $page
            ->where('flash.enquiry_webhook_plain_token', null));
});

function webhookTokenDisplayLogin(User $user, string $password = 'password'): TestResponse
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    return $response;
}

test('unauthorized users cannot generate or view enquiry webhook tokens', function (string $factoryState) {
    $ctx = webhookTokenDisplayCompany();
    $actor = User::factory()->{$factoryState}()->create([
        'password' => Hash::make('blocked-secret'),
    ]);
    $store = route('admin.companies.enquiry-webhook-credentials.store', $ctx['company']);

    webhookTokenDisplayLogin($actor, 'blocked-secret');

    $this->post($store, ['label' => 'blocked'])
        ->assertForbidden();

    $this->get(route('admin.companies.show', $ctx['company']))
        ->assertForbidden();

    expect(CompanyEnquiryWebhookCredential::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
})->with([
    'customer' => ['customer'],
    'internal' => ['internal'],
]);
