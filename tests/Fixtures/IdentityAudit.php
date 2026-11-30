<?php

namespace Tests\Fixtures;

use App\Models\Customer;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Preserve model regression intent while satisfying the approved identity amendment. */
final class IdentityAudit
{
    public static function change(Customer $customer, Closure $write): void
    {
        DB::transaction(function () use ($customer, $write) {
            $query = DB::table('customers')->where('id', $customer->getKey());
            $before = json_decode((clone $query)->selectRaw('to_jsonb(customers) AS data')->lockForUpdate()->first()->data, true);
            $write();
            $after = json_decode((clone $query)->selectRaw('to_jsonb(customers) AS data')->first()->data, true);
            $fields = array_flip(['display_name', 'date_of_birth', 'phone', 'phone_verified_at']);
            DB::table('audit_logs')->insert([
                'id' => (string) Str::uuid(), 'entity_type' => 'Customer', 'entity_id' => $customer->getKey(),
                'action' => 'customer_identity_changed', 'reason' => 'Model regression identity change', 'actor_kind' => 'System',
                'operation_key' => (string) Str::uuid(), 'performed_at' => now(),
                'before_values' => json_encode(array_intersect_key($before, $fields)),
                'after_values' => json_encode(array_intersect_key($after, $fields)),
            ]);
        });
    }
}
