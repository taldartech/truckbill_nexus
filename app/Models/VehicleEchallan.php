<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Saved ULIP E-Challan snapshot for one Truck Master vehicle.
 *
 * @property string $id
 * @property string $company_id
 * @property string $vehicle_id
 * @property string $challan_no
 * @property string $list_bucket
 * @property string|null $challan_status
 * @property string|null $challan_date_time
 * @property string|null $challan_place
 * @property string|null $state_code
 * @property string|null $department
 * @property string|null $owner_name
 * @property string|null $name_of_violator
 * @property string|null $driver_name
 * @property string|null $dl_no
 * @property string|null $fine_imposed
 * @property string|null $amount_of_fine_imposed
 * @property string|null $received_amount
 * @property string|null $receipt_no
 * @property string|null $remark
 * @property string|null $sent_to_reg_court
 * @property string|null $sent_to_virtual_court
 * @property string|null $sent_to_court_on
 * @property string|null $date_of_proceeding
 * @property string|null $court_name
 * @property string|null $court_address
 * @property string|null $rto_distric_name
 * @property string|null $document_impounded
 * @property list<array{act: string|null, name: string|null}>|null $offence_details
 * @property Carbon $last_fetched_at
 */
class VehicleEchallan extends Model
{
    public const BUCKET_PENDING = 'pending';

    public const BUCKET_DISPOSED = 'disposed';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'vehicle_id',
        'challan_no',
        'list_bucket',
        'challan_status',
        'challan_date_time',
        'challan_place',
        'state_code',
        'department',
        'owner_name',
        'name_of_violator',
        'driver_name',
        'dl_no',
        'fine_imposed',
        'amount_of_fine_imposed',
        'received_amount',
        'receipt_no',
        'remark',
        'sent_to_reg_court',
        'sent_to_virtual_court',
        'sent_to_court_on',
        'date_of_proceeding',
        'court_name',
        'court_address',
        'rto_distric_name',
        'document_impounded',
        'offence_details',
        'last_fetched_at',
    ];

    protected function casts(): array
    {
        return [
            'offence_details' => 'array',
            'last_fetched_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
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
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
