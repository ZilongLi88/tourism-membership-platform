<?php

namespace App\Models;

use App\Enums\BonusDayOutcome;
use App\Enums\EligibilityOutcome;
use App\Enums\FirstQualifyingState;
use App\Enums\MembershipLevel;
use App\Enums\MemberStatus;
use App\Enums\ProcessingStatus;
use App\Enums\QualificationSource;
use App\Enums\RegistrationState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class ReferralRewardEvent extends Model
{
    use HasUuids;

    protected $table = 'referral_reward_events';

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
            'first_qualifying_state_snapshot' => FirstQualifyingState::class,
            'is_first_qualifying_completion' => 'boolean',
            'event_business_date' => 'immutable_date:Y-m-d',
            'eligibility_snapshot_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'registration_state_snapshot' => RegistrationState::class,
            'member_status_snapshot' => MemberStatus::class,
            'membership_level_snapshot' => MembershipLevel::class,
            'pre_event_qualifying_days' => 'integer',
            'qualifying_travel_days' => 'integer',
            'reward_rate' => 'integer',
            'calculated_suns' => 'integer',
            'qualification_source_snapshot' => QualificationSource::class,
            'eligibility_outcome' => EligibilityOutcome::class,
            'bonus_day_outcome' => BonusDayOutcome::class,
            'processing_status' => ProcessingStatus::class,
        ];
    }

    /**
     * @return BelongsTo<ReferralRelationshipHistory, $this>
     */
    public function relationshipHistory(): BelongsTo
    {
        return $this->belongsTo(ReferralRelationshipHistory::class, 'relationship_history_id', 'id');
    }

    /**
     * Navigation by id; PostgreSQL enforces the complete Customer ownership tuple.
     *
     * @return BelongsTo<BookingParticipant, $this>
     */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(BookingParticipant::class, 'participant_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referrer_customer_id_snapshot', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function referredCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referred_customer_id_snapshot', 'id');
    }

    /**
     * Navigation by id; PostgreSQL enforces the complete Customer ownership tuple.
     *
     * @return BelongsTo<ManualVipGrant, $this>
     */
    public function snapshotManualGrant(): BelongsTo
    {
        return $this->belongsTo(ManualVipGrant::class, 'manual_grant_id_snapshot', 'id');
    }

    /**
     * @return HasOne<ReferralBonusDay, $this>
     */
    public function bonusDay(): HasOne
    {
        return $this->hasOne(ReferralBonusDay::class, 'referral_reward_event_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopePending(Builder $query): void
    {
        $query->where($this->qualifyColumn('processing_status'), ProcessingStatus::Pending);
    }

    /** @param Builder<static> $query */
    public function scopeNeedingReview(Builder $query): void
    {
        $query->where($this->qualifyColumn('processing_status'), ProcessingStatus::NeedsReview);
    }

    /** @param Builder<static> $query */
    public function scopeForParticipant(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('participant_id'), $id);
    }

    /**
     * @return HasOne<SunTransaction, $this>
     */
    public function sunTransaction(): HasOne
    {
        return $this->hasOne(SunTransaction::class, 'referral_reward_event_id', 'id');
    }
}
