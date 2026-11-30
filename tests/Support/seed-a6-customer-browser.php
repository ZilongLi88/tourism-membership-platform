<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\MemberPortalFoundation as Portal;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A6_CUSTOMER_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Browser fixtures require the isolated test database and explicit test flag.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
ApplicationFoundation::account('operator', ['email' => 'a6-browser@example.test', 'password' => Hash::make('a6-browser-fixture-password')]);
$account = Customers::account(['display_name' => 'Admin Review Customer']);
Customers::account(['display_name' => 'Admin Grant Customer']);
$booking = Portal::booking($account->customer_id);
Portal::payment($booking, $account->customer_id);
Portal::travelDays($account->customer_id, 2);
Portal::suns($account->customer_id, 7);
Portal::grant($account->customer_id);
DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Legacy Guest']);
echo "Isolated A6 browser fixtures ready.\n";
