<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $vehicle_id
 * @property string $vehicle_document_type_id
 * @property string|null $document_number
 * @property string|null $issuing_authority
 * @property CarbonImmutable|null $issue_date
 * @property CarbonImmutable|null $effective_date
 * @property CarbonImmutable|null $expiry_date
 * @property string|null $document_amount
 * @property string|null $vendor_party_id
 * @property string $payment_status
 * @property string|null $payment_mode
 * @property string|null $bank_cash_account_id
 * @property string $paid_amount
 * @property string|null $document_attachment_id
 * @property int $version
 * @property string|null $root_document_id
 * @property string|null $previous_document_id
 * @property bool $is_current
 * @property bool $is_renewal_pending
 * @property CarbonImmutable|null $superseded_at
 * @property array<int, int>|null $reminder_days_override
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 * @property int|null $updated_by_user_id
 */
class VehicleDocument extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'vehicle_id',
        'vehicle_document_type_id',
        'document_number',
        'issuing_authority',
        'issue_date',
        'effective_date',
        'expiry_date',
        'document_amount',
        'vendor_party_id',
        'payment_status',
        'payment_mode',
        'bank_cash_account_id',
        'paid_amount',
        'document_attachment_id',
        'version',
        'root_document_id',
        'previous_document_id',
        'is_current',
        'is_renewal_pending',
        'superseded_at',
        'reminder_days_override',
        'remarks',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'immutable_date',
            'effective_date' => 'immutable_date',
            'expiry_date' => 'immutable_date',
            'document_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'version' => 'integer',
            'is_current' => 'boolean',
            'is_renewal_pending' => 'boolean',
            'superseded_at' => 'immutable_datetime',
            'reminder_days_override' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('root_document_id'))) {
                $model->setAttribute('root_document_id', $model->getAttribute('id'));
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * @return BelongsTo<VehicleDocumentType, $this>
     */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(VehicleDocumentType::class, 'vehicle_document_type_id');
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }

    /**
     * @return BelongsTo<BankCashAccount, $this>
     */
    public function bankCashAccount(): BelongsTo
    {
        return $this->belongsTo(BankCashAccount::class, 'bank_cash_account_id');
    }

    /**
     * @return BelongsTo<DocumentAttachment, $this>
     */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(DocumentAttachment::class, 'document_attachment_id');
    }

    /**
     * @return BelongsTo<VehicleDocument, $this>
     */
    public function previousDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_document_id');
    }

    /**
     * @return HasMany<VehicleDocumentReminderLog, $this>
     */
    public function reminderLogs(): HasMany
    {
        return $this->hasMany(VehicleDocumentReminderLog::class, 'vehicle_document_id');
    }

    /**
     * Effective reminder lead-days policy (document override or document type policy).
     *
     * @return list<int>
     */
    public function effectiveReminderDays(): array
    {
        $override = $this->reminder_days_override;
        if (is_array($override) && $override !== []) {
            $cleaned = array_values(array_unique(array_map(
                static fn (mixed $v): int => max(0, (int) $v),
                $override,
            )));
            rsort($cleaned);

            return $cleaned;
        }

        return $this->documentType?->normalizedReminderDays() ?? [30, 15, 7, 1, 0];
    }

    /**
     * Authoritative derived document status (§18).
     */
    public function derivedStatus(CarbonInterface $companyToday): VehicleDocumentStatus
    {
        if (! $this->is_current || $this->superseded_at !== null) {
            return VehicleDocumentStatus::Superseded;
        }

        if ($this->is_renewal_pending) {
            return VehicleDocumentStatus::RenewalPending;
        }

        $type = $this->documentType;
        if (($type !== null && ! $type->is_expiry_applicable) || $this->expiry_date === null) {
            return VehicleDocumentStatus::Valid;
        }

        $today = CarbonImmutable::instance($companyToday)->startOfDay();
        $expiry = $this->expiry_date->startOfDay();

        if ($expiry->lessThan($today)) {
            return VehicleDocumentStatus::Expired;
        }

        $leadDays = $this->effectiveReminderDays();
        $soonThreshold = $leadDays !== [] ? max($leadDays) : 30;
        if ($soonThreshold > 0 && $expiry->lessThanOrEqualTo($today->addDays($soonThreshold))) {
            return VehicleDocumentStatus::ExpiringSoon;
        }

        if ($expiry->equalTo($today)) {
            return VehicleDocumentStatus::ExpiringSoon;
        }

        return VehicleDocumentStatus::Valid;
    }

    public function daysUntilExpiry(CarbonInterface $companyToday): ?int
    {
        if ($this->expiry_date === null) {
            return null;
        }

        $today = CarbonImmutable::instance($companyToday)->startOfDay();

        return (int) $today->diffInDays($this->expiry_date->startOfDay(), false);
    }
}
