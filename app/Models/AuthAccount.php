<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\RoutesNotifications;

/**
 * Technical credential principal; PostgreSQL enforces exclusive, immutable ownership.
 * Identity navigation only; portal and credential workflows remain explicit future work.
 */
class AuthAccount extends Authenticatable implements MustVerifyEmail
{
    use HasUuids;
    use RoutesNotifications;

    protected $table = 'auth_accounts';

    // Preserve the supplement's microsecond timestamp precision on Eloquent writes.
    protected $dateFormat = 'Y-m-d H:i:s.u';

    // Identity linkage is never mass assignable.
    protected $guarded = ['*'];

    protected $hidden = ['password', 'remember_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'email_verified_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'password' => 'hashed',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    /** @return BelongsTo<Operator, $this> */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(Operator::class, 'operator_id', 'id');
    }

    /**
     * Explicit query filter, not a login/session authorization gate.
     *
     * @param  Builder<static>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('disabled_at'));
    }
}
