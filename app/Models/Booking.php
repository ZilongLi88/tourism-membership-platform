<?php

namespace App\Models;

use App\Enums\BookingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Booking extends Model
{
    use HasUuids;

    protected $table = 'bookings';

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
            'status' => BookingStatus::class,
            'created_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Departure, $this>
     */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(Departure::class, 'departure_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function booker(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'booker_customer_id', 'id');
    }

    /**
     * @return HasMany<BookingParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(BookingParticipant::class, 'booking_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopePending(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), BookingStatus::Pending);
    }

    /** @param Builder<static> $query */
    public function scopeConfirmed(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), BookingStatus::Confirmed);
    }

    /** @param Builder<static> $query */
    public function scopeCompleted(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), BookingStatus::Completed);
    }

    /** @param Builder<static> $query */
    public function scopeForDeparture(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('departure_id'), $id);
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function referralHistory(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'source_booking_id', 'id');
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'booking_id', 'id');
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'booking_id', 'id');
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function sunTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'source_booking_id', 'id');
    }
}
