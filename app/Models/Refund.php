<?php

namespace App\Models;

use App\Enums\ProcessingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Refund extends Model
{
    use HasUuids;

    protected $table = 'refunds';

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
            'suggested_cash_refund_amount' => 'decimal:2',
            'confirmed_cash_refund_amount' => 'decimal:2',
            'actual_cash_refund_amount' => 'decimal:2',
            'confirmed_at' => 'immutable_datetime',
            'executed_at' => 'immutable_datetime',
            'status' => ProcessingStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id', 'id');
    }

    /**
     * Navigation by id; PostgreSQL enforces the complete Booking ownership tuple.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    /**
     * Navigation by id; PostgreSQL enforces the complete Booking ownership tuple.
     *
     * @return BelongsTo<BookingParticipant, $this>
     */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(BookingParticipant::class, 'participant_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasMany<SunReturn, $this>
     */
    public function sunReturns(): HasMany
    {
        return $this->hasMany(SunReturn::class, 'refund_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopePending(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), ProcessingStatus::Pending);
    }

    /** @param Builder<static> $query */
    public function scopeSucceeded(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), ProcessingStatus::Succeeded);
    }

    /** @param Builder<static> $query */
    public function scopeForPayment(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('payment_id'), $id);
    }
}
