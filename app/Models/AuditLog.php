<?php

namespace App\Models;

use App\Enums\AuditActorKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class AuditLog extends Model
{
    use HasUuids;

    protected $table = 'audit_logs';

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
            'before_values' => 'object',
            'after_values' => 'object',
            'actor_kind' => AuditActorKind::class,
            'performed_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'performed_by', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeForTarget(Builder $query, string $type, string $id): void
    {
        $query->where($this->qualifyColumn('entity_type'), $type);
        $query->where($this->qualifyColumn('entity_id'), $id);
    }

    /** @param Builder<static> $query */
    public function scopeForOperation(Builder $query, string $key): void
    {
        $query->where($this->qualifyColumn('operation_key'), $key);
    }

    /**
     * @return HasMany<SunReturn, $this>
     */
    public function sunReturns(): HasMany
    {
        return $this->hasMany(SunReturn::class, 'cancellation_audit_id', 'id');
    }
}
