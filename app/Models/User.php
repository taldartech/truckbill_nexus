<?php

namespace App\Models;

use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Identity\Exceptions\IdentityHardDeleteProhibitedException;
use App\Domains\Identity\Exceptions\IdentityRestoreProhibitedException;
use App\Domains\Identity\Exceptions\IdentityTypeBoundaryException;
use App\Domains\Rbac\InternalSystemRoles;
use App\Support\Time\PersistsUtcTimestamps;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * Global login identity (ADR-005). Mutually exclusive Internal / Customer type.
 *
 * Super Admin is the protected Internal system role `internal.super_admin`.
 * Ordinary Internal/Customer roles are database-managed in Permission Master.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property IdentityType|null $identity_type
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property int $web_session_version
 * @property string|null $mru_owned_company_id
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PersistsUtcTimestamps, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'web_session_version' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'identity_type' => IdentityType::class,
            'web_session_version' => 'integer',
            'deactivated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            $user->assertIdentityTypeBoundary();
        });
    }

    public function isInternal(): bool
    {
        return $this->identity_type === IdentityType::Internal;
    }

    public function isCustomer(): bool
    {
        return $this->identity_type === IdentityType::Customer;
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function isActive(): bool
    {
        return ! $this->isDeactivated() && ! $this->trashed();
    }

    /**
     * Super Admin privilege is the active protected Internal system role.
     */
    public function isSuperAdmin(): bool
    {
        if (! $this->isInternal() || ! $this->exists) {
            return false;
        }

        return InternalRoleAssignment::query()
            ->where('user_id', $this->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', function ($query): void {
                $query->where('slug', InternalSystemRoles::SUPER_ADMIN)
                    ->whereNull('deactivated_at');
            })
            ->exists();
    }

    /**
     * Company Owner is a protected company designation (P2-WS-2), not an identity type or role.
     */
    public function isCompanyOwnerDesignation(): bool
    {
        return false;
    }

    /**
     * Server-side MRU owned company preference (PO-DEC-P2-REVIEW-006). Not authorization.
     *
     * @return BelongsTo<Company, $this>
     */
    public function mruOwnedCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'mru_owned_company_id');
    }

    public function isLastActiveSuperAdmin(): bool
    {
        if (! $this->isSuperAdmin() || ! $this->isActive()) {
            return false;
        }

        return ! static::query()
            ->internal()
            ->superAdmins()
            ->active()
            ->whereKeyNot($this->getKey())
            ->exists();
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeInternal(Builder $query): Builder
    {
        return $query->where('identity_type', IdentityType::Internal->value);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeCustomer(Builder $query): Builder
    {
        return $query->where('identity_type', IdentityType::Customer->value);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('deactivated_at');
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeDeactivated(Builder $query): Builder
    {
        return $query->whereNotNull('deactivated_at');
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeSuperAdmins(Builder $query): Builder
    {
        return $query
            ->where('identity_type', IdentityType::Internal->value)
            ->whereIn('id', InternalRoleAssignment::query()
                ->select('user_id')
                ->whereNull('deactivated_at')
                ->whereHas('role', fn ($role) => $role
                    ->where('slug', InternalSystemRoles::SUPER_ADMIN)
                    ->whereNull('deactivated_at')));
    }

    public function restore(): bool
    {
        throw new IdentityRestoreProhibitedException(
            'Identity restoration is prohibited (DEC-003 / ADR-004).'
        );
    }

    public function forceDelete(): bool
    {
        throw new IdentityHardDeleteProhibitedException(
            'Hard deletion of identities is prohibited (DEC-003 / ADR-004).'
        );
    }

    private function assertIdentityTypeBoundary(): void
    {
        if ($this->identity_type === null) {
            throw new IdentityTypeBoundaryException('Identity type is required.');
        }

        if ($this->identity_type === IdentityType::Customer && $this->exists && $this->isSuperAdmin()) {
            throw new IdentityTypeBoundaryException(
                'Customer identities cannot hold Super Admin privilege.'
            );
        }
    }
}
