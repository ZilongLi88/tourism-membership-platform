<?php

namespace App\Models;

use App\Enums\MembershipChangeType;
use App\Enums\MembershipLevel;
use App\Enums\MemberStatus;
use App\Enums\QualificationSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class MembershipHistory extends Model
{
    use HasUuids;

    protected $table = 'membership_history';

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
            'change_type' => MembershipChangeType::class,
            'old_member_status' => MemberStatus::class,
            'new_member_status' => MemberStatus::class,
            'old_level' => MembershipLevel::class,
            'new_level' => MembershipLevel::class,
            'rolling_level' => MembershipLevel::class,
            'effective_at' => 'immutable_datetime',
            'recorded_at' => 'immutable_datetime',
            'evaluated_at' => 'immutable_datetime',
            'evaluated_on' => 'immutable_date:Y-m-d',
            'window_start_date' => 'immutable_date:Y-m-d',
            'window_end_date' => 'immutable_date:Y-m-d',
            'actual_travel_days' => 'integer',
            'referral_bonus_days' => 'integer',
            'qualifying_days' => 'integer',
            'qualification_source' => QualificationSource::class,
        ];
    }

    /** @return HasMany<SunTransaction, $this> */
    public function ownRewardTransactions(): HasMany
    {
        return $this->hasMany(SunTransaction::class, 'membership_history_id', 'id');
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
     * @return BelongsTo<ManualVipGrant, $this>
     */
    public function manualGrant(): BelongsTo
    {
        return $this->belongsTo(ManualVipGrant::class, 'manual_grant_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'changed_by', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('customer_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeForOperation(Builder $query, string $key): void
    {
        $query->where($this->qualifyColumn('operation_key'), $key);
    }

    /** @param Builder<static> $query */
    public function scopeOfChangeType(Builder $query, MembershipChangeType $type): void
    {
        $query->where($this->qualifyColumn('change_type'), $type);
    }
}
