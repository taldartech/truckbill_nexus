<?php

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadFollowUp;
use App\Models\Crm\LegacyLeadMap;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->legacyDatabase = sys_get_temp_dir().'/nexus-legacy-leads-'.Str::uuid().'.sqlite';
    touch($this->legacyDatabase);

    config([
        'database.connections.legacy' => [
            'driver' => 'sqlite',
            'database' => $this->legacyDatabase,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
        'crm_legacy_lead_migration.connection' => 'legacy',
        'crm_legacy_lead_migration.timestamp_timezone' => 'Asia/Kolkata',
        'crm_legacy_lead_migration.batch_size' => 1,
        'crm_legacy_lead_migration.actor_email' => 'migration.actor@example.test',
        'crm_legacy_lead_migration.fallback_assignee_email' => null,
        'crm_legacy_lead_migration.executive_map' => [],
    ]);

    DB::purge('legacy');
    createLegacyLeadSchema();
});

afterEach(function (): void {
    DB::purge('legacy');
    if (isset($this->legacyDatabase) && is_file($this->legacyDatabase)) {
        unlink($this->legacyDatabase);
    }
});

function createLegacyLeadSchema(): void
{
    $schema = Schema::connection('legacy');

    $schema->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->timestamps();
    });

    $schema->create('leads', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('company_name')->nullable();
        $table->string('mobile')->nullable();
        $table->string('email');
        $table->string('city')->nullable();
        $table->string('state')->nullable();
        $table->string('product')->nullable();
        $table->string('source')->default('manual');
        $table->text('remarks')->nullable();
        $table->string('status')->default('new');
        $table->unsignedBigInteger('assigned_to')->nullable();
        $table->string('utm_source')->nullable();
        $table->string('utm_medium')->nullable();
        $table->string('utm_campaign')->nullable();
        $table->string('landing_url')->nullable();
        $table->string('referrer')->nullable();
        $table->string('ip_address')->nullable();
        $table->text('rejection_reason')->nullable();
        $table->timestamp('converted_at')->nullable();
        $table->date('next_follow_up_at')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    $schema->create('lead_notes', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('lead_id');
        $table->unsignedBigInteger('user_id');
        $table->text('body');
        $table->timestamps();
        $table->softDeletes();
    });

    $schema->create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->string('subject_type')->nullable();
        $table->unsignedBigInteger('subject_id')->nullable();
        $table->string('event')->nullable();
        $table->string('causer_type')->nullable();
        $table->unsignedBigInteger('causer_id')->nullable();
        $table->text('properties')->nullable();
        $table->timestamps();
    });

    $schema->create('onboarding_invitations', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('lead_id')->nullable();
        $table->string('product');
        $table->string('email');
        $table->string('token_hash');
        $table->timestamp('expires_at');
        $table->timestamp('used_at')->nullable();
        $table->unsignedBigInteger('created_by')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
}

/**
 * @param  array<string, mixed>  $overrides
 */
function insertLegacyLead(array $overrides = []): int
{
    $now = '2026-06-01 10:00:00';

    return (int) DB::connection('legacy')->table('leads')->insertGetId(array_merge([
        'name' => 'Asha Mehta',
        'company_name' => 'Mehta Logistics',
        'mobile' => '9876543210',
        'email' => 'asha.mehta@example.test',
        'city' => 'Pune',
        'state' => 'Maharashtra',
        'product' => 'parchun',
        'source' => 'website_demo',
        'remarks' => 'Asked for a callback',
        'status' => 'demo_scheduled',
        'assigned_to' => null,
        'utm_source' => 'google',
        'utm_medium' => 'cpc',
        'utm_campaign' => 'monsoon',
        'landing_url' => 'https://example.test/demo',
        'referrer' => 'https://google.test',
        'ip_address' => '203.0.113.10',
        'rejection_reason' => null,
        'converted_at' => null,
        'next_follow_up_at' => '2026-06-10',
        'created_at' => $now,
        'updated_at' => '2026-06-02 11:30:00',
        'deleted_at' => null,
    ], $overrides));
}

function migrationActor(): User
{
    return User::factory()->internal()->create([
        'email' => 'migration.actor@example.test',
        'name' => 'Migration Actor',
    ]);
}

it('maps legacy lead fields statuses products and executives on apply', function (): void {
    Mail::fake();
    $actor = migrationActor();
    $sales = User::factory()->internal()->create([
        'email' => 'sales.exec@example.test',
        'name' => 'Sales Exec',
    ]);

    DB::connection('legacy')->table('users')->insert([
        'id' => 7,
        'name' => 'Legacy Sales',
        'email' => 'sales.exec@example.test',
        'password' => 'not-imported',
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    $legacyId = insertLegacyLead(['assigned_to' => 7]);
    DB::connection('legacy')->table('lead_notes')->insert([
        'lead_id' => $legacyId,
        'user_id' => 7,
        'body' => 'Shared product brochure',
        'created_at' => '2026-06-01 12:00:00',
        'updated_at' => '2026-06-01 12:00:00',
        'deleted_at' => null,
    ]);
    DB::connection('legacy')->table('activity_log')->insert([
        'log_name' => 'lead',
        'description' => 'Status changed',
        'subject_type' => 'App\\Models\\Lead',
        'subject_id' => $legacyId,
        'event' => 'updated',
        'causer_type' => 'App\\Models\\User',
        'causer_id' => 7,
        'properties' => json_encode(['status' => 'demo_scheduled'], JSON_THROW_ON_ERROR),
        'created_at' => '2026-06-01 12:05:00',
        'updated_at' => '2026-06-01 12:05:00',
    ]);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])
        ->assertSuccessful();

    $lead = Lead::query()->where('idempotency_key', 'truckbill_admin:'.$legacyId)->first();

    expect($lead)->not->toBeNull()
        ->and($lead?->contact_name)->toBe('Asha Mehta')
        ->and($lead?->email)->toBe('asha.mehta@example.test')
        ->and($lead?->mobile)->toBe('9876543210')
        ->and($lead?->company_name)->toBe('Mehta Logistics')
        ->and($lead?->city)->toBe('Pune')
        ->and($lead?->state)->toBe('Maharashtra')
        ->and($lead?->source)->toBe(LeadSource::Website)
        ->and($lead?->source_channel)->toBe('website_demo')
        ->and($lead?->interested_product)->toBe(InterestedProduct::Partload)
        ->and($lead?->interested_products)->toBe(['partload'])
        ->and($lead?->status)->toBe(LeadStatus::Qualified)
        ->and($lead?->assigned_to_user_id)->toBe($sales->id)
        ->and($lead?->created_by_user_id)->toBe($actor->id)
        ->and($lead?->utm_campaign)->toBe('monsoon')
        ->and($lead?->created_at?->utc()->toDateTimeString())->toBe('2026-06-01 04:30:00')
        ->and($lead?->updated_at?->utc()->toDateTimeString())->toBe('2026-06-02 06:00:00');

    expect(LeadFollowUp::query()->where('lead_id', $lead?->id)->count())->toBe(1)
        ->and(LeadActivity::query()->where('lead_id', $lead?->id)->where('activity_type', 'note')->count())->toBe(1)
        ->and(LeadActivity::query()->where('lead_id', $lead?->id)->where('activity_type', 'legacy_activity')->count())->toBe(1)
        ->and(LegacyLeadMap::query()->where('legacy_lead_id', $legacyId)->exists())->toBeTrue();

    Mail::assertNothingSent();
});

it('preserves soft-deleted leads and does not restore them as active', function (): void {
    migrationActor();
    $legacyId = insertLegacyLead([
        'email' => 'deleted.lead@example.test',
        'deleted_at' => '2026-06-03 09:00:00',
        'status' => 'lost',
        'rejection_reason' => 'No budget',
    ]);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])
        ->assertSuccessful();

    $lead = Lead::withTrashed()->where('idempotency_key', 'truckbill_admin:'.$legacyId)->first();

    expect($lead)->not->toBeNull()
        ->and($lead?->trashed())->toBeTrue()
        ->and(Lead::query()->where('idempotency_key', 'truckbill_admin:'.$legacyId)->exists())->toBeFalse()
        ->and($lead?->status)->toBe(LeadStatus::Lost)
        ->and($lead?->remarks)->toContain('Legacy rejection: No budget');
});

it('does not write leads during a default dry run', function (): void {
    migrationActor();
    insertLegacyLead();

    $this->artisan('crm:migrate-legacy-leads')
        ->assertSuccessful();

    expect(Lead::withTrashed()->count())->toBe(0)
        ->and(LegacyLeadMap::query()->count())->toBe(0);
});

it('does not create duplicate leads when migration is repeated', function (): void {
    migrationActor();
    insertLegacyLead();

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])->assertSuccessful();
    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])->assertSuccessful();

    expect(Lead::withTrashed()->count())->toBe(1)
        ->and(LegacyLeadMap::query()->count())->toBe(1);
});

it('resumes an interrupted apply without duplicating earlier leads', function (): void {
    migrationActor();
    insertLegacyLead(['email' => 'first.lead@example.test', 'mobile' => '9876543211']);
    insertLegacyLead(['email' => 'second.lead@example.test', 'mobile' => '9876543212']);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true, '--limit' => 1])
        ->assertSuccessful();

    expect(Lead::withTrashed()->count())->toBe(1);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true, '--resume' => true])
        ->assertSuccessful();

    expect(Lead::withTrashed()->count())->toBe(2)
        ->and(LegacyLeadMap::query()->count())->toBe(2);
});

it('reports unknown statuses and does not import them', function (): void {
    migrationActor();
    insertLegacyLead(['status' => 'mystery', 'email' => 'unknown.status@example.test']);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])
        ->assertFailed();

    expect(Lead::withTrashed()->count())->toBe(0);
});

it('does not overwrite an existing Nexus lead that shares an email', function (): void {
    $actor = migrationActor();
    $existing = Lead::factory()->create([
        'email' => 'asha.mehta@example.test',
        'email_normalized' => 'asha.mehta@example.test',
        'contact_name' => 'Existing Nexus Contact',
        'created_by_user_id' => $actor->id,
        'status' => LeadStatus::New,
    ]);
    insertLegacyLead();

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])
        ->assertSuccessful();

    expect(Lead::withTrashed()->count())->toBe(1)
        ->and($existing->fresh()?->contact_name)->toBe('Existing Nexus Contact')
        ->and(LegacyLeadMap::query()->count())->toBe(0);
});

it('leaves a lead unassigned when the sales executive cannot be mapped', function (): void {
    migrationActor();
    DB::connection('legacy')->table('users')->insert([
        'id' => 9,
        'name' => 'Unknown Exec',
        'email' => 'missing.exec@example.test',
        'password' => 'not-imported',
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    $legacyId = insertLegacyLead([
        'assigned_to' => 9,
        'email' => 'unassigned.lead@example.test',
    ]);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])
        ->assertSuccessful();

    $lead = Lead::query()->where('idempotency_key', 'truckbill_admin:'.$legacyId)->first();

    expect($lead?->assigned_to_user_id)->toBeNull();
    expect(LeadActivity::query()->where('lead_id', $lead?->id)->where('activity_type', 'legacy_import')->first()?->meta)
        ->toMatchArray(['legacy_executive_email' => 'missing.exec@example.test']);
});

it('verifies migrated leads including deleted state', function (): void {
    migrationActor();
    insertLegacyLead([
        'email' => 'verify.one@example.test',
        'mobile' => '9876543213',
        'company_name' => 'Verify One Logistics',
    ]);
    insertLegacyLead([
        'email' => 'verify.two@example.test',
        'mobile' => '9876543214',
        'company_name' => 'Verify Two Logistics',
        'deleted_at' => '2026-06-04 08:00:00',
        'status' => 'lost',
    ]);

    $this->artisan('crm:migrate-legacy-leads', ['--apply' => true, '--force' => true])->assertSuccessful();
    $this->artisan('crm:migrate-legacy-leads', ['--verify' => true])->assertSuccessful();
});
