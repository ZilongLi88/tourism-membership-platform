<?php

// Host-only, isolated Compose acceptance. Generates private ephemeral credentials; retains volumes.
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$root = dirname(__DIR__, 2);
$project = 'tourism-a123-'.bin2hex(random_bytes(4));
$dir = getenv('HOME').'/.cache/tourism-runtime-acceptance/'.$project;
mkdir($dir, 0700, true);
$secret = fn () => bin2hex(random_bytes(24));
$ownerPassword = $secret();
$runtimePassword = $secret();
$adminPassword = $secret();
$write = function (string $name, string $data) use ($dir): string {
    $path = $dir.'/'.$name;
    file_put_contents($path, $data);
    chmod($path, 0600);

    return $path;
};
$common = ['APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'A12_ACCEPTANCE' => 'isolated', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'postgres', 'DB_PORT' => '5432',
    'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '', 'DB_USERNAME' => 'tourism_runtime', 'DB_PASSWORD' => $runtimePassword,
    'DB_RUNTIME_USERNAME' => 'tourism_runtime', 'DB_RUNTIME_PASSWORD' => $runtimePassword,
    'SCHEMA_OWNER_ROLE' => 'tourism_schema_owner', 'SCHEMA_RUNTIME_ROLE' => 'tourism_runtime',
    'QUEUE_CONNECTION' => 'database', 'DB_QUEUE_CONNECTION' => 'pgsql', 'DB_QUEUE' => 'default', 'DB_QUEUE_RETRY_AFTER' => '90',
    'CACHE_STORE' => 'database', 'CACHE_PREFIX' => 'a123_container_', 'DB_CACHE_CONNECTION' => 'pgsql', 'DB_CACHE_LOCK_CONNECTION' => 'pgsql',
    'SESSION_DRIVER' => 'database', 'REGISTRATION_ENABLED' => 'false', 'RECOVERY_ENABLED' => 'false', 'ADMIN_REVIEW_ENABLED' => 'false', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'stderr',
    'NOTIFICATION_MAX_ATTEMPTS' => '5', 'NOTIFICATION_LEASE_SECONDS' => '60', 'NOTIFICATION_BATCH_SIZE' => '100'];
$envText = fn (array $values) => implode("\n", array_map(fn ($k, $v) => $k.'='.$v, array_keys($values), $values))."\n";
$runtimeFile = $write('runtime.env', $envText($common));
$ownerFile = $write('owner.env', $envText(array_replace($common, ['DB_USERNAME' => 'tourism_schema_owner', 'DB_PASSWORD' => $ownerPassword])));
$postgresFile = $write('postgres.env', $envText(['POSTGRES_USER' => 'acceptance_bootstrap', 'POSTGRES_PASSWORD' => $adminPassword, 'POSTGRES_DB' => 'tourism_platform_test']));
$sql = "CREATE ROLE tourism_schema_owner LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS PASSWORD '$ownerPassword';\n";
$sql .= "CREATE ROLE tourism_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS PASSWORD '$runtimePassword';\n";
$sql .= "ALTER DATABASE tourism_platform_test OWNER TO tourism_schema_owner;\nALTER SCHEMA public OWNER TO tourism_schema_owner;\n";
$init = $write('init.sql', $sql);
chmod($init, 0644); // Private parent directory; postgres must read the bind-mounted init script.
$empty = $write('empty.env', '');
$base = ['image' => 'tourism-a123-acceptance:local', 'working_dir' => '/var/www/html', 'env_file' => [$runtimeFile],
    'volumes' => [$root.':/var/www/html:ro', $empty.':/var/www/html/.env:ro'],
    'tmpfs' => ['/var/www/html/storage', '/var/www/html/bootstrap/cache'],
    'entrypoint' => ['sh', '-c', 'mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs; exec "$@"', '--'],
    'depends_on' => ['postgres' => ['condition' => 'service_healthy']], 'stop_signal' => 'SIGTERM', 'stop_grace_period' => '75s'];
$compose = ['services' => [
    'postgres' => ['image' => 'postgres:18.6-bookworm', 'env_file' => [$postgresFile],
        'volumes' => ['data:/var/lib/postgresql', $init.':/docker-entrypoint-initdb.d/01-roles.sql:ro'],
        'healthcheck' => ['test' => ['CMD-SHELL', 'pg_isready -U acceptance_bootstrap -d tourism_platform_test'], 'interval' => '1s', 'timeout' => '3s', 'retries' => 30]],
    'app' => $base + ['command' => ['php', 'artisan', 'serve', '--host=0.0.0.0', '--port=8000']],
    'worker' => $base + ['command' => ['php', 'artisan', 'queue:work', 'database', '--queue=default', '--sleep=1', '--tries=3', '--backoff=0', '--timeout=60', '--memory=256', '--max-time=3600']],
    'scheduler' => $base + ['command' => ['php', 'artisan', 'schedule:work']],
    'migrate' => array_replace($base, ['env_file' => [$ownerFile], 'command' => ['php', 'artisan', 'migrate', '--force']]),
], 'volumes' => ['data' => (object) []]];
$file = $write('compose.json', json_encode($compose, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$run = function (array $args, int $expected = 0) use ($root, $project, $file, $write): string {
    $process = new Process(['docker-compose', '-p', $project, '-f', $file, ...$args], $root);
    $process->setTimeout(100);
    $process->run();
    if ($process->getExitCode() !== $expected) {
        $write('last-failure.log', $process->getOutput().$process->getErrorOutput());
        // Keep raw subprocess output private: it could contain infrastructure details.
        throw new RuntimeException('Container step failed: '.$args[0].' (exit '.$process->getExitCode().')');
    }

    return $process->getOutput();
};
$check = function (bool $condition, string $label): void {
    if (! $condition) {
        throw new RuntimeException($label);
    }
    echo 'PASS '.$label."\n";
};
$exec = fn (array $args, int $code = 0) => $run(['exec', '-T', 'app', ...$args], $code);
try {
    echo 'Isolated project: '.$project."\n";
    $run(['config', '--quiet']);
    $run(['up', '-d', '--wait', 'postgres']);
    $run(['run', '--rm', 'migrate']);
    $run(['up', '-d', 'app', 'worker', 'scheduler']);
    $deadline = microtime(true) + 15;
    do {
        try {
            $up = $exec(['php', '-r', 'exit(@file_get_contents("http://127.0.0.1:8000/up") === false ? 1 : 0);']);
            break;
        } catch (RuntimeException $e) {
            if (microtime(true) > $deadline) {
                throw $e;
            }
            usleep(100000);
        }
    } while (true);
    $check(true, 'HTTP liveness');
    $exec(['php', 'artisan', 'runtime:status', '--json', '--database-only']);
    $exec(['php', 'tests/Support/A12ContainerFixture.php', 'produce']);
    $started = microtime(true);
    do {
        $state = json_decode($exec(['php', 'tests/Support/A12ContainerFixture.php', 'status']), true, 512, JSON_THROW_ON_ERROR);
        if ($state['delivered'] === 1) {
            break;
        }
        if (microtime(true) - $started > 80) {
            throw new RuntimeException('Scheduled delivery timed out.');
        }
        usleep(500000);
    } while (true);
    $check($state['acknowledged'] === 1, 'transaction -> real minute scheduler -> worker -> in-app acknowledgement');
    echo 'SCHEDULE_TO_DELIVER_MS:'.round((microtime(true) - $started) * 1000)."\n";
    $health = json_decode($exec(['php', 'artisan', 'runtime:status', '--json']), true);
    $check($health['status'] === 'healthy' && $health['worker_liveness'] === 'unknown', 'observed background health with honest worker uncertainty');
    $run(['stop', 'scheduler', 'worker']);
    foreach (explode("\n", trim($run(['ps', '--all', '--format', 'json']))) as $line) {
        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        if (in_array($row['Service'], ['worker', 'scheduler'], true)) {
            $check($row['State'] === 'exited' && $row['ExitCode'] === 0, $row['Service'].' graceful SIGTERM exit');
        }
    }
    $run(['start', 'worker', 'scheduler']);
    $exec(['php', 'tests/Support/A12ContainerFixture.php', 'produce']);
    $exec(['php', 'artisan', 'schedule:run']);
    $state = json_decode($exec(['php', 'tests/Support/A12ContainerFixture.php', 'status']), true);
    $check($state['notifications'] === 1 && $state['acknowledged'] === 1, 'restart and repeated source preserve one outcome');
    $run(['stop', 'scheduler', 'worker', 'postgres']);
    $health = json_decode($exec(['php', 'artisan', 'runtime:status', '--json', '--database-only'], 2), true);
    $check($health['status'] === 'unavailable', 'isolated PostgreSQL interruption detected');
    $run(['up', '-d', '--wait', 'postgres']);
    $run(['start', 'worker', 'scheduler']);
    $exec(['php', 'artisan', 'runtime:status', '--json', '--database-only']);
    $state = json_decode($exec(['php', 'tests/Support/A12ContainerFixture.php', 'status']), true);
    $check($state['notifications'] === 1 && $state['delivered'] === 1, 'database restart preserves durable evidence');
    $run(['stop', 'scheduler', 'worker', 'app']);
    $check(true, 'graceful dedicated runtime shutdown');
} finally {
    $write('container.log', $run(['logs', '--no-color']));
    $run(['down']); // Intentionally no --volumes: retain isolated durable evidence.
    echo 'Retained isolated volume: '.$project.'_data; private setup: '.$dir."\n";
}
