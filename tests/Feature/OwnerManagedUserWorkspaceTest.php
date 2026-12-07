<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
});

test('owner can update managed user profile with remark and leave password blank to preserve existing password', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Workspace Co');
    $member = User::factory()->customer()->create([
        'name' => 'Before Name',
        'password' => Hash::make('original-member-pass'),
        'email_verified_at' => now(),
    ]);
    $passwordHashBefore = $member->getAuthPassword();
    $workspace->addMembership($company, $member, 'Join');

    loginOwnerPanelCustomer($owner);
    $this->withoutMiddleware(EnsureEmailIsVerified::class);

    $this->post(route('owner.users.manage.profile', ['user' => $member]), [
        'name' => 'After Name',
        'remark' => 'Owner corrected display name',
    ])->assertRedirect(route('owner.users.manage', ['user' => $member]));

    expect($member->fresh()->name)->toBe('After Name')
        ->and($member->fresh()->getAuthPassword())->toBe($passwordHashBefore)
        ->and(Hash::check('original-member-pass', (string) $member->fresh()->password))->toBeTrue();
});

test('owner can update managed user password with confirmation without sending credential email', function (): void {
    Mail::fake();

    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Password Reset Co');
    $member = User::factory()->customer()->create([
        'name' => 'Member Name',
        'password' => Hash::make('old-member-pass'),
        'email_verified_at' => now(),
    ]);
    $workspace->addMembership($company, $member, 'Join');

    loginOwnerPanelCustomer($owner);
    $this->withoutMiddleware(EnsureEmailIsVerified::class);

    // Mismatched confirmation must fail validation and keep the existing password.
    $this->from(route('owner.users.manage', ['user' => $member]))
        ->post(route('owner.users.manage.profile', ['user' => $member]), [
            'name' => 'Member Name',
            'password' => 'NewSecret123!',
            'password_confirmation' => 'WrongSecret123!',
            'remark' => 'Attempt mismatch',
        ])
        ->assertRedirect(route('owner.users.manage', ['user' => $member]))
        ->assertSessionHasErrors('password');

    // Filling only confirmation without password must also fail validation.
    $this->from(route('owner.users.manage', ['user' => $member]))
        ->post(route('owner.users.manage.profile', ['user' => $member]), [
            'name' => 'Member Name',
            'password' => '',
            'password_confirmation' => 'NewSecret123!',
            'remark' => 'Attempt missing password',
        ])
        ->assertRedirect(route('owner.users.manage', ['user' => $member]))
        ->assertSessionHasErrors('password');

    expect(Hash::check('old-member-pass', (string) $member->fresh()->password))->toBeTrue();

    // Matching password updates hash, revokes sessions, sends no mail, and allows direct login.
    $this->post(route('owner.users.manage.profile', ['user' => $member]), [
        'name' => 'Member Name',
        'password' => 'NewSecret123!',
        'password_confirmation' => 'NewSecret123!',
        'remark' => 'Owner reset user password',
    ])->assertRedirect(route('owner.users.manage', ['user' => $member]));

    expect(Hash::check('NewSecret123!', (string) $member->fresh()->password))->toBeTrue()
        ->and(Hash::check('old-member-pass', (string) $member->fresh()->password))->toBeFalse();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();

    $this->post(route('logout'));
    $this->post(route('login.store'), [
        'email' => $member->email,
        'password' => 'NewSecret123!',
    ])->assertRedirect();
    expect(auth()->id())->toBe($member->id);
});

test('owner cannot manage unrelated customer user workspace', function (): void {
    $ownerA = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $ownerB = User::factory()->customer()->create(['email_verified_at' => now()]);
    $workspace = app(CompanyWorkspaceService::class);
    $workspace->createCompany($ownerA, 'Owner A Co');
    $companyB = $workspace->createCompany($ownerB, 'Other Co');
    $member = User::factory()->customer()->create(['email_verified_at' => now()]);
    $workspace->addMembership($companyB, $member, 'Join');

    loginOwnerPanelCustomer($ownerA);
    $this->withoutMiddleware(EnsureEmailIsVerified::class);

    $this->get(route('owner.users.manage', ['user' => $member]))->assertForbidden();
});

test('owner can deactivate managed user when authorized', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Deactivate Co');
    $member = User::factory()->customer()->create(['email_verified_at' => now()]);
    $workspace->addMembership($company, $member, 'Join');

    loginOwnerPanelCustomer($owner);
    $this->withoutMiddleware(EnsureEmailIsVerified::class);

    $this->post(route('owner.users.manage.deactivate', ['user' => $member]), [
        'remark' => 'Left organization',
    ])->assertRedirect(route('owner.users.manage', ['user' => $member]));

    expect($member->fresh()->isDeactivated())->toBeTrue();
});
