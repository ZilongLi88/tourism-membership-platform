<?php

namespace App\Models;

use App\Enums\EligibilityOutcome;
use App\Enums\MembershipLevel;
use App\Enums\MemberStatus;
use App\Enums\ParticipantTravelStatus;
use App\Enums\QualificationSource;
use App\Enums\RegistrationState;
use App\Enums\SettlementStatus;
use App\Enums\SunTransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class BookingParticipant extends Model
{
    use HasUuids;

    protected $table = 'booking_participants';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['*'];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'travel_status' => ParticipantTravelStatus::class,
            'status_recorded_at' => 'immutable_datetime',
            'actual_completed_at' => 'immutable_datetime',
            'completion_confirmed_at' => 'immutable_datetime',
            'membership_snapshot_at' => 'immutable_datetime',
            'own_settled_at' => 'immutable_datetime',
            'price_snapshot_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'actual_completed_on' => 'immutable_date:Y-m-d',
            'registration_state_snapshot' => RegistrationState::class,
            'member_status_snapshot' => MemberStatus::class,
            'membership_level_snapshot' => MembershipLevel::class,
            'snapshot_qualification_source' => QualificationSource::class,
            'own_reward_rate' => 'integer',
            'own_qualifying_travel_days' => 'integer',
            'own_calculated_suns' => 'integer',
            'suns_used_total' => 'integer',
            'own_eligibility_outcome' => EligibilityOutcome::class,
            'settlement_status' => SettlementStatus::class,
            'boat_ferry_amount' => 'decimal:2',
            'pricing_membership_status' => MembershipLevel::class,
            'vip_discount_rate_snapshot' => 'decimal:6',
            'vip_discount_amount_snapshot' => 'decimal:2',
            'tour_fee_amount' => 'decimal:2',
            'ticket_fee_amount' => 'decimal:2',
            'cash_amount' => 'decimal:2',
            'sun_discount_amount_total' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<SystemSetting, $this> */
    public function pricingSetting(): BelongsTo
    {
        return $this->belongsTo(SystemSetting::class, 'vip_discount_setting_id', 'id');
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id', 'id');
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
    public function statusRecorder(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'status_recorded_by', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function completionConfirmer(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'completion_confirmed_by', 'id');
    }

    /**
     * @return HasMany<Customer, $this>
     */
    public function firstEvidenceCustomers(): HasMany
    {
        return $this->hasMany(Customer::class, 'first_qualifying_participant_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeTravelled(Builder $query): void
    {
        $query->where($this->qualifyColumn('travel_status'), ParticipantTravelStatus::Travelled);
    }

    /** @param Builder<static> $query */
    public function scopeForBooking(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('booking_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeForCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('customer_id'), $id);
    }

    /**
     * Navigation by id; PostgreSQL enforces the complete Customer ownership tuple.
     *
     * @return BelongsTo<ManualVipGrant, $this>
     */
    public function snapshotManualGrant(): BelongsTo
    {
        return $this->belongsTo(ManualVipGrant::class, 'snapshot_manual_grant_id', 'id');
    }

    /**
     * @return HasMany<TravelDayFact, $this>
     */
    public function travelDayFacts(): HasMany
    {
        return $this->hasMany(TravelDayFact::class, 'participant_id', 'id');
    }

    /**
     * @return HasMany<ReferralRewardEvent, $this>
     */
    public function referralRewardEvents(): HasMany
    {
        return $this->hasMany(ReferralRewardEvent::class, 'participant_id', 'id');
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'participant_id', 'id');
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function sunTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'source_participant_id', 'id');
    }

    /**
     * @return HasMany<SunRedemptionAllocation, $this>
     */
    public function redemptionAllocations(): HasMany
    {
        return $this->hasMany(SunRedemptionAllocation::class, 'participant_id', 'id');
    }

    /** @return HasMany<SunTransaction, $this> */
    public function ownRewardTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'source_participant_id', 'id')
            ->where('transaction_type', SunTransactionType::OwnTravelReward);
    }

    /** Legacy trip-wide navigation only; daily callers use ownRewardTransactions.
     * @return HasOne<SunTransaction, $this> */
    public function ownRewardTransaction(): HasOne
    {
        return $this->hasOne(SunTransaction::class, 'source_participant_id', 'id')->whereNull('source_travel_day_fact_id')
            ->where('transaction_type', SunTransactionType::OwnTravelReward);
    }
}
