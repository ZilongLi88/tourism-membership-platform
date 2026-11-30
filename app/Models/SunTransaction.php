<?php

namespace App\Models;

use App\Enums\MembershipLevel;
use App\Enums\SunTransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SunTransaction extends Model
{
    use HasUuids;

    protected $table = 'sun_transactions';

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
            'transaction_type' => SunTransactionType::class,
            'signed_suns' => 'integer',
            'reward_rate' => 'integer',
            'membership_level_snapshot' => MembershipLevel::class,
            'sun_value_snapshot' => 'decimal:6',
            'nzd_amount_snapshot' => 'decimal:2',
            'business_date' => 'immutable_date:Y-m-d',
            'posted_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<TravelDayFact, $this> */
    public function sourceTravelDayFact(): BelongsTo
    {
        return $this->belongsTo(TravelDayFact::class, 'source_travel_day_fact_id', 'id');
    }

    /** @return BelongsTo<MembershipHistory, $this> */
    public function membershipHistory(): BelongsTo
    {
        return $this->belongsTo(MembershipHistory::class, 'membership_history_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function sourceBooking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'source_booking_id', 'id');
    }

    /**
     * @return BelongsTo<BookingParticipant, $this>
     */
    public function sourceParticipant(): BelongsTo
    {
        return $this->belongsTo(BookingParticipant::class, 'source_participant_id', 'id');
    }

    /**
     * @return BelongsTo<ReferralRewardEvent, $this>
     */
    public function referralRewardEvent(): BelongsTo
    {
        return $this->belongsTo(ReferralRewardEvent::class, 'referral_reward_event_id', 'id');
    }

    /**
     * @return BelongsTo<SunTransaction, $this>
     */
    public function originalRedemption(): BelongsTo
    {
        return $this->belongsTo(SunTransaction::class, 'original_redemption_id', 'id');
    }

    /**
     * @return BelongsTo<SunReturn, $this>
     */
    public function sunReturn(): BelongsTo
    {
        return $this->belongsTo(SunReturn::class, 'sun_return_id', 'id');
    }

    /**
     * @return BelongsTo<SunTransaction, $this>
     */
    public function correctedTransaction(): BelongsTo
    {
        return $this->belongsTo(SunTransaction::class, 'correction_of_transaction_id', 'id');
    }

    /**
     * @return BelongsTo<SystemSetting, $this>
     */
    public function settingVersion(): BelongsTo
    {
        return $this->belongsTo(SystemSetting::class, 'setting_version_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'performed_by', 'id');
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function returnTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'original_redemption_id', 'id');
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'correction_of_transaction_id', 'id');
    }

    /**
     * @return HasMany<SunRedemptionAllocation, $this>
     */
    public function redemptionAllocations(): HasMany
    {
        return $this->hasMany(SunRedemptionAllocation::class, 'redemption_transaction_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('customer_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeOfType(Builder $query, SunTransactionType $type): void
    {
        $query->where($this->qualifyColumn('transaction_type'), $type);
    }
}
