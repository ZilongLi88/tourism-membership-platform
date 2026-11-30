<?php

namespace App\Models;

use App\Enums\SettingValueType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SystemSetting extends Model
{
    use HasUuids;

    protected $table = 'system_settings';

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
            'version' => 'integer',
            'value_type' => SettingValueType::class,
            'effective_from' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'changed_by', 'id');
    }

    /** @return HasMany<BookingParticipant, $this> */
    public function pricedParticipants(): HasMany
    {
        return $this->hasMany(BookingParticipant::class, 'vip_discount_setting_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForKey(Builder $query, string $key): void
    {
        $query->where($this->qualifyColumn('setting_key'), $key);
    }

    /**
     * @return HasMany<SunTransaction, $this>
     */
    public function sunTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'setting_version_id', 'id');
    }

    /**
     * @return HasMany<SunRedemptionAllocation, $this>
     */
    public function redemptionAllocations(): HasMany
    {
        return $this->hasMany(SunRedemptionAllocation::class, 'setting_version_id', 'id');
    }
}
