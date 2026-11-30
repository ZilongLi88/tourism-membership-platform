<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ManualVipGrant extends Model
{
    use HasUuids;

    protected $table = 'manual_vip_grants';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['*'];

    public $timestamps = false;

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'granted_at' => 'immutable_datetime',
            'effective_from' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'granted_by', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'revoked_by', 'id');
    }

    /**
     * @return HasMany<MembershipHistory, $this>
     */
    public function membershipHistory(): HasMany
    {
        return $this->hasMany(MembershipHistory::class, 'manual_grant_id', 'id');
    }

    /**
     * @return HasMany<BookingParticipant, $this>
     */
    public function participantSnapshots(): HasMany
    {
        return $this->hasMany(BookingParticipant::class, 'snapshot_manual_grant_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('customer_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeUnrevoked(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('revoked_at'));
    }

    /**
     * @return HasMany<ReferralRewardEvent, $this>
     */
    public function referralRewardSnapshots(): HasMany
    {
        return $this->hasMany(ReferralRewardEvent::class, 'manual_grant_id_snapshot', 'id');
    }

    /**
     * @return HasMany<VipActivityRegistration, $this>
     */
    public function activityRegistrationSnapshots(): HasMany
    {
        return $this->hasMany(VipActivityRegistration::class, 'manual_grant_id_snapshot', 'id');
    }
}
