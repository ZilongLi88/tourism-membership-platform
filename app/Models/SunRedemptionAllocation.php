<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SunRedemptionAllocation extends Model
{
    use HasUuids;

    protected $table = 'sun_redemption_allocations';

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
            'suns_used' => 'integer',
            'sun_value_snapshot' => 'decimal:6',
            'sun_discount_amount' => 'decimal:2',
            'allocated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<SunTransaction, $this>
     */
    public function redemptionTransaction(): BelongsTo
    {
        return $this->belongsTo(SunTransaction::class, 'redemption_transaction_id', 'id');
    }

    /**
     * @return BelongsTo<BookingParticipant, $this>
     */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(BookingParticipant::class, 'participant_id', 'id');
    }

    /**
     * @return BelongsTo<SystemSetting, $this>
     */
    public function settingVersion(): BelongsTo
    {
        return $this->belongsTo(SystemSetting::class, 'setting_version_id', 'id');
    }

    /**
     * @return HasMany<SunReturn, $this>
     */
    public function sunReturns(): HasMany
    {
        return $this->hasMany(SunReturn::class, 'original_allocation_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForParticipant(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('participant_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeForRedemption(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('redemption_transaction_id'), $id);
    }
}
