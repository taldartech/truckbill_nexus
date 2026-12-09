<?php

declare(strict_types=1);

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\InterestedProductModules;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\Onboarding\LeadOnboardingService;
use App\Domains\Subscription\Lifecycle\SubscriptionTrialService;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadOnboardingInvitation;
use App\Models\User;

/**
 * @param  list<string>  $products
 * @return array{
 *     owner: User,
 *     company: Company,
 *     invitation: LeadOnboardingInvitation,
 *     lead: Lead,
 *     trial: CompanySubscriptionTrial
 * }
 */
function leadTrialWorkspace(array $products): array
{
    $sa = User::factory()->superAdmin()->create();
    $email = 'trial.'.uniqid('', true).'@example.com';

    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'Trial Prospect',
        'email' => $email,
        'mobile' => '9876543210',
        'company_name' => 'Trial Co',
        'source' => LeadSource::Referral->value,
        'interested_products' => $products,
    ]);

    $invite = app(LeadOnboardingService::class)->sendInvite($sa, $lead->fresh());
    $token = $invite['plain_token'];

    $otp = test()->postJson(route('api.public.onboarding.otp.send', ['token' => $token]))
        ->json('debug_otp');
    test()->postJson(route('api.public.onboarding.otp.verify', ['token' => $token]), ['otp' => $otp])
        ->assertOk();
    test()->postJson(route('api.public.onboarding.policy', ['token' => $token]), [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertOk();
    test()->postJson(route('api.public.onboarding.password', ['token' => $token]), [
        'password' => 'Owner-Pass!23456',
        'password_confirmation' => 'Owner-Pass!23456',
    ])->assertOk();
    test()->postJson(route('api.public.onboarding.complete', ['token' => $token]))->assertOk();

    $owner = User::query()->where('email', $email)->firstOrFail();
    $company = Company::factory()->create([
        'owner_user_id' => $owner->id,
        'name' => 'First Trial Co '.$email,
    ]);

    $trial = app(SubscriptionTrialService::class)->startFirstCompanyTrial($owner, $company);
    expect($trial)->not->toBeNull()
        ->and($trial?->trialed_modules)->toEqual($products);

    return [
        'owner' => $owner,
        'company' => $company->fresh(),
        'invitation' => $invite['invitation']->fresh(),
        'lead' => $lead->fresh(),
        'trial' => $trial,
    ];
}

/**
 * @return list<list<string>>
 */
function leadTrialCombinations(): array
{
    return [
        [InterestedProduct::Broker->value],
        [InterestedProduct::OwnFleet->value],
        [InterestedProduct::Partload->value],
        [
            InterestedProduct::Broker->value,
            InterestedProduct::OwnFleet->value,
        ],
        [
            InterestedProduct::Broker->value,
            InterestedProduct::Partload->value,
        ],
        [
            InterestedProduct::OwnFleet->value,
            InterestedProduct::Partload->value,
        ],
        InterestedProductModules::SELECTABLE,
    ];
}
