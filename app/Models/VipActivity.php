<?php

namespace App\Models;

use App\Enums\ActivityPublicationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class VipActivity extends Model
{
    use HasUuids;

    protected $table = 'vip_activities';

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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'capacity' => 'integer',
            'publication_status' => ActivityPublicationStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'created_by', 'id');
    }

    /**
     * @return HasMany<VipActivityRegistration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(VipActivityRegistration::class, 'activity_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopePublished(Builder $query): void
    {
        $query->where($this->qualifyColumn('publication_status'), ActivityPublicationStatus::Published);
    }
}
