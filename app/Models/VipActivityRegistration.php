<?php

namespace App\Models;

use App\Enums\ActivityRegistrationStatus;
use App\Enums\MembershipLevel;
use App\Enums\QualificationSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VipActivityRegistration extends Model
{
    use HasUuids;

    protected $table = 'vip_activity_registrations';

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
            'registration_status' => ActivityRegistrationStatus::class,
            'registered_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'membership_level_snapshot' => MembershipLevel::class,
            'qualification_source_snapshot' => QualificationSource::class,
            'qualifying_days_snapshot' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<VipActivity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(VipActivity::class, 'activity_id', 'id');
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
    public function snapshotManualGrant(): BelongsTo
    {
        return $this->belongsTo(ManualVipGrant::class, 'manual_grant_id_snapshot', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeConfirmed(Builder $query): void
    {
        $query->where($this->qualifyColumn('registration_status'), ActivityRegistrationStatus::Confirmed);
    }

    /** @param Builder<static> $query */
    public function scopeForActivity(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('activity_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeForCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('customer_id'), $id);
    }
}
