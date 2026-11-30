<?php

namespace App\Models;

use App\Enums\ReferralRelationshipStatus;
use App\Enums\ReferralSourceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ReferralRelationshipHistory extends Model
{
    use HasUuids;

    protected $table = 'referral_relationship_history';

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
            'version' => 'integer',
            'relationship_status' => ReferralRelationshipStatus::class,
            'source_type' => ReferralSourceType::class,
            'submitted_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'effective_from' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ReferralRelationship, $this>
     */
    public function relationship(): BelongsTo
    {
        return $this->belongsTo(ReferralRelationship::class, 'relationship_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function oldReferrer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'old_referrer_customer_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function newReferrer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'new_referrer_customer_id', 'id');
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function sourceBooking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'source_booking_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function submittedByCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'submitted_by_customer_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'confirmed_by', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'changed_by', 'id');
    }

    /**
     * @return HasMany<ReferralRewardEvent, $this>
     */
    public function rewardEvents(): HasMany
    {
        return $this->hasMany(ReferralRewardEvent::class, 'relationship_history_id', 'id');
    }

    /**
     * @return HasMany<ReferralBonusDay, $this>
     */
    public function bonusDays(): HasMany
    {
        return $this->hasMany(ReferralBonusDay::class, 'relationship_history_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeConfirmed(Builder $query): void
    {
        $query->where($this->qualifyColumn('relationship_status'), ReferralRelationshipStatus::Confirmed);
    }

    /** @param Builder<static> $query */
    public function scopeForRelationship(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('relationship_id'), $id);
    }
}
