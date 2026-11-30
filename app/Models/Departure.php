<?php

namespace App\Models;

use App\Enums\DepartureStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Departure extends Model
{
    use HasUuids;

    protected $table = 'departures';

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
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'completed_confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'start_date' => 'immutable_date:Y-m-d',
            'end_date' => 'immutable_date:Y-m-d',
            'capacity' => 'integer',
            'boat_ferry_amount' => 'decimal:2',
            'tour_fee_amount' => 'decimal:2',
            'ticket_fee_amount' => 'decimal:2',
            'status' => DepartureStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Tour, $this>
     */
    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class, 'tour_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function completionConfirmer(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'completed_confirmed_by', 'id');
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'departure_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopePublished(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), DepartureStatus::Published);
    }

    /** @param Builder<static> $query */
    public function scopeCompleted(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), DepartureStatus::Completed);
    }

    /** @param Builder<static> $query */
    public function scopeForTour(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('tour_id'), $id);
    }
}
