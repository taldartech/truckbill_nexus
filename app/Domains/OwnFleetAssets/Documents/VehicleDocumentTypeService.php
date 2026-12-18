<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Documents;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\VehicleDocumentType;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class VehicleDocumentTypeService
{
    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     is_expiry_applicable: bool,
     *     is_expiry_required: bool,
     *     is_number_required: bool,
     *     is_attachment_required: bool,
     *     reminder_days: list<int>,
     *     compliance_policy: string,
     *     sort_order: int
     * }>
     */
    public static function defaultDefinitions(): array
    {
        return [
            [
                'code' => 'registration_certificate',
                'name' => 'Registration Certificate (RC)',
                'is_expiry_applicable' => false,
                'is_expiry_required' => false,
                'is_number_required' => true,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 10,
            ],
            [
                'code' => 'insurance',
                'name' => 'Insurance',
                'is_expiry_applicable' => true,
                'is_expiry_required' => true,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 20,
            ],
            [
                'code' => 'fitness_certificate',
                'name' => 'Fitness Certificate',
                'is_expiry_applicable' => true,
                'is_expiry_required' => true,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 30,
            ],
            [
                'code' => 'national_permit',
                'name' => 'National Permit',
                'is_expiry_applicable' => true,
                'is_expiry_required' => true,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 40,
            ],
            [
                'code' => 'state_permit',
                'name' => 'State Permit',
                'is_expiry_applicable' => true,
                'is_expiry_required' => true,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 50,
            ],
            [
                'code' => 'puc',
                'name' => 'Pollution Under Control Certificate (PUC)',
                'is_expiry_applicable' => true,
                'is_expiry_required' => true,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 60,
            ],
            [
                'code' => 'road_tax',
                'name' => 'Road Tax',
                'is_expiry_applicable' => true,
                'is_expiry_required' => false,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 70,
            ],
            [
                'code' => 'green_tax',
                'name' => 'Green Tax',
                'is_expiry_applicable' => true,
                'is_expiry_required' => false,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Warn->value,
                'sort_order' => 80,
            ],
            [
                'code' => 'other_vehicle_document',
                'name' => 'Other Vehicle Document',
                'is_expiry_applicable' => false,
                'is_expiry_required' => false,
                'is_number_required' => false,
                'is_attachment_required' => false,
                'reminder_days' => [30, 15, 7, 1, 0],
                'compliance_policy' => DocumentCompliancePolicy::Ignore->value,
                'sort_order' => 90,
            ],
        ];
    }

    public function ensureDefaults(Company $company): void
    {
        $existingCodes = VehicleDocumentType::withTrashed()
            ->where('company_id', $company->id)
            ->pluck('code')
            ->all();

        $existingLookup = array_flip($existingCodes);
        $now = now();
        $inserts = [];

        foreach (self::defaultDefinitions() as $def) {
            if (isset($existingLookup[$def['code']])) {
                continue;
            }

            $inserts[] = [
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'code' => $def['code'],
                'name' => $def['name'],
                'is_expiry_applicable' => $def['is_expiry_applicable'],
                'is_expiry_required' => $def['is_expiry_required'],
                'is_number_required' => $def['is_number_required'],
                'is_attachment_required' => $def['is_attachment_required'],
                'reminder_days' => json_encode($def['reminder_days'], JSON_THROW_ON_ERROR),
                'compliance_policy' => $def['compliance_policy'],
                'is_system_default' => true,
                'is_active' => true,
                'sort_order' => $def['sort_order'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            VehicleDocumentType::query()->insert($inserts);
        }
    }

    /**
     * @return Collection<int, VehicleDocumentType>
     */
    public function listForCompany(User $actor, Company $company, ?Branch $branch, bool $activeOnly = false): Collection
    {
        $this->assertCanView($actor, $company, $branch);
        $this->ensureDefaults($company);

        $query = VehicleDocumentType::query()
            ->where('company_id', $company->id)
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(User $actor, Company $company, ?Branch $branch, array $payload): VehicleDocumentType
    {
        $this->assertCanManage($actor, $company, $branch);
        $this->ensureDefaults($company);

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Document type name is required.']);
        }

        $code = $this->generateUniqueCode($company, (string) ($payload['code'] ?? $name));
        $isExpiryApplicable = (bool) ($payload['is_expiry_applicable'] ?? true);
        $isExpiryRequired = $isExpiryApplicable && (bool) ($payload['is_expiry_required'] ?? false);
        $reminderDays = $this->normalizeReminderDays($payload['reminder_days'] ?? [30, 15, 7, 1, 0]);
        $policy = DocumentCompliancePolicy::tryFrom((string) ($payload['compliance_policy'] ?? DocumentCompliancePolicy::Warn->value))
            ?? DocumentCompliancePolicy::Warn;

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $code, $name, $isExpiryApplicable, $isExpiryRequired, $payload, $reminderDays, $policy): VehicleDocumentType {
            return $this->masterAccess->withTenant($actor, $company, $branch, function () use ($company, $code, $name, $isExpiryApplicable, $isExpiryRequired, $payload, $reminderDays, $policy): VehicleDocumentType {
                $type = VehicleDocumentType::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'code' => $code,
                    'name' => $name,
                    'is_expiry_applicable' => $isExpiryApplicable,
                    'is_expiry_required' => $isExpiryRequired,
                    'is_number_required' => (bool) ($payload['is_number_required'] ?? false),
                    'is_attachment_required' => (bool) ($payload['is_attachment_required'] ?? false),
                    'reminder_days' => $reminderDays,
                    'compliance_policy' => $policy,
                    'is_system_default' => false,
                    'is_active' => (bool) ($payload['is_active'] ?? true),
                    'sort_order' => (int) ($payload['sort_order'] ?? 100),
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    VehicleDocumentType::class,
                    $type->id,
                    remark: trim((string) ($payload['remark'] ?? 'Create vehicle document type')),
                    before: null,
                    after: $type->toArray(),
                );

                return $type;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(User $actor, Company $company, ?Branch $branch, VehicleDocumentType $type, array $payload, string $remark): VehicleDocumentType
    {
        $this->assertCanManage($actor, $company, $branch);
        if ($type->company_id !== $company->id) {
            abort(404);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'An audit remark is required.']);
        }

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $type, $payload, $remark): VehicleDocumentType {
            return $this->masterAccess->withTenant($actor, $company, $branch, function () use ($company, $type, $payload, $remark): VehicleDocumentType {
                $locked = VehicleDocumentType::query()
                    ->where('company_id', $company->id)
                    ->whereKey($type->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $before = $locked->toArray();

                if (array_key_exists('name', $payload)) {
                    $name = trim((string) $payload['name']);
                    if ($name === '') {
                        throw ValidationException::withMessages(['name' => 'Document type name is required.']);
                    }
                    $locked->name = $name;
                }

                if (array_key_exists('is_expiry_applicable', $payload)) {
                    $locked->is_expiry_applicable = (bool) $payload['is_expiry_applicable'];
                    if (! $locked->is_expiry_applicable) {
                        $locked->is_expiry_required = false;
                    }
                }

                if (array_key_exists('is_expiry_required', $payload)) {
                    $locked->is_expiry_required = $locked->is_expiry_applicable && (bool) $payload['is_expiry_required'];
                }

                if (array_key_exists('is_number_required', $payload)) {
                    $locked->is_number_required = (bool) $payload['is_number_required'];
                }

                if (array_key_exists('is_attachment_required', $payload)) {
                    $locked->is_attachment_required = (bool) $payload['is_attachment_required'];
                }

                if (array_key_exists('reminder_days', $payload)) {
                    $locked->reminder_days = $this->normalizeReminderDays($payload['reminder_days']);
                }

                if (array_key_exists('compliance_policy', $payload)) {
                    $locked->compliance_policy = DocumentCompliancePolicy::from((string) $payload['compliance_policy']);
                }

                if (array_key_exists('is_active', $payload)) {
                    $locked->is_active = (bool) $payload['is_active'];
                }

                if (array_key_exists('sort_order', $payload)) {
                    $locked->sort_order = max(0, (int) $payload['sort_order']);
                }

                $locked->save();

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleDocumentType::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked;
            });
        });
    }

    public function softDelete(User $actor, Company $company, ?Branch $branch, VehicleDocumentType $type, string $remark): void
    {
        $this->assertCanManage($actor, $company, $branch);
        if ($type->company_id !== $company->id) {
            abort(404);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'An audit remark is required.']);
        }

        $hasActiveDocs = $type->documents()->whereNull('deleted_at')->exists();
        if ($hasActiveDocs) {
            throw ValidationException::withMessages([
                'document_type' => 'Cannot delete a document type that already has recorded vehicle documents. Deactivate it instead.',
            ]);
        }

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $type, $remark): void {
            $this->masterAccess->withTenant($actor, $company, $branch, function () use ($type, $remark): void {
                $before = $type->toArray();
                $type->is_active = false;
                $type->save();
                $type->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    VehicleDocumentType::class,
                    $type->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @return list<int>
     */
    private function normalizeReminderDays(mixed $input): array
    {
        if (is_string($input)) {
            $parts = preg_split('/[\s,]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $input = $parts;
        }

        if (! is_array($input)) {
            return [30, 15, 7, 1, 0];
        }

        $days = array_values(array_unique(array_map(
            static fn (mixed $v): int => max(0, (int) $v),
            $input,
        )));
        rsort($days);

        return $days !== [] ? $days : [30, 15, 7, 1, 0];
    }

    private function generateUniqueCode(Company $company, string $raw): string
    {
        $base = Str::snake(Str::lower(trim($raw)));
        $base = trim((string) preg_replace('/[^a-z0-9_]+/', '_', $base), '_');
        if ($base === '') {
            $base = 'vehicle_doc_type';
        }
        $base = Str::limit($base, 54, '');

        $code = $base;
        $suffix = 1;
        // Soft-deleted codes may be reused; only active rows block the code.
        while (VehicleDocumentType::query()
            ->where('company_id', $company->id)
            ->where('code', $code)
            ->exists()) {
            $code = $base.'_'.$suffix;
            $suffix++;
        }

        return $code;
    }

    private function assertCanView(User $actor, Company $company, ?Branch $branch): void
    {
        $resolver = app(CompanyCapabilityResolver::class);
        if (! $resolver->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            abort(403, $resolver->denyMessage($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS));
        }

        if (! $this->access->activeMembership($actor, $company)) {
            abort(403);
        }

        if ($branch !== null && ! $this->access->canAccessBranch($actor, $company, $branch)) {
            abort(403);
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_MANAGE, $company, $branch)) {
            abort(403);
        }
    }

    private function assertCanManage(User $actor, Company $company, ?Branch $branch): void
    {
        $resolver = app(CompanyCapabilityResolver::class);
        if (! $resolver->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            abort(403, $resolver->denyMessage($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS));
        }

        if (! $this->access->activeMembership($actor, $company)) {
            abort(403);
        }

        if ($branch !== null && ! $this->access->canAccessBranch($actor, $company, $branch)) {
            abort(403);
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_MANAGE, $company, $branch)) {
            abort(403);
        }
    }
}
