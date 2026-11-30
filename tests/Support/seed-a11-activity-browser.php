<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/seed-a6-customer-browser.php';
$operator = DB::table('operators')->value('id');
for ($i = 1; $i <= 4; $i++) {
    $customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $customer, 'display_name' => 'Activity VIP '.$i, 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    DB::table('manual_vip_grants')->insert(['id' => (string) Str::uuid(), 'customer_id' => $customer, 'granted_by' => $operator, 'granted_at' => '2026-01-01', 'effective_from' => '2026-01-02T00:00:00+13:00', 'expires_at' => '2027-01-02T00:00:00+13:00', 'reason' => 'browser approved fixture', 'source_key' => (string) Str::uuid()]);
}
echo "A11_ACTIVITY_FIXTURE_COMPLETE\n";
