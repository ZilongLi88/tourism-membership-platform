<?php

// Isolated test process only: exercises the real console kernel/database worker.
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Dispatcher;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Signals;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated testing database required.');
}
$input = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
config(['queue.default' => 'database', 'queue.connections.database.connection' => 'pgsql',
    'queue.failed.database' => 'pgsql', 'cache.default' => 'database',
    'cache.stores.database.connection' => 'pgsql', 'cache.stores.database.lock_connection' => 'pgsql',
    'cache.prefix' => 'a12_runtime_', 'notification-processing.max_attempts' => 5,
    'notification-processing.lease_seconds' => 60, 'notification-processing.batch_size' => 100]);
if (isset($input->at)) {
    $app->instance(Clock::class, new class($input->at) implements Clock
    {
        public function __construct(private string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at);
        }
    });
}
if (in_array($input->mode, ['enqueue-failure', 'exit-before-enqueue'], true)) {
    $app->bind(Illuminate\Contracts\Bus\Dispatcher::class, fn ($app) => new class($app, $input->mode) extends Dispatcher
    {
        public function __construct($container, private string $mode)
        {
            parent::__construct($container);
        }

        public function dispatch($command)
        {
            if ($this->mode === 'exit-before-enqueue') {
                exit(23); // Claim committed; simulate dispatcher death at the enqueue boundary.
            }
            throw new RuntimeException('Synthetic enqueue unavailable.');
        }
    });
}
if ($input->mode === 'database-unavailable') {
    // Only this process loses connectivity. Never stop the shared PostgreSQL instance.
    DB::disconnect('pgsql');
    config(['database.connections.pgsql.host' => sys_get_temp_dir().'/a12-unavailable-'.bin2hex(random_bytes(8))]);
    DB::purge('pgsql');
}
// Test-only scheduler seams: real commands/children remain unmodified.
if (($input->schedulerImmediateTick ?? false) === true) {
    // Laravel deliberately disables command traps in APP_ENV=testing; exercise the real native handlers.
    Signals::resolveAvailabilityUsing(static fn () => extension_loaded('pcntl'));
    Carbon::setTestNow(CarbonImmutable::now('UTC')->startOfMinute());
}
if ($input->mode === 'scheduled-database-unavailable') {
    $app->make(Schedule::class)->events()[0]->before(function (): void {
        // Break only the dispatch child's connection, retaining scheduler cache connectivity.
        $host = sys_get_temp_dir().'/a12-scheduled-unavailable-'.bin2hex(random_bytes(8));
        putenv('DB_HOST='.$host);
        $_ENV['DB_HOST'] = $host;
        $_SERVER['DB_HOST'] = $host;
    });
}
Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
    echo 'SCHEDULED_EXIT:'.$event->task->exitCode."\n";
    flush();
});
$queries = 0;
DB::listen(function () use (&$queries): void {
    $queries++;
});
$ready = false;
Event::listen(Looping::class, function () use (&$ready): void {
    if (! $ready) {
        echo "WORKER_READY\n";
        flush();
        $ready = true;
    }
});
Event::listen(JobProcessing::class, function (): void {
    echo 'JOB_PROCESSING:'.DB::selectOne('SELECT pg_backend_pid() AS pid')->pid."\n";
    flush();
});
try {
    $code = $kernel->call($input->command, (array) ($input->arguments ?? []));
    echo $kernel->output();
    echo "SQL_COUNT:$queries\n";
    exit($code);
} catch (Throwable $error) {
    // Test harness never prints raw database exceptions/credentials.
    echo $error instanceof ApplicationError ? $error->reasonCode."\n" : "PROCESS_FAILED\n";
    exit(1);
}
