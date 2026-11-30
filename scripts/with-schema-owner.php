<?php

// Host-only migration/test launcher. Never install owner credentials in web/worker environments.
use Dotenv\Dotenv;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

$path = getenv('SCHEMA_OWNER_ENV_FILE');
if (! $path || ! is_file($path) || count($argv) < 2) {
    fwrite(STDERR, "Set SCHEMA_OWNER_ENV_FILE to the external owner credential file, then specify a PHP entry point and arguments.\n");
    exit(1);
}
$values = Dotenv::parse(file_get_contents($path));
$allowed = ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'SCHEMA_OWNER_ROLE', 'SCHEMA_RUNTIME_ROLE', 'DB_RUNTIME_USERNAME', 'DB_RUNTIME_PASSWORD'];
$env = array_intersect_key($values, array_flip($allowed));
$process = new Process([PHP_BINARY, ...array_slice($argv, 1)], dirname(__DIR__), $env);
$process->setTimeout(null);
exit($process->run(function ($type, $buffer) {
    echo $buffer;
}));
