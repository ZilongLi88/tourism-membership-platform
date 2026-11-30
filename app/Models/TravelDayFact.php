<?php

namespace App\Models;

use App\Enums\TravelSourceType;
use App\Enums\ValidityStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class TravelDayFact extends Model
{
    use HasUuids;

    protected $table = 'travel_day_facts';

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
            'travel_date' => 'immutable_date:Y-m-d',
            'source_type' => TravelSourceType::class,
            'verified_at' => 'immutable_datetime',
            'imported_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'validity_status' => ValidityStatus::class,
        ];
    }

    /** @return HasOne<SunTransaction, $this> */
    public function ownRewardTransaction(): HasOne
    {
        return $this->hasOne(SunTransaction::class, 'source_travel_day_fact_id', 'id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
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
     * @return BelongsTo<Operator, $this>
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'verified_by', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeValid(Builder $query): void
    {
        $query->where($this->qualifyColumn('validity_status'), ValidityStatus::Valid);
    }

    /** @param Builder<static> $query */
    public function scopeForCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('customer_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeOfSource(Builder $query, TravelSourceType $source): void
    {
        $query->where($this->qualifyColumn('source_type'), $source);
    }
}
