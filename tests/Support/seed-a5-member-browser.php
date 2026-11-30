<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CommunityFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\MemberPortalFoundation as Portal;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A5_MEMBER_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Browser fixtures require the isolated test database and explicit test flag.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
$account = Customers::account(['display_name' => 'Member Browser'], ['password' => Hash::make('member-browser-password')]);
Portal::booking($account->customer_id);
Portal::booking($account->customer_id, status: 'Completed', at: '2020-01-01T09:00:00+13:00');
Portal::suns($account->customer_id, 10);
Portal::suns($account->customer_id, -3);
Portal::grant($account->customer_id);
Customers::account(['display_name' => 'Empty Browser'], ['password' => Hash::make('member-browser-password')]);
foreach (['Community Desktop', 'Community Mobile'] as $name) {
    $community = Customers::account(['display_name' => $name], ['password' => Hash::make('member-browser-password')]);
    CommunityFoundation::activity('Archived', $community->customer_id);
    CommunityFoundation::notice($community->customer_id, processing: 'Failed');
}
CommunityFoundation::activity();
echo "Isolated A5 Member browser fixtures ready.\n";
