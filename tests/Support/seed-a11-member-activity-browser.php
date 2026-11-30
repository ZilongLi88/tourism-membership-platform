<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CommunityFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\MemberPortalFoundation;

require __DIR__.'/seed-a6-customer-browser.php';
$members = [];
foreach (['VIP One', 'VIP Two', 'Normal', 'Mobile', 'History'] as $i => $name) {
    $a = CustomerLoginFoundation::account(['display_name' => 'Activity '.$name, 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'phone' => '+6421555200'.$i], ['password' => Hash::make('member-browser-password')]);
    $members[$name] = $a;
    if ($name !== 'Normal') {
        MemberPortalFoundation::grant($a->customer_id);
    }
}
foreach (['VIP registration', 'Normal preview', 'Last seat', 'Mobile start only'] as $title) {
    $id = CommunityFoundation::activity();
    DB::table('vip_activities')->where('id', $id)->update(['title' => $title, 'ends_at' => null, 'capacity' => 1]);
}
$id = CommunityFoundation::activity('Archived', $members['History']->customer_id);
DB::table('vip_activities')->where('id', $id)->update(['title' => 'Archived own activity', 'ends_at' => null]);
echo "A112_ACTIVITY_FIXTURE_COMPLETE\n";
