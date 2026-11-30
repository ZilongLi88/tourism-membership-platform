<?php

namespace App\Models;

use App\Enums\FirstQualifyingState;
use App\Enums\MemberStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Customer extends Model
{
    use HasUuids;

    protected $table = 'customers';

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
            'date_of_birth' => 'immutable_date:Y-m-d',
            'phone_verified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'registered_at' => 'immutable_datetime',
            'first_qualifying_completed_at' => 'immutable_datetime',
            'first_qualifying_verified_at' => 'immutable_datetime',
            'first_qualifying_completed_on' => 'immutable_date:Y-m-d',
            'member_status' => MemberStatus::class,
            'first_qualifying_state' => FirstQualifyingState::class,
        ];
    }

    /** @return HasOne<AuthAccount, $this> */
    public function authAccount(): HasOne
    {
        return $this->hasOne(AuthAccount::class, 'customer_id', 'id');
    }

    /** @return HasMany<Operator, $this> */
    public function operators(): HasMany
    {
        return $this->hasMany(Operator::class, 'customer_id', 'id');
    }

    /** @return BelongsTo<Operator, $this> */
    public function firstQualifyingVerifier(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'first_qualifying_verified_by', 'id');
    }

    /**
     * Navigation by id; PostgreSQL also enforces the Customer ownership tuple.
     *
     * @return BelongsTo<BookingParticipant, $this>
     */
    public function firstQualifyingParticipant(): BelongsTo
    {
        return $this->belongsTo(BookingParticipant::class, 'first_qualifying_participant_id', 'id');
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'booker_customer_id', 'id');
    }

    /**
     * @return HasMany<BookingParticipant, $this>
     */
    public function participations(): HasMany
    {
        return $this->hasMany(BookingParticipant::class, 'customer_id', 'id');
    }

    /**
     * @return HasMany<ManualVipGrant, $this>
     */
    public function manualVipGrants(): HasMany
    {
        return $this->hasMany(ManualVipGrant::class, 'customer_id', 'id');
    }

    /**
     * @return HasMany<TravelDayFact, $this>
     */
    public function travelDayFacts(): HasMany
    {
        return $this->hasMany(TravelDayFact::class, 'customer_id', 'id');
    }

    /**
     * @return HasMany<MembershipHistory, $this>
     */
    public function membershipHistory(): HasMany
    {
        return $this->hasMany(MembershipHistory::class, 'customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralRelationship, $this>
     */
    public function referralRelationships(): HasMany
    {
        return $this->hasMany(ReferralRelationship::class, 'referred_customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function referralHistoryAsOldReferrer(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'old_referrer_customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function referralHistoryAsNewReferrer(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'new_referrer_customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function submittedReferralHistory(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'submitted_by_customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralRewardEvent, $this>
     */
    public function referralRewardEventsAsReferrer(): HasMany
    {
        return $this->hasMany(ReferralRewardEvent::class, 'referrer_customer_id_snapshot', 'id');
    }

    /**
     * @return HasMany<ReferralRewardEvent, $this>
     */
    public function referralRewardEventsAsReferred(): HasMany
    {
        return $this->hasMany(ReferralRewardEvent::class, 'referred_customer_id_snapshot', 'id');
    }

    /**
     * @return HasMany<ReferralBonusDay, $this>
     */
    public function referralBonusDays(): HasMany
    {
        return $this->hasMany(ReferralBonusDay::class, 'beneficiary_customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralBonusDay, $this>
     */
    public function referralBonusDaysAsReferred(): HasMany
    {
        return $this->hasMany(ReferralBonusDay::class, 'referred_customer_id_snapshot', 'id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function paymentsAsPayer(): HasMany
    {
        return $this->hasMany(Payment::class, 'payer_customer_id', 'id');
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function sunTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'customer_id', 'id');
    }

    /**
     * @return HasMany<VipActivityRegistration, $this>
     */
    public function activityRegistrations(): HasMany
    {
        return $this->hasMany(VipActivityRegistration::class, 'customer_id', 'id');
    }

    /**
     * @return HasMany<NotificationRecord, $this>
     */
    public function notificationRecords(): HasMany
    {
        return $this->hasMany(NotificationRecord::class, 'recipient_customer_id', 'id');
    }
}
