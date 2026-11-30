<?php

use App\Jobs\DeliverNotificationJob;
use App\Support\Notifications\ExternalEmailAuthority;
use App\Support\Notifications\NotificationOperations;
use App\Support\Notifications\NotificationRenderer;
use App\Support\Notifications\ProcessingLifecycle;
use App\Support\Notifications\RecoveryDispatcher;
use App\Support\Services\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::setDefaultConnection('pgsql_runtime');
$db = DB::connection();
if (! $app->environment('testing') || $db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated test database required.');
}
config(['notification-processing.max_attempts' => 2, 'notification-processing.lease_seconds' => 60, 'notification-processing.batch_size' => 2,
    'queue.default' => 'database', 'queue.connections.database.connection' => 'pgsql_runtime', 'queue.connections.database.retry_after' => 90,
    'cache.stores.database.connection' => 'pgsql_runtime', 'cache.stores.database.lock_connection' => 'pgsql_runtime']);
$input = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
$app->instance(Clock::class, new class($input->at) implements Clock
{
    public function __construct(private string $at) {}

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->at);
    }
});
$db->statement("SET statement_timeout = '15000ms'");
echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid])."\n";
flush();
if ($input->mode === 'dispatch') {
    echo $app->make(RecoveryDispatcher::class)->dispatch()."\n";
} else {
    (new DeliverNotificationJob($input->notification, $input->key))->handle($app->make(ProcessingLifecycle::class), $app->make(NotificationOperations::class),
        $app->make(ExternalEmailAuthority::class), new NotificationRenderer);
    echo "done\n";
}
