<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Documents;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Document\DocumentValidity;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentType;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class VehicleDocumentService
{
    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly DocumentAttachmentService $attachments = new DocumentAttachmentService,
        private readonly VehicleDocumentTypeService $types = new VehicleDocumentTypeService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, VehicleDocument>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        array $filters = [],
        int $perPage = 25,
    ): LengthAwarePaginator {
        $this->assertCanView($actor, $company, $branch);
        $this->types->ensureDefaults($company);

        $today = CompanyBusinessClock::now($company)->startOfDay();
        $query = VehicleDocument::query()
            ->with(['vehicle', 'documentType', 'vendor', 'attachment.storedFile'])
            ->where('company_id', $company->id)
            ->whereNull('deleted_at');

        $includeSuperseded = filter_var($filters['include_superseded'] ?? false, FILTER_VALIDATE_BOOL);
        $statusFilter = trim((string) ($filters['status'] ?? ''));

        if ($statusFilter === VehicleDocumentStatus::Superseded->value) {
            $query->where(function (Builder $q): void {
                $q->where('is_current', false)->orWhereNotNull('superseded_at');
            });
        } elseif (! $includeSuperseded && $statusFilter === '') {
            $query->where('is_current', true);
        } elseif ($statusFilter !== '') {
            $query->where('is_current', true);
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['vehicle_document_type_id'] ?? null)) {
            $query->where('vehicle_document_type_id', (string) $filters['vehicle_document_type_id']);
        }

        if (filled($filters['expiry_from'] ?? null)) {
            $query->whereDate('expiry_date', '>=', (string) $filters['expiry_from']);
        }

        if (filled($filters['expiry_to'] ?? null)) {
            $query->whereDate('expiry_date', '<=', (string) $filters['expiry_to']);
        }

        if (filled($filters['q'] ?? null)) {
            $needle = trim((string) $filters['q']);
            $pattern = '%'.mb_strtolower(CaseInsensitiveLike::escape($needle), 'UTF-8').'%';
            $query->where(function (Builder $q) use ($pattern, $needle): void {
                $q->whereRaw('LOWER(document_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(issuing_authority) LIKE ?', [$pattern])
                    ->orWhereHas('vehicle', fn (Builder $vq) => CaseInsensitiveLike::whereContains($vq, 'registration_number', $needle))
                    ->orWhereHas('documentType', fn (Builder $tq) => CaseInsensitiveLike::whereContains($tq, 'name', $needle));
            });
        }

        $query->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('expiry_date')
            ->orderByDesc('created_at');

        if ($statusFilter !== '' && $statusFilter !== VehicleDocumentStatus::Superseded->value) {
            $all = $query->get()->filter(
                fn (VehicleDocument $doc): bool => $doc->derivedStatus($today)->value === $statusFilter,
            )->values();

            $page = max(1, (int) ($filters['page'] ?? request()->input('page', 1)));
            $slice = $all->forPage($page, $perPage)->values();

            return new ConcreteLengthAwarePaginator(
                $slice,
                $all->count(),
                $perPage,
                $page,
                ['path' => request()->url(), 'query' => request()->query()],
            );
        }

        return $query->paginate($perPage);
    }

    /**
     * Summary KPIs for documents in a company.
     *
     * @return array{total: int, valid: int, expiring_soon: int, expired: int, renewal_pending: int, total_amount: string}
     */
    public function summaryCounts(Company $company): array
    {
        $today = CompanyBusinessClock::now($company)->startOfDay();
        $docs = VehicleDocument::query()
            ->with('documentType')
            ->where('company_id', $company->id)
            ->where('is_current', true)
            ->whereNull('deleted_at')
            ->get();

        $counts = [
            'total' => $docs->count(),
            'valid' => 0,
            'expiring_soon' => 0,
            'expired' => 0,
            'renewal_pending' => 0,
            'total_amount' => '0.00',
        ];

        $amountSum = '0.00';
        foreach ($docs as $doc) {
            $status = $doc->derivedStatus($today);
            if ($status === VehicleDocumentStatus::Valid) {
                $counts['valid']++;
            } elseif ($status === VehicleDocumentStatus::ExpiringSoon) {
                $counts['expiring_soon']++;
            } elseif ($status === VehicleDocumentStatus::Expired) {
                $counts['expired']++;
            } elseif ($status === VehicleDocumentStatus::RenewalPending) {
                $counts['renewal_pending']++;
            }

            if ($doc->document_amount !== null && is_numeric($doc->document_amount)) {
                $amountSum = bcadd($amountSum, number_format((float) $doc->document_amount, 2, '.', ''), 2);
            }
        }

        $counts['total_amount'] = $amountSum;

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function register(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $payload,
        ?UploadedFile $file = null,
    ): VehicleDocument {
        $this->assertCanManage($actor, $company, $branch);
        $this->types->ensureDefaults($company);

        $effectiveBranch = $branch ?? $this->masterAccess->resolveActorBranch($actor, $company);

        $vehicle = $this->resolveOwnedVehicle($company, $effectiveBranch, (string) ($payload['vehicle_id'] ?? ''));
        $docType = $this->resolveActiveDocumentType($company, (string) ($payload['vehicle_document_type_id'] ?? ''));
        $validated = $this->validateDocumentPayload($company, $effectiveBranch, $docType, $payload, $file);

        return $this->auditedTransaction->run(function () use ($actor, $company, $effectiveBranch, $vehicle, $docType, $validated, $file, $payload): VehicleDocument {
            return $this->masterAccess->withTenant($actor, $company, $effectiveBranch, function () use ($actor, $company, $effectiveBranch, $vehicle, $docType, $validated, $file, $payload): VehicleDocument {
                $docId = (string) Str::uuid();
                $doc = VehicleDocument::query()->create([
                    'id' => $docId,
                    'company_id' => $company->id,
                    'branch_id' => $vehicle->branch_id ?? $effectiveBranch->id,
                    'vehicle_id' => $vehicle->id,
                    'vehicle_document_type_id' => $docType->id,
                    'document_number' => $validated['document_number'],
                    'issuing_authority' => $validated['issuing_authority'],
                    'issue_date' => $validated['issue_date'],
                    'effective_date' => $validated['effective_date'],
                    'expiry_date' => $validated['expiry_date'],
                    'document_amount' => $validated['document_amount'],
                    'vendor_party_id' => $validated['vendor_party_id'],
                    'payment_status' => $validated['payment_status'],
                    'payment_mode' => $validated['payment_mode'],
                    'bank_cash_account_id' => $validated['bank_cash_account_id'],
                    'paid_amount' => $validated['paid_amount'],
                    'document_attachment_id' => null,
                    'version' => 1,
                    'root_document_id' => $docId,
                    'previous_document_id' => null,
                    'is_current' => true,
                    'is_renewal_pending' => (bool) ($payload['is_renewal_pending'] ?? false),
                    'superseded_at' => null,
                    'reminder_days_override' => $validated['reminder_days_override'],
                    'remarks' => $validated['remarks'],
                    'created_by_user_id' => (int) $actor->id,
                    'updated_by_user_id' => (int) $actor->id,
                ]);

                if ($file !== null) {
                    $attachment = $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $effectiveBranch,
                        parentType: DocumentParentTypes::VEHICLE_DOCUMENT,
                        parentId: $doc->id,
                        upload: $file,
                        documentType: $docType->code,
                        label: $docType->name.' · '.$vehicle->registration_number,
                        remark: 'Upload vehicle document attachment',
                        validity: new DocumentValidity(
                            documentNumber: $validated['document_number'],
                            issuedOn: $validated['issue_date'],
                            expiresOn: $validated['expiry_date'],
                        ),
                    );
                    $doc->document_attachment_id = $attachment->id;
                    $doc->save();
                }

                $this->audit->write(
                    AuditAction::Created,
                    VehicleDocument::class,
                    $doc->id,
                    remark: $validated['remarks'] ?? 'Register vehicle document',
                    before: null,
                    after: $doc->toArray(),
                );

                return $doc->fresh(['vehicle', 'documentType', 'vendor', 'attachment.storedFile']) ?? $doc;
            });
        });
    }

    /**
     * Non-destructive renewal (§17): preserves historical document and attachment,
     * increments version, records renewal cost/vendor, and establishes a fresh reminder lifecycle.
     *
     * @param  array<string, mixed>  $payload
     */
    public function renew(
        User $actor,
        Company $company,
        ?Branch $branch,
        VehicleDocument $previous,
        array $payload,
        ?UploadedFile $file = null,
    ): VehicleDocument {
        $this->assertCanManage($actor, $company, $branch);
        if ($previous->company_id !== $company->id) {
            abort(404);
        }

        $effectiveBranch = $branch ?? $this->masterAccess->resolveActorBranch($actor, $company);

        return $this->auditedTransaction->run(function () use ($actor, $company, $effectiveBranch, $previous, $payload, $file): VehicleDocument {
            return $this->masterAccess->withTenant($actor, $company, $effectiveBranch, function () use ($actor, $company, $effectiveBranch, $previous, $payload, $file): VehicleDocument {
                $lockedPrev = VehicleDocument::query()
                    ->where('company_id', $company->id)
                    ->whereKey($previous->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedPrev->is_current) {
                    throw ValidationException::withMessages([
                        'document' => 'This document version has already been superseded. Renew the latest version instead.',
                    ]);
                }

                $vehicle = $this->resolveOwnedVehicle($company, $effectiveBranch, $lockedPrev->vehicle_id);
                $docType = VehicleDocumentType::query()
                    ->where('company_id', $company->id)
                    ->whereKey($lockedPrev->vehicle_document_type_id)
                    ->firstOrFail();

                $validated = $this->validateDocumentPayload($company, $effectiveBranch, $docType, $payload, $file);
                $beforePrev = $lockedPrev->toArray();

                $lockedPrev->is_current = false;
                $lockedPrev->is_renewal_pending = false;
                $lockedPrev->superseded_at = now()->toImmutable();
                $lockedPrev->updated_by_user_id = (int) $actor->id;
                $lockedPrev->save();

                $newId = (string) Str::uuid();
                $renewed = VehicleDocument::query()->create([
                    'id' => $newId,
                    'company_id' => $company->id,
                    'branch_id' => $lockedPrev->branch_id ?? $effectiveBranch->id,
                    'vehicle_id' => $lockedPrev->vehicle_id,
                    'vehicle_document_type_id' => $docType->id,
                    'document_number' => $validated['document_number'],
                    'issuing_authority' => $validated['issuing_authority'],
                    'issue_date' => $validated['issue_date'],
                    'effective_date' => $validated['effective_date'],
                    'expiry_date' => $validated['expiry_date'],
                    'document_amount' => $validated['document_amount'],
                    'vendor_party_id' => $validated['vendor_party_id'],
                    'payment_status' => $validated['payment_status'],
                    'payment_mode' => $validated['payment_mode'],
                    'bank_cash_account_id' => $validated['bank_cash_account_id'],
                    'paid_amount' => $validated['paid_amount'],
                    'document_attachment_id' => null,
                    'version' => ((int) $lockedPrev->version) + 1,
                    'root_document_id' => $lockedPrev->root_document_id ?? $lockedPrev->id,
                    'previous_document_id' => $lockedPrev->id,
                    'is_current' => true,
                    'is_renewal_pending' => false,
                    'superseded_at' => null,
                    'reminder_days_override' => $validated['reminder_days_override'] ?? $lockedPrev->reminder_days_override,
                    'remarks' => $validated['remarks'] ?? 'Renewed from v'.$lockedPrev->version,
                    'created_by_user_id' => (int) $actor->id,
                    'updated_by_user_id' => (int) $actor->id,
                ]);

                if ($file !== null) {
                    $attachment = $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $effectiveBranch,
                        parentType: DocumentParentTypes::VEHICLE_DOCUMENT,
                        parentId: $renewed->id,
                        upload: $file,
                        documentType: $docType->code,
                        label: $docType->name.' v'.$renewed->version.' · '.$vehicle->registration_number,
                        remark: 'Upload renewed vehicle document attachment',
                        validity: new DocumentValidity(
                            documentNumber: $validated['document_number'],
                            issuedOn: $validated['issue_date'],
                            expiresOn: $validated['expiry_date'],
                        ),
                    );
                    $renewed->document_attachment_id = $attachment->id;
                    $renewed->save();
                }

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleDocument::class,
                    $lockedPrev->id,
                    remark: 'Superseded by renewal v'.$renewed->version,
                    before: $beforePrev,
                    after: $lockedPrev->toArray(),
                );

                $this->audit->write(
                    AuditAction::Created,
                    VehicleDocument::class,
                    $renewed->id,
                    remark: $validated['remarks'] ?? 'Renewed vehicle document (v'.$renewed->version.')',
                    before: null,
                    after: $renewed->toArray(),
                );

                return $renewed->fresh(['vehicle', 'documentType', 'vendor', 'attachment.storedFile']) ?? $renewed;
            });
        });
    }

    public function setRenewalPending(
        User $actor,
        Company $company,
        ?Branch $branch,
        VehicleDocument $document,
        bool $pending,
        string $remark,
    ): VehicleDocument {
        $this->assertCanManage($actor, $company, $branch);
        if ($document->company_id !== $company->id) {
            abort(404);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'An audit remark is required.']);
        }

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $document, $pending, $remark): VehicleDocument {
            return $this->masterAccess->withTenant($actor, $company, $branch, function () use ($actor, $company, $document, $pending, $remark): VehicleDocument {
                $locked = VehicleDocument::query()
                    ->where('company_id', $company->id)
                    ->whereKey($document->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $locked->is_current) {
                    throw ValidationException::withMessages(['document' => 'Superseded documents cannot change renewal-pending state.']);
                }

                $before = $locked->toArray();
                $locked->is_renewal_pending = $pending;
                $locked->updated_by_user_id = (int) $actor->id;
                $locked->save();

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleDocument::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked->fresh(['vehicle', 'documentType', 'vendor', 'attachment.storedFile']) ?? $locked;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(
        User $actor,
        Company $company,
        ?Branch $branch,
        VehicleDocument $document,
        array $payload,
        string $remark,
        ?UploadedFile $file = null,
    ): VehicleDocument {
        $this->assertCanManage($actor, $company, $branch);
        if ($document->company_id !== $company->id) {
            abort(404);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'An audit remark is required.']);
        }

        $effectiveBranch = $branch ?? $this->masterAccess->resolveActorBranch($actor, $company);

        return $this->auditedTransaction->run(function () use ($actor, $company, $effectiveBranch, $document, $payload, $remark, $file): VehicleDocument {
            return $this->masterAccess->withTenant($actor, $company, $effectiveBranch, function () use ($actor, $company, $effectiveBranch, $document, $payload, $remark, $file): VehicleDocument {
                $locked = VehicleDocument::query()
                    ->with(['vehicle', 'documentType'])
                    ->where('company_id', $company->id)
                    ->whereKey($document->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $locked->is_current) {
                    throw ValidationException::withMessages(['document' => 'Superseded documents are read-only.']);
                }

                $docType = $locked->documentType;
                if ($docType === null) {
                    throw ValidationException::withMessages(['vehicle_document_type_id' => 'Document type missing.']);
                }

                $merged = [
                    'document_number' => array_key_exists('document_number', $payload) ? $payload['document_number'] : $locked->document_number,
                    'issuing_authority' => array_key_exists('issuing_authority', $payload) ? $payload['issuing_authority'] : $locked->issuing_authority,
                    'issue_date' => array_key_exists('issue_date', $payload) ? $payload['issue_date'] : $locked->issue_date?->toDateString(),
                    'effective_date' => array_key_exists('effective_date', $payload) ? $payload['effective_date'] : $locked->effective_date?->toDateString(),
                    'expiry_date' => array_key_exists('expiry_date', $payload) ? $payload['expiry_date'] : $locked->expiry_date?->toDateString(),
                    'document_amount' => array_key_exists('document_amount', $payload) ? $payload['document_amount'] : $locked->document_amount,
                    'vendor_party_id' => array_key_exists('vendor_party_id', $payload) ? $payload['vendor_party_id'] : $locked->vendor_party_id,
                    'payment_status' => array_key_exists('payment_status', $payload) ? $payload['payment_status'] : $locked->payment_status,
                    'payment_mode' => array_key_exists('payment_mode', $payload) ? $payload['payment_mode'] : $locked->payment_mode,
                    'bank_cash_account_id' => array_key_exists('bank_cash_account_id', $payload) ? $payload['bank_cash_account_id'] : $locked->bank_cash_account_id,
                    'paid_amount' => array_key_exists('paid_amount', $payload) ? $payload['paid_amount'] : $locked->paid_amount,
                    'reminder_days_override' => array_key_exists('reminder_days_override', $payload) ? $payload['reminder_days_override'] : $locked->reminder_days_override,
                    'remarks' => array_key_exists('remarks', $payload) ? $payload['remarks'] : $locked->remarks,
                ];

                $validated = $this->validateDocumentPayload(
                    $company,
                    $effectiveBranch,
                    $docType,
                    $merged,
                    $file,
                    hasExistingAttachment: $locked->document_attachment_id !== null,
                );

                $before = $locked->toArray();

                $locked->fill([
                    'document_number' => $validated['document_number'],
                    'issuing_authority' => $validated['issuing_authority'],
                    'issue_date' => $validated['issue_date'],
                    'effective_date' => $validated['effective_date'],
                    'expiry_date' => $validated['expiry_date'],
                    'document_amount' => $validated['document_amount'],
                    'vendor_party_id' => $validated['vendor_party_id'],
                    'payment_status' => $validated['payment_status'],
                    'payment_mode' => $validated['payment_mode'],
                    'bank_cash_account_id' => $validated['bank_cash_account_id'],
                    'paid_amount' => $validated['paid_amount'],
                    'reminder_days_override' => $validated['reminder_days_override'],
                    'remarks' => $validated['remarks'],
                    'updated_by_user_id' => (int) $actor->id,
                ]);

                if ($file !== null) {
                    $vehicle = $locked->vehicle;
                    if ($locked->attachment !== null) {
                        $attachment = $this->attachments->replace($actor, $locked->attachment, $file, $remark);
                    } else {
                        $attachment = $this->attachments->uploadAndAttach(
                            actor: $actor,
                            company: $company,
                            branch: $effectiveBranch,
                            parentType: DocumentParentTypes::VEHICLE_DOCUMENT,
                            parentId: $locked->id,
                            upload: $file,
                            documentType: $docType->code,
                            label: $docType->name.' · '.($vehicle !== null ? $vehicle->registration_number : 'Vehicle'),
                            remark: $remark,
                            validity: new DocumentValidity(
                                documentNumber: $validated['document_number'],
                                issuedOn: $validated['issue_date'],
                                expiresOn: $validated['expiry_date'],
                            ),
                        );
                    }
                    $locked->document_attachment_id = $attachment->id;
                }

                $locked->save();

                $this->audit->write(
                    AuditAction::Updated,
                    VehicleDocument::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked->fresh(['vehicle', 'documentType', 'vendor', 'attachment.storedFile']) ?? $locked;
            });
        });
    }

    public function softDelete(User $actor, Company $company, ?Branch $branch, VehicleDocument $document, string $remark): void
    {
        $this->assertCanManage($actor, $company, $branch);
        if ($document->company_id !== $company->id) {
            abort(404);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'An audit remark is required.']);
        }

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $document, $remark): void {
            $this->masterAccess->withTenant($actor, $company, $branch, function () use ($actor, $company, $document, $remark): void {
                $locked = VehicleDocument::query()
                    ->where('company_id', $company->id)
                    ->whereKey($document->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $before = $locked->toArray();
                $locked->is_current = false;
                $locked->updated_by_user_id = (int) $actor->id;
                $locked->save();
                $locked->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    VehicleDocument::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @return Collection<int, VehicleDocument>
     */
    public function versionHistory(User $actor, Company $company, Branch $branch, VehicleDocument $document): Collection
    {
        $this->assertCanView($actor, $company, $branch);
        if ($document->company_id !== $company->id) {
            abort(404);
        }

        $rootId = $document->root_document_id ?? $document->id;

        return VehicleDocument::query()
            ->with(['vehicle', 'documentType', 'vendor', 'attachment.storedFile'])
            ->where('company_id', $company->id)
            ->where(function (Builder $q) use ($rootId, $document): void {
                $q->where('root_document_id', $rootId)
                    ->orWhere('id', $document->id);
            })
            ->whereNull('deleted_at')
            ->orderByDesc('version')
            ->get();
    }

    /**
     * @return Collection<int, VehicleDocument>
     */
    public function listForVehicle(User $actor, Company $company, Branch $branch, Vehicle $vehicle, bool $includeSuperseded = true): Collection
    {
        $this->assertCanView($actor, $company, $branch);
        if ($vehicle->company_id !== $company->id) {
            abort(404);
        }

        $query = VehicleDocument::query()
            ->with(['documentType', 'vendor', 'attachment.storedFile'])
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('deleted_at')
            ->orderByDesc('is_current')
            ->orderBy('expiry_date')
            ->orderByDesc('version');

        if (! $includeSuperseded) {
            $query->where('is_current', true);
        }

        return $query->get();
    }

    private function resolveOwnedVehicle(Company $company, Branch $branch, string $vehicleId): Vehicle
    {
        if ($vehicleId === '') {
            throw ValidationException::withMessages(['vehicle_id' => 'Vehicle is required.']);
        }

        $vehicle = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereKey($vehicleId)
            ->whereNull('deleted_at')
            ->first();

        if ($vehicle === null) {
            throw ValidationException::withMessages(['vehicle_id' => 'Selected vehicle was not found for this company.']);
        }

        $this->masterAccess->assertRecordVisibleInBranch($company, $branch, Vehicle::class, $vehicle->id);

        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle document asset management applies only to Company-owned (Own) vehicles.',
            ]);
        }

        return $vehicle;
    }

    private function resolveActiveDocumentType(Company $company, string $typeId): VehicleDocumentType
    {
        if ($typeId === '') {
            throw ValidationException::withMessages(['vehicle_document_type_id' => 'Document type is required.']);
        }

        $docType = VehicleDocumentType::query()
            ->where('company_id', $company->id)
            ->whereKey($typeId)
            ->whereNull('deleted_at')
            ->first();

        if ($docType === null || ! $docType->is_active) {
            throw ValidationException::withMessages(['vehicle_document_type_id' => 'Selected document type is unavailable or inactive.']);
        }

        return $docType;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     document_number: string|null,
     *     issuing_authority: string|null,
     *     issue_date: CarbonImmutable|null,
     *     effective_date: CarbonImmutable|null,
     *     expiry_date: CarbonImmutable|null,
     *     document_amount: string|null,
     *     vendor_party_id: string|null,
     *     payment_status: string,
     *     payment_mode: string|null,
     *     bank_cash_account_id: string|null,
     *     paid_amount: string,
     *     reminder_days_override: list<int>|null,
     *     remarks: string|null
     * }
     */
    private function validateDocumentPayload(
        Company $company,
        Branch $branch,
        VehicleDocumentType $docType,
        array $payload,
        ?UploadedFile $file,
        bool $hasExistingAttachment = false,
    ): array {
        $docNumber = filled($payload['document_number'] ?? null) ? trim((string) $payload['document_number']) : null;
        if ($docType->is_number_required && $docNumber === null) {
            throw ValidationException::withMessages([
                'document_number' => "Document number is required for {$docType->name}.",
            ]);
        }

        $issueDate = filled($payload['issue_date'] ?? null) ? CarbonImmutable::parse((string) $payload['issue_date']) : null;
        $effectiveDate = filled($payload['effective_date'] ?? null) ? CarbonImmutable::parse((string) $payload['effective_date']) : $issueDate;

        $expiryDate = null;
        if ($docType->is_expiry_applicable) {
            $expiryDate = filled($payload['expiry_date'] ?? null) ? CarbonImmutable::parse((string) $payload['expiry_date']) : null;
            if ($docType->is_expiry_required && $expiryDate === null) {
                throw ValidationException::withMessages([
                    'expiry_date' => "Expiry date is required for {$docType->name}.",
                ]);
            }
            if ($issueDate !== null && $expiryDate !== null && $expiryDate->lessThan($issueDate)) {
                throw ValidationException::withMessages([
                    'expiry_date' => 'Expiry date cannot be earlier than the issue date.',
                ]);
            }
            if ($effectiveDate !== null && $expiryDate !== null && $expiryDate->lessThan($effectiveDate)) {
                throw ValidationException::withMessages([
                    'expiry_date' => 'Expiry date cannot be earlier than the effective date.',
                ]);
            }
        }

        if ($docType->is_attachment_required && $file === null && ! $hasExistingAttachment) {
            throw ValidationException::withMessages([
                'file' => "Supporting document attachment is required for {$docType->name}.",
            ]);
        }

        $amount = null;
        if (filled($payload['document_amount'] ?? null)) {
            $numeric = round((float) $payload['document_amount'], 2);
            if ($numeric < 0) {
                throw ValidationException::withMessages(['document_amount' => 'Document amount cannot be negative.']);
            }
            $amount = number_format($numeric, 2, '.', '');
        }

        $vendorPartyId = filled($payload['vendor_party_id'] ?? null) ? (string) $payload['vendor_party_id'] : null;
        if ($vendorPartyId !== null) {
            $vendorExists = Party::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereKey($vendorPartyId)
                ->whereNull('deleted_at')
                ->exists();
            $hasRole = PartyRole::query()
                ->where('company_id', $company->id)
                ->where('party_id', $vendorPartyId)
                ->whereIn('role', [PartyRoleType::GeneralVendor->value, PartyRoleType::Transporter->value, PartyRoleType::PumpVendor->value])
                ->whereNull('deleted_at')
                ->exists();
            if (! $vendorExists || ! $hasRole) {
                throw ValidationException::withMessages(['vendor_party_id' => 'Selected vendor/provider is invalid or inactive in this branch.']);
            }
        }

        $paymentStatus = filled($payload['payment_status'] ?? null) ? (string) $payload['payment_status'] : ($amount !== null && (float) $amount > 0 ? 'unpaid' : 'na');
        if (! in_array($paymentStatus, ['na', 'unpaid', 'paid'], true)) {
            throw ValidationException::withMessages(['payment_status' => 'Invalid payment status.']);
        }

        $paymentMode = filled($payload['payment_mode'] ?? null) ? (string) $payload['payment_mode'] : null;
        $bankCashId = filled($payload['bank_cash_account_id'] ?? null) ? (string) $payload['bank_cash_account_id'] : null;
        $paidAmount = '0.00';

        if ($paymentStatus === 'paid') {
            if ($amount === null || (float) $amount <= 0) {
                throw ValidationException::withMessages(['document_amount' => 'Enter a positive document amount when marking paid.']);
            }
            if ($bankCashId === null) {
                throw ValidationException::withMessages(['bank_cash_account_id' => 'Bank/Cash account is required when payment status is paid.']);
            }
            $accountOk = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->whereKey($bankCashId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();
            if (! $accountOk) {
                throw ValidationException::withMessages(['bank_cash_account_id' => 'Selected Bank/Cash account is invalid for this company.']);
            }
            $paidAmount = $amount;
            $paymentMode ??= 'bank_transfer';
        } elseif ($paymentStatus === 'unpaid' && $vendorPartyId === null && $amount !== null && (float) $amount > 0) {
            throw ValidationException::withMessages(['vendor_party_id' => 'Vendor / Service Provider is required for unpaid credit document expenses.']);
        }

        $reminderOverride = null;
        if (array_key_exists('reminder_days_override', $payload) && $payload['reminder_days_override'] !== null && $payload['reminder_days_override'] !== '') {
            $raw = $payload['reminder_days_override'];
            if (is_string($raw)) {
                $raw = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
            if (is_array($raw) && $raw !== []) {
                $days = array_values(array_unique(array_map(static fn (mixed $v): int => max(0, (int) $v), $raw)));
                rsort($days);
                $reminderOverride = $days;
            }
        }

        return [
            'document_number' => $docNumber,
            'issuing_authority' => filled($payload['issuing_authority'] ?? null) ? trim((string) $payload['issuing_authority']) : null,
            'issue_date' => $issueDate,
            'effective_date' => $effectiveDate,
            'expiry_date' => $expiryDate,
            'document_amount' => $amount,
            'vendor_party_id' => $vendorPartyId,
            'payment_status' => $paymentStatus,
            'payment_mode' => $paymentMode,
            'bank_cash_account_id' => $bankCashId,
            'paid_amount' => $paidAmount,
            'reminder_days_override' => $reminderOverride,
            'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
        ];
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
