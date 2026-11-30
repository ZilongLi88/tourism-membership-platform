<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Payment extends Model
{
    use HasUuids;

    protected $table = 'payments';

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
            'amount_received' => 'decimal:2',
            'received_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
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
     * @return BelongsTo<Customer, $this>
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'payer_customer_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'payment_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForBooking(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('booking_id'), $id);
    }
}
