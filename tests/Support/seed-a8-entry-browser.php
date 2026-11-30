<?php

use App\Enums\AuditActorKind;
use App\Services\SettingsService;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\MemberPortalFoundation;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A8_ENTRY_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Browser fixtures require the isolated test database and explicit test flag.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
$account = CustomerLoginFoundation::account(['display_name' => 'Entry Member'], ['password' => Hash::make('member-browser-password')]);
MemberPortalFoundation::grant($account->customer_id);
CustomerLoginFoundation::account(['display_name' => 'Review Person']);
CustomerLoginFoundation::account(['display_name' => 'Normal Entry Member'], ['password' => Hash::make('member-browser-password')]);
$tour = CatalogFoundation::tour('海岸慢旅行');
CatalogFoundation::departure($tour, at: '2035-01-10T09:00:00+13:00', extra: ['tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
$admin = ApplicationFoundation::account('operator', ['email' => 'a8-admin@example.test', 'password' => Hash::make('a8-browser-password')]);
$op = new OperationContext('a8-browser-setting', new ActorContext(AuditActorKind::Operator, $admin->operator_id), 'browser-fixture', new JsonObject((object) []), app(Clock::class));
app(SettingsService::class)->appendVipDiscountVersion($op, '20', 'Isolated browser policy');
echo "A8_ENTRY_FIXTURE_COMPLETE\n";
