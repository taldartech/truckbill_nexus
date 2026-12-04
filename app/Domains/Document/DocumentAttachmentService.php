<?php

namespace App\Domains\Document;

use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Document\Exceptions\DocumentDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerDelivery;
use App\Models\Company;
use App\Models\DocumentAttachment;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared document attachment lifecycle (P3-WS-3) atop PrivateFileService.
 *
 * Parent-type authorization is enforced via DocumentParentAccess so operational
 * parents (LR / Trip / Broker Delivery) do not inherit Party Master mutate rights.
 */
final class DocumentAttachmentService
{
    public function __construct(
        private readonly MasterAccess $access = new MasterAccess,
        private readonly DocumentParentAccess $parentAccess = new DocumentParentAccess,
        private readonly PrivateFileService $files = new PrivateFileService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly DocumentTypeCatalog $catalog = new DocumentTypeCatalog,
    ) {}

    public function contextFor(Company $company, string $parentType, string $parentId): DocumentContext
    {
        return $this->catalog->contextFor($company, $parentType, $parentId);
    }

    /**
     * Authorize a new attachment on a parent: active (non-retired) parent type,
     * mutate permission, tenant-scoped parent and parent-specific state gates.
     */
    public function assertCanAttach(User $actor, Company $company, ?Branch $branch, string $parentType, string $parentId): void
    {
        $this->assertParentNotRetired($parentType);
        $this->parentAccess->assertCanMutate($actor, $company, $branch, $parentType);
        $this->assertParentAuthorized($company, $branch, $parentType, $parentId);
        $this->assertBrokerDeliveryMutable($company, $branch, $parentType, $parentId);
    }

    /**
     * Attach an already-stored private file to an approved parent record.
     */
    public function attachExistingFile(
        User $actor,
        Company $company,
        ?Branch $branch,
        string $parentType,
        string $parentId,
        StoredFile $file,
        ?string $documentType = null,
        ?string $label = null,
        string $remark = 'Attach document',
        ?DocumentValidity $validity = null,
    ): DocumentAttachment {
        $this->assertCanAttach($actor, $company, $branch, $parentType, $parentId);
        $validity = $this->assertDocumentTypeAllowed($company, $parentType, $parentId, $documentType, $validity);
        $this->assertFileUsable($file, $company);

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $parentType, $parentId, $file, $documentType, $label, $remark, $validity): DocumentAttachment {
            return $this->access->withTenant($actor, $company, $branch, function () use ($company, $branch, $parentType, $parentId, $file, $documentType, $label, $remark, $validity): DocumentAttachment {
                $attachment = DocumentAttachment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'parent_type' => $parentType,
                    'parent_id' => $parentId,
                    'stored_file_id' => $file->id,
                    'document_type' => $documentType,
                    'label' => $label,
                    'document_number' => $validity->documentNumber,
                    'issued_on' => $validity->issuedOn,
                    'expires_on' => $validity->expiresOn,
                    'version' => 1,
                    'supersedes_attachment_id' => null,
                    'counts_toward_storage' => true,
                    'is_current' => true,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    DocumentAttachment::class,
                    $attachment->id,
                    remark: $remark,
                    before: null,
                    after: $attachment->toArray(),
                );

                return $attachment;
            });
        });
    }

    /**
     * Upload a new private file and attach it in one authorized flow.
     */
    public function uploadAndAttach(
        User $actor,
        Company $company,
        ?Branch $branch,
        string $parentType,
        string $parentId,
        UploadedFile $upload,
        ?string $documentType = null,
        ?string $label = null,
        string $remark = 'Upload and attach document',
        ?DocumentValidity $validity = null,
    ): DocumentAttachment {
        $this->assertCanAttach($actor, $company, $branch, $parentType, $parentId);
        $this->assertDocumentTypeAllowed($company, $parentType, $parentId, $documentType, $validity);

        return $this->access->withTenant($actor, $company, $branch, function () use ($actor, $company, $branch, $parentType, $parentId, $upload, $documentType, $label, $remark, $validity): DocumentAttachment {
            $file = $this->files->store($upload);

            if (! $file->isDownloadable()) {
                // Failed/unsafe uploads must never count toward storage.
                throw new FileNotAvailableException('Uploaded file failed scan and cannot be attached.');
            }

            return $this->attachExistingFile(
                $actor,
                $company,
                $branch,
                $parentType,
                $parentId,
                $file,
                $documentType,
                $label,
                $remark,
                $validity,
            );
        });
    }

    /**
     * Replace the current attachment file; cleanup of superseded object only after success.
     */
    public function replace(
        User $actor,
        DocumentAttachment $attachment,
        UploadedFile $upload,
        string $remark = 'Replace document',
    ): DocumentAttachment {
        $company = $attachment->company()->firstOrFail();
        $branch = $attachment->branch_id !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($attachment->branch_id)->first()
            : null;

        $this->assertParentNotRetired($attachment->parent_type);
        $this->parentAccess->assertCanEdit($actor, $company, $branch, $attachment->parent_type);
        $this->assertParentAuthorized($company, $branch, $attachment->parent_type, $attachment->parent_id);
        $this->assertBrokerDeliveryMutable($company, $branch, $attachment->parent_type, $attachment->parent_id);

        return $this->access->withTenant($actor, $company, $branch, function () use ($company, $branch, $attachment, $upload, $remark): DocumentAttachment {
            // Store replacement first; only then mark supersession. Prior file stays for
            // version history and continues counting toward storage (Rules / P3-WS-3).
            $replacementFile = $this->files->store($upload);

            if (! $replacementFile->isDownloadable()) {
                throw new FileNotAvailableException('Replacement file is not available; original attachment retained.');
            }

            return $this->auditedTransaction->run(function () use ($company, $branch, $attachment, $replacementFile, $remark): DocumentAttachment {
                $before = $attachment->toArray();
                $attachment->is_current = false;
                $attachment->save();

                $next = DocumentAttachment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch !== null ? $branch->id : $attachment->branch_id,
                    'parent_type' => $attachment->parent_type,
                    'parent_id' => $attachment->parent_id,
                    'stored_file_id' => $replacementFile->id,
                    'document_type' => $attachment->document_type,
                    'label' => $attachment->label,
                    'document_number' => $attachment->document_number,
                    'issued_on' => $attachment->issued_on,
                    'expires_on' => $attachment->expires_on,
                    'version' => ((int) $attachment->version) + 1,
                    'supersedes_attachment_id' => $attachment->id,
                    'counts_toward_storage' => true,
                    'is_current' => true,
                ]);

                $this->audit->write(
                    AuditAction::Updated,
                    DocumentAttachment::class,
                    $next->id,
                    remark: $remark,
                    before: $before,
                    after: $next->toArray(),
                );

                return $next;
            });
        });
    }

    public function download(User $actor, DocumentAttachment $attachment, ?Branch $branchContext = null): StreamedResponse
    {
        $company = $attachment->company()->firstOrFail();
        $branch = $attachment->branch_id !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($attachment->branch_id)->first()
            : ($branchContext ?? $this->access->resolveActorBranch($actor, $company));

        if ($branch === null || $branch->company_id !== $company->id) {
            throw new DocumentDomainException('Branch context is required to download documents.');
        }

        if ($branchContext !== null
            && ! DocumentParentTypes::isMasterParent($attachment->parent_type)
            && ! in_array($attachment->parent_type, [DocumentParentTypes::VEHICLE_DOCUMENT, DocumentParentTypes::INVENTORY_PURCHASE, DocumentParentTypes::TYRE_ASSET, DocumentParentTypes::BATTERY_ASSET, DocumentParentTypes::VEHICLE_MAINTENANCE, DocumentParentTypes::JOB_CARD], true)
            && $branch->id !== $branchContext->id) {
            throw new DocumentDomainException('Document does not belong to the active branch.');
        }

        $this->parentAccess->assertCanView($actor, $company, $branch, $attachment->parent_type);
        $this->assertParentAuthorized($company, $branch, $attachment->parent_type, $attachment->parent_id, forMutation: false);

        $file = $attachment->storedFile()->firstOrFail();
        if ($file->company_id !== $company->id) {
            throw new DocumentDomainException('Stored file does not belong to attachment company.');
        }

        return $this->access->withTenant($actor, $company, $branch, function () use ($file): StreamedResponse {
            return $this->files->download($file);
        });
    }

    /**
     * Soft-delete attachment metadata; retained soft-deleted parents keep storage accounting.
     */
    public function softDelete(User $actor, DocumentAttachment $attachment, string $remark, bool $retainStorageCount = true, ?Branch $branchContext = null): void
    {
        $company = $attachment->company()->firstOrFail();
        $branch = $attachment->branch_id !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($attachment->branch_id)->first()
            : $branchContext;

        if ($branchContext !== null
            && $branch !== null
            && ! DocumentParentTypes::isMasterParent($attachment->parent_type)
            && ! in_array($attachment->parent_type, [DocumentParentTypes::VEHICLE_DOCUMENT, DocumentParentTypes::INVENTORY_PURCHASE, DocumentParentTypes::TYRE_ASSET, DocumentParentTypes::BATTERY_ASSET, DocumentParentTypes::VEHICLE_MAINTENANCE, DocumentParentTypes::JOB_CARD], true)
            && $branch->id !== $branchContext->id) {
            throw new DocumentDomainException('Document does not belong to the active branch.');
        }

        $this->assertParentNotRetired($attachment->parent_type);
        $this->parentAccess->assertCanDelete($actor, $company, $branch, $attachment->parent_type);
        $this->assertParentAuthorized($company, $branch, $attachment->parent_type, $attachment->parent_id, forMutation: true);

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $attachment, $remark, $retainStorageCount): void {
            $this->access->withTenant($actor, $company, $branch, function () use ($attachment, $remark, $retainStorageCount): void {
                $before = $attachment->toArray();
                $attachment->is_current = false;
                if (! $retainStorageCount) {
                    $attachment->counts_toward_storage = false;
                }
                $attachment->save();
                $attachment->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    DocumentAttachment::class,
                    $attachment->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @return Collection<int, DocumentAttachment>
     */
    public function listForParent(User $actor, Company $company, Branch $branch, string $parentType, string $parentId, bool $currentOnly = true): Collection
    {
        $this->parentAccess->assertCanView($actor, $company, $branch, $parentType);
        $this->assertParentAuthorized($company, $branch, $parentType, $parentId, forMutation: false);

        $builder = DocumentAttachment::query()
            ->where('company_id', $company->id)
            ->where('parent_type', $parentType)
            ->where('parent_id', $parentId)
            ->orderByDesc('version');

        if ($currentOnly) {
            $builder->where('is_current', true);
        }

        return $builder->get();
    }

    /**
     * Storage usage foundations for reconciliation (bytes counted by company).
     *
     * @return array{company_id: string, attachment_count: int, file_bytes: int, soft_deleted_retained_bytes: int}
     */
    public function storageUsage(Company $company): array
    {
        $rows = DocumentAttachment::withTrashed()
            ->where('company_id', $company->id)
            ->where('counts_toward_storage', true)
            ->get(['id', 'stored_file_id', 'deleted_at']);

        $fileIds = $rows->pluck('stored_file_id')->unique()->values();
        $bytesByFile = StoredFile::query()
            ->whereIn('id', $fileIds)
            ->pluck('size_bytes', 'id');

        $total = 0;
        $retained = 0;
        foreach ($rows as $row) {
            $size = (int) ($bytesByFile[$row->stored_file_id] ?? 0);
            $total += $size;
            if ($row->deleted_at !== null) {
                $retained += $size;
            }
        }

        return [
            'company_id' => $company->id,
            'attachment_count' => $rows->count(),
            'file_bytes' => $total,
            'soft_deleted_retained_bytes' => $retained,
        ];
    }

    /**
     * Reconcile counted attachment files vs raw stored_files for a company.
     *
     * @return array{company_id: string, counted_bytes: int, raw_available_bytes: int, delta_bytes: int}
     */
    public function reconcileStorage(Company $company): array
    {
        $usage = $this->storageUsage($company);
        $raw = (int) StoredFile::query()
            ->where('company_id', $company->id)
            ->whereNotNull('available_at')
            ->sum('size_bytes');

        return [
            'company_id' => $company->id,
            'counted_bytes' => $usage['file_bytes'],
            'raw_available_bytes' => $raw,
            'delta_bytes' => $raw - $usage['file_bytes'],
        ];
    }

    private function assertParentNotRetired(string $parentType): void
    {
        if (DocumentParentTypes::isRetired($parentType)) {
            throw new DocumentDomainException('Documents are retired for this record type; existing files remain available read-only.');
        }
    }

    /**
     * Document type must belong to the parent's catalog; validity metadata is kept only
     * for validity-tracked types and expiry is mandatory for expiring types.
     */
    private function assertDocumentTypeAllowed(
        Company $company,
        string $parentType,
        string $parentId,
        ?string $documentType,
        ?DocumentValidity $validity,
    ): DocumentValidity {
        if (! $this->catalog->contextFor($company, $parentType, $parentId)->allows($documentType)) {
            throw new DocumentDomainException('Document type is not allowed for this record.');
        }

        if (! DocumentTypeCatalog::tracksValidity($documentType)) {
            return new DocumentValidity;
        }

        $validity ??= new DocumentValidity;

        if (DocumentTypeCatalog::requiresExpiry($documentType) && $validity->expiresOn === null) {
            throw new DocumentDomainException('Expiry date is required for '.DocumentTypeCatalog::label($documentType).'.');
        }

        if ($validity->issuedOn !== null && $validity->expiresOn !== null && $validity->expiresOn->lessThan($validity->issuedOn)) {
            throw new DocumentDomainException('Expiry date cannot be before the issue date.');
        }

        return $validity;
    }

    private function assertFileUsable(StoredFile $file, Company $company): void
    {
        if ($file->company_id !== $company->id) {
            throw new DocumentDomainException('Cannot attach a file from another company.');
        }

        if (! $file->isDownloadable()) {
            throw new FileNotAvailableException('Unscanned or unsafe files cannot be attached or downloaded.');
        }

        // Prevent double-counting the same stored file as multiple current attachments.
        $already = DocumentAttachment::query()
            ->where('stored_file_id', $file->id)
            ->where('counts_toward_storage', true)
            ->exists();

        if ($already) {
            throw new DocumentDomainException('Stored file is already attached and counted toward storage.');
        }
    }

    /**
     * Parent must resolve within company (and branch, when operational) scope.
     */
    private function assertParentAuthorized(Company $company, ?Branch $branch, string $parentType, string $parentId, bool $forMutation = true): void
    {
        if (! DocumentParentTypes::isSupported($parentType)) {
            throw new DocumentDomainException('Unsupported document parent type.');
        }

        if ($parentType === DocumentParentTypes::LORRY_RECEIPT) {
            $lrQuery = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->whereKey($parentId)
                ->whereNull('deleted_at');
            if ($branch !== null) {
                $lrQuery->where('branch_id', $branch->id);
            }
            $lr = $lrQuery->first();
            if ($lr === null) {
                throw new DocumentDomainException('Parent record not found in company scope.');
            }
            $capability = match ($lr->workflow_context) {
                LrWorkflowContext::OwnFleet => CompanyCapabilities::OWNFLEET_LR,
                LrWorkflowContext::Partload => CompanyCapabilities::PARTLOAD_LR,
                default => CompanyCapabilities::BROKER_LR,
            };
            $resolver = app(CompanyCapabilityResolver::class);
            $allowed = $forMutation
                ? $resolver->allowsMutate($company, $capability)
                : $resolver->allowsRead($company, $capability);
            if (! $allowed) {
                throw new DocumentDomainException($resolver->denyMessage($company, $capability));
            }

            return;
        }

        $exists = match ($parentType) {
            DocumentParentTypes::PARTY => DB::table('parties')->where('company_id', $company->id)->where('id', $parentId)->whereNull('deleted_at')->exists(),
            DocumentParentTypes::VEHICLE => DB::table('vehicles')->where('company_id', $company->id)->where('id', $parentId)->whereNull('deleted_at')->exists(),
            DocumentParentTypes::BANK_CASH_ACCOUNT => DB::table('bank_cash_accounts')->where('company_id', $company->id)->where('id', $parentId)->whereNull('deleted_at')->exists(),
            DocumentParentTypes::STATION => DB::table('stations')
                ->where('owner_user_id', $company->owner_user_id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            DocumentParentTypes::TRIP => $this->operationalParentExists('trips', $company, $branch, $parentId),
            DocumentParentTypes::BROKER_DELIVERY => $this->operationalParentExists('broker_deliveries', $company, $branch, $parentId),
            DocumentParentTypes::COMPANY_RECORD => $parentId === $company->id,
            DocumentParentTypes::VEHICLE_DOCUMENT => DB::table('vehicle_documents')
                ->where('company_id', $company->id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            DocumentParentTypes::INVENTORY_PURCHASE => DB::table('inventory_purchases')
                ->where('company_id', $company->id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            DocumentParentTypes::TYRE_ASSET => DB::table('tyres')
                ->where('company_id', $company->id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            DocumentParentTypes::BATTERY_ASSET => DB::table('batteries')
                ->where('company_id', $company->id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            DocumentParentTypes::VEHICLE_MAINTENANCE => DB::table('vehicle_maintenance_records')
                ->where('company_id', $company->id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            DocumentParentTypes::JOB_CARD => DB::table('job_cards')
                ->where('company_id', $company->id)
                ->where('id', $parentId)
                ->whereNull('deleted_at')
                ->exists(),
            default => false,
        };

        if (! $exists) {
            throw new DocumentDomainException('Parent record not found in company scope.');
        }
    }

    private function operationalParentExists(string $table, Company $company, ?Branch $branch, string $parentId): bool
    {
        $query = DB::table($table)
            ->where('company_id', $company->id)
            ->where('id', $parentId)
            ->whereNull('deleted_at');

        if ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        return $query->exists();
    }

    /**
     * POD / supporting files attach only while Memo Assigned or Delivered.
     */
    private function assertBrokerDeliveryMutable(Company $company, ?Branch $branch, string $parentType, string $parentId): void
    {
        if ($parentType !== DocumentParentTypes::BROKER_DELIVERY) {
            return;
        }

        $query = BrokerDelivery::query()
            ->where('company_id', $company->id)
            ->whereKey($parentId);

        if ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        $delivery = $query->first();
        if ($delivery === null) {
            throw new DocumentDomainException('Parent record not found in company scope.');
        }

        if (
            $delivery->status !== BrokerDeliveryStatus::Delivered
            && $delivery->status !== BrokerDeliveryStatus::MemoAssigned
        ) {
            throw new DocumentDomainException('POD can only attach to memo-assigned or delivered records.');
        }
    }
}
