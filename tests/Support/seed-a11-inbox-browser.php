<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\OperationalInboxFoundation;

require __DIR__.'/seed-a6-customer-browser.php';
$sources = OperationalInboxFoundation::sources($account->customer_id, DB::table('operators')->where('role_reference', 'Admin')->value('id'));
DB::table('tours')->where('id', DB::table('departures')->where('id', $sources['departure'])->value('tour_id'))->update(['title' => 'Inbox review trip']);
echo "A113_INBOX_FIXTURE_COMPLETE\n";
