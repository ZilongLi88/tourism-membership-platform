<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Operator extends Model
{
    use HasUuids;

    protected $table = 'operators';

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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasOne<AuthAccount, $this> */
    public function authAccount(): HasOne
    {
        return $this->hasOne(AuthAccount::class, 'operator_id', 'id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    /** @return HasMany<Customer, $this> */
    public function verifiedFirstEvidenceCustomers(): HasMany
    {
        return $this->hasMany(Customer::class, 'first_qualifying_verified_by', 'id');
    }

    /**
     * @return HasMany<AuditLog, $this>
     */
    public function performedAuditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'performed_by', 'id');
    }

    /**
     * @return HasMany<SystemSetting, $this>
     */
    public function settingChanges(): HasMany
    {
        return $this->hasMany(SystemSetting::class, 'changed_by', 'id');
    }

    /**
     * @return HasMany<Departure, $this>
     */
    public function confirmedDepartures(): HasMany
    {
        return $this->hasMany(Departure::class, 'completed_confirmed_by', 'id');
    }

    /**
     * @return HasMany<BookingParticipant, $this>
     */
    public function recordedParticipantStatuses(): HasMany
    {
        return $this->hasMany(BookingParticipant::class, 'status_recorded_by', 'id');
    }

    /**
     * @return HasMany<BookingParticipant, $this>
     */
    public function confirmedParticipants(): HasMany
    {
        return $this->hasMany(BookingParticipant::class, 'completion_confirmed_by', 'id');
    }

    /**
     * @return HasMany<ManualVipGrant, $this>
     */
    public function grantedVipGrants(): HasMany
    {
        return $this->hasMany(ManualVipGrant::class, 'granted_by', 'id');
    }

    /**
     * @return HasMany<ManualVipGrant, $this>
     */
    public function revokedVipGrants(): HasMany
    {
        return $this->hasMany(ManualVipGrant::class, 'revoked_by', 'id');
    }

    /**
     * @return HasMany<TravelDayFact, $this>
     */
    public function verifiedTravelDayFacts(): HasMany
    {
        return $this->hasMany(TravelDayFact::class, 'verified_by', 'id');
    }

    /**
     * @return HasMany<MembershipHistory, $this>
     */
    public function membershipChanges(): HasMany
    {
        return $this->hasMany(MembershipHistory::class, 'changed_by', 'id');
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function confirmedReferralHistory(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function changedReferralHistory(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'changed_by', 'id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function confirmedPayments(): HasMany
    {
        return $this->hasMany(Payment::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function confirmedRefunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function performedSunTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'performed_by', 'id');
    }

    /**
     * @return HasMany<SunReturn, $this>
     */
    public function confirmedSunReturns(): HasMany
    {
        return $this->hasMany(SunReturn::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasMany<VipActivity, $this>
     */
    public function createdActivities(): HasMany
    {
        return $this->hasMany(VipActivity::class, 'created_by', 'id');
    }
}
