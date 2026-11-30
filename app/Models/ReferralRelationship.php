<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ReferralRelationship extends Model
{
    use HasUuids;

    protected $table = 'referral_relationships';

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
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function referredCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'referred_customer_id', 'id');
    }

    /**
     * @return HasMany<ReferralRelationshipHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(ReferralRelationshipHistory::class, 'relationship_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForReferredCustomer(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('referred_customer_id'), $id);
    }
}
