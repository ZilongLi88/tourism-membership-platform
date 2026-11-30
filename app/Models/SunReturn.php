<?php

namespace App\Models;

use App\Enums\ProcessingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class SunReturn extends Model
{
    use HasUuids;

    protected $table = 'sun_returns';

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
            'return_suns' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'executed_at' => 'immutable_datetime',
            'status' => ProcessingStatus::class,
        ];
    }

    /**
     * @return BelongsTo<SunRedemptionAllocation, $this>
     */
    public function originalAllocation(): BelongsTo
    {
        return $this->belongsTo(SunRedemptionAllocation::class, 'original_allocation_id', 'id');
    }

    /**
     * @return BelongsTo<Refund, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class, 'refund_id', 'id');
    }

    /**
     * @return BelongsTo<AuditLog, $this>
     */
    public function cancellationAudit(): BelongsTo
    {
        return $this->belongsTo(AuditLog::class, 'cancellation_audit_id', 'id');
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'confirmed_by', 'id');
    }

    /**
     * @return HasOne<SunTransaction, $this>
     */
    public function sunTransaction(): HasOne
    {
        return $this->hasOne(SunTransaction::class, 'sun_return_id', 'id');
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
    public function scopeForAllocation(Builder $query, string $id): void
    {
        $query->where($this->qualifyColumn('original_allocation_id'), $id);
    }
}
