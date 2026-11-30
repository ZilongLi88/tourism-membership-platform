<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommunityFoundation
{
    public static function activity(string $status = 'Published', ?string $customer = null): string
    {
        $id = (string) Str::uuid();
        DB::table('vip_activities')->insert(['id' => $id, 'title' => '海边茶聚', 'description' => '一起欣赏风景。', 'location' => '奥克兰',
            'starts_at' => '2035-01-15T09:00:00+13:00', 'ends_at' => '2035-01-15T11:00:00+13:00',
            'capacity' => 20, 'publication_status' => $customer !== null ? 'Published' : $status, 'created_by' => MemberPortalFoundation::operator()]);
        if ($customer !== null) {
            DB::table('vip_activity_registrations')->insert(['id' => (string) Str::uuid(), 'activity_id' => $id, 'customer_id' => $customer,
                'registration_status' => 'Confirmed', 'registered_at' => '2026-09-20T00:00:00Z', 'confirmed_at' => '2026-09-21T00:00:00Z',
                'membership_level_snapshot' => 'VIP', 'qualification_source_snapshot' => 'rolling', 'qualifying_days_snapshot' => 12,
                'qualification_rule_version' => 'historical-fixture', 'confirmation_operation_key' => (string) Str::uuid()]);
        }

        if ($customer !== null && $status !== 'Published') {
            DB::table('vip_activities')->where('id', $id)->update(['publication_status' => $status]);
        }

        return $id;
    }

    public static function notice(string $customer, string $type = 'membership_changed', string $processing = 'Pending'): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert(['id' => $id, 'source_type' => 'Customer', 'source_id' => $customer,
            'source_key' => 'Customer:'.$customer.':'.$id, 'recipient_customer_id' => $customer, 'notification_type' => $type,
            'payload' => '{"channel":"in_app","message":"PRIVATE SQL secret <script>alert(1)</script>","url":"https://unsafe.example"}',
            'created_at' => now(), 'delivery_status' => $processing, 'attempt_count' => 0,
            'last_error' => $processing === 'Failed' ? 'PRIVATE provider detail' : null]);

        return $id;
    }
}
