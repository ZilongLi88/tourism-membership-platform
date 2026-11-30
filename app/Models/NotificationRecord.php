<?php

namespace App\Models;

use App\Enums\NotificationDeliveryStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class NotificationRecord extends Model
{
    use HasUuids;

    protected $table = 'notifications';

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
            'payload' => 'object',
            'created_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
            'locked_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'delivery_status' => NotificationDeliveryStatus::class,
            'attempt_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'recipient_customer_id', 'id');
    }

    /** @param Builder<static> $query */
    public function scopeUnread(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('read_at'));
    }

    /** @param Builder<static> $query */
    public function scopePendingDelivery(Builder $query): void
    {
        $query->where($this->qualifyColumn('delivery_status'), NotificationDeliveryStatus::Pending);
    }

    /** @param Builder<static> $query */
    public function scopeDeliveryCandidates(Builder $query): void
    {
        $query->whereIn($this->qualifyColumn('delivery_status'), [NotificationDeliveryStatus::Pending, NotificationDeliveryStatus::Failed]);
    }

    /** @param Builder<static> $query */
    public function scopeExpiredLeases(Builder $query, CarbonImmutable $asOfUtc): void
    {
        $query->where($this->qualifyColumn('delivery_status'), NotificationDeliveryStatus::Processing)
            ->where($this->qualifyColumn('lease_expires_at'), '<=', $asOfUtc->utc()->format($this->getDateFormat()));
    }
}
