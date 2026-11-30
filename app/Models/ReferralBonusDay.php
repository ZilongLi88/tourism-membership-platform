<?php

namespace App\Models;

use App\Enums\ValidityStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ReferralBonusDay extends Model
{
    use HasUuids;

    protected $table = 'referral_bonus_days';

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
            'effective_date' => 'immutable_date:Y-m-d',
            'created_at' => 'immutable_datetime',
            'validity_status' => ValidityStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'beneficiary_customer_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function referredCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referred_customer_id_snapshot', 'id');
    }

    /**
     * @return BelongsTo<ReferralRelationshipHistory, $this>
     */
    public function relationshipHistory(): BelongsTo
    {
        return $this->belongsTo(ReferralRelationshipHistory::class, 'relationship_history_id', 'id');
    }

    /**
     * @return BelongsTo<ReferralRewardEvent, $this>
     */
    public function referralRewardEvent(): BelongsTo
    {
        return $this->belongsTo(ReferralRewardEvent::class, 'referral_reward_event_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeValid(Builder $query): void
    {
        $query->where($this->qualifyColumn('validity_status'), ValidityStatus::Valid);
    }

    /** @param Builder<static> $query */
    public function scopeForBeneficiary(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('beneficiary_customer_id'), $id);
    }
}
