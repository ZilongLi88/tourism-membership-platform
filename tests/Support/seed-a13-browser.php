<?php

use App\Enums\AuditActorKind;
use App\Services\SettingsService;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;

// Refuse before bootstrapping or making any database connection.
if (getenv('A13_BROWSER_FIXTURE') !== '1' || getenv('APP_ENV') !== 'testing') {
    fwrite(STDERR, "A13 setup requires explicit testing fixture authority.\n");
    exit(1);
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A13_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('A13 requires the explicitly isolated testing database.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
$directory = sys_get_temp_dir().'/tourism-a13-browser';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
foreach (['clock', 'metadata.json', 'http-metrics.jsonl'] as $file) {
    if (is_file($directory.'/'.$file)) {
        unlink($directory.'/'.$file);
    }
}
$admin = ApplicationFoundation::account('operator', ['email' => 'a13@example.test', 'password' => Hash::make('a13-browser-password')]);
$at = CarbonImmutable::now('Pacific/Auckland')->addDays(2)->startOfDay()->addHours(9);
$tour = CatalogFoundation::tour('A13 三日旅程');
$departure = CatalogFoundation::departure($tour, at: $at->toIso8601String(), extra: [
    'ends_at' => $at->addDays(2)->addHours(8)->toIso8601String(), 'end_date' => $at->addDays(2)->toDateString(),
    'tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30',
]);
CatalogFoundation::departure($tour, 'Draft', $at->addMonth()->toIso8601String());
$op = new OperationContext('a13-discount', new ActorContext(AuditActorKind::Operator, $admin->operator_id), 'fixture-v1', new JsonObject((object) []), app(Clock::class));
app(SettingsService::class)->appendVipDiscountVersion($op, '20', 'Isolated acceptance fixture');
file_put_contents($directory.'/metadata.json', json_encode(['departure' => $departure, 'start' => $at->toIso8601String(),
    'dates' => array_map(fn ($i) => $at->addDays($i)->toDateString(), [0, 1, 2]),
    'after' => $at->addDays(3)->toIso8601String(), 'activity' => $at->addDays(5)->format('Y-m-d\TH:i')], JSON_THROW_ON_ERROR));
echo "A13 isolated fixture ready.\n";
