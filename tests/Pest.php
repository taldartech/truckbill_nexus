<?php

use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Models\Branch;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\State;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Database\Seeders\IndiaGeographySeeder;
use Illuminate\Testing\TestResponse;
use Tests\Support\Payments\HarnessPaymentGateway;
use Tests\TestCase;

require_once __DIR__.'/Support/ValidVehicleRegistration.php';
require_once __DIR__.'/Support/Payments/bindsHarnessGateway.php';
require_once __DIR__.'/Support/LeadTrialWorkspaceHelpers.php';
require_once __DIR__.'/Support/PdfTextExtractor.php';
require_once __DIR__.'/Support/UlipHttpFake.php';
require_once __DIR__.'/Support/WhatsAppFake.php';

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)
    ->in('Feature', 'LegacyParity')
    ->beforeEach(function (): void {
        // MySQL CI job does not run Vite build; Inertia HTML responses must not require the manifest.
        $this->withoutVite();

        // Test-scoped payment double only — never registered as an application provider.
        $harness = new HarnessPaymentGateway;
        $this->app->instance(HarnessPaymentGateway::class, $harness);
        $this->app->instance(PaymentGateway::class, $harness);
    });

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * Relative path for an internal named route (context redirect payloads).
 *
 * @param  array<string, mixed>  $parameters
 */
function internalRoute(string $name, array $parameters = []): string
{
    return route($name, $parameters, absolute: false);
}

/**
 * Seed the India State/City masters when the disposable test database is empty.
 */
function ensureIndiaGeography(): void
{
    if (State::query()->where('country_code', 'IN')->count() < 36) {
        test()->seed(IndiaGeographySeeder::class);
    }
}

/**
 * Ensure India geography is seeded and resolve State/City master IDs for address forms.
 *
 * @return array{state_id: string, city_id: string, state: string, city: string}
 */
function geographyIdsFor(string $stateName = 'Maharashtra', string $cityName = 'Mumbai City'): array
{
    ensureIndiaGeography();

    $state = State::query()
        ->where('country_code', 'IN')
        ->where('name', $stateName)
        ->where('is_active', true)
        ->firstOrFail();

    $normalized = City::normalizeName($cityName);
    $city = City::query()
        ->where('state_id', $state->id)
        ->where('is_active', true)
        ->where(function ($query) use ($cityName, $normalized): void {
            $query->where('name', $cityName)
                ->orWhere('name_normalized', $normalized)
                ->orWhere('name_normalized', 'like', $normalized.'%');
        })
        ->orderByRaw('case when name_normalized = ? then 0 when name_normalized like ? then 1 else 2 end', [$normalized, $normalized.'%'])
        ->orderBy('name')
        ->firstOrFail();

    return [
        'state_id' => $state->id,
        'city_id' => $city->id,
        'state' => $state->name,
        'city' => $city->name,
    ];
}

/**
 * Open an Owner Panel company resource. Does not store company in session.
 */
function enterManagementCompany(Company $company, ?string $redirect = null): TestResponse
{
    return test()->post(route('workspace.context.company', ['company' => $company]), [
        'redirect' => $redirect ?? internalRoute('owner.companies.settings', ['company' => $company]),
    ]);
}

/**
 * Establish Branch Panel session context then continue.
 */
function enterBranchWorkspace(Company $company, Branch $branch, ?string $redirect = null): TestResponse
{
    return test()->post(route('workspace.context.branch', [
        'company' => $company,
        'branch' => $branch,
    ]), [
        'redirect' => $redirect ?? internalRoute('dashboard'),
    ]);
}

/**
 * Seed Owner Panel session state without an HTTP round-trip. Company is not stored.
 */
function seedManagementSession(Company $company): void
{
    unset($company);
    test()->withSession([
        WorkspaceSession::VERSION_KEY => 1,
    ]);
}

/**
 * Seed Branch Panel session keys without an HTTP round-trip (for actingAs JSON tests).
 */
function seedBranchSession(Company $company, Branch $branch): void
{
    unset($company);
    test()->withSession([
        WorkspaceSession::BRANCH_KEY => $branch->id,
        WorkspaceSession::VERSION_KEY => 1,
    ]);
}

function ownerParityCompanySettings(Company $company): string
{
    return route('owner.companies.settings', $company);
}

function ownerParityCompanySettingsUpdate(Company $company): string
{
    return route('owner.companies.settings.update', $company);
}

function ownerParityCompanySettingsSignature(Company $company): string
{
    return route('owner.companies.settings.signature', $company);
}

function ownerParityCompanyBranchShow(Company $company, Branch $branch): string
{
    return route('owner.companies.branches.show', ['company' => $company, 'branch' => $branch]);
}

function ownerParityCompanyBranchUpdate(Company $company, Branch $branch): string
{
    return route('owner.companies.branches.update', ['company' => $company, 'branch' => $branch]);
}

function ownerParityCompanyUserShow(Company $company, CompanyMembership $membership): string
{
    return route('owner.companies.users.show', ['company' => $company, 'membership' => $membership]);
}

function loginOwnerPanelCustomer(User $user, string $password = 'owner-secret'): TestResponse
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
