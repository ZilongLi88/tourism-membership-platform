<?php

// Host-only Playwright launcher. Owner credentials seed the isolated fixture;
// the HTTP process receives only restricted runtime credentials.
use Dotenv\Dotenv;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/browser-suite-lock.php';
$path = getenv('SCHEMA_OWNER_ENV_FILE');
if (! $path || ! is_file($path)) {
    throw new RuntimeException('Set SCHEMA_OWNER_ENV_FILE for the isolated browser fixture.');
}
$values = Dotenv::parse(file_get_contents($path));
foreach (['DB_USERNAME', 'DB_PASSWORD', 'DB_RUNTIME_USERNAME', 'DB_RUNTIME_PASSWORD'] as $required) {
    if (empty($values[$required])) {
        throw new RuntimeException('Browser test database credentials are incomplete.');
    }
}
$root = dirname(__DIR__, 2);
$environment = array_replace(array_intersect_key($values, array_flip([
    'DB_HOST', 'DB_PORT', 'DB_USERNAME', 'DB_PASSWORD', 'SCHEMA_OWNER_ROLE', 'SCHEMA_RUNTIME_ROLE', 'DB_RUNTIME_USERNAME', 'DB_RUNTIME_PASSWORD',
])), [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'APP_URL' => 'http://127.0.0.1:8017', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '',
    'SESSION_DRIVER' => 'database', 'SESSION_SECURE_COOKIE' => 'false', 'CACHE_STORE' => 'database',
    // Existing profile dependencies need an isolated test proof key; SMS stays disabled.
    'AUTH_PROOF_KEY' => str_repeat('k', 32), 'AUTH_PROOF_KEY_ID' => 'browser-v1',
    'STATEFUL_BROWSER_FIXTURE' => '1', 'A13_NEGATIVE_FIXTURE' => '1', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array', 'BCRYPT_ROUNDS' => '4', 'A6_CUSTOMER_BROWSER_FIXTURE' => '1',
]);
$seed = new Process([PHP_BINARY, 'tests/Support/seed-a13-negative-browser.php'], $root, $environment);
$seed->setTimeout(60);
$seed->mustRun();
if (! str_contains($seed->getOutput(), 'A132_FIXTURE_COMPLETE')) {
    throw new RuntimeException('Lifecycle fixture did not complete; refusing to start browser server.');
}
echo $seed->getOutput();
$environment['DB_USERNAME'] = $values['DB_RUNTIME_USERNAME'];
$environment['DB_PASSWORD'] = $values['DB_RUNTIME_PASSWORD'];
foreach (['SCHEMA_OWNER_ENV_FILE', 'SCHEMA_OWNER_ROLE', 'DB_RUNTIME_USERNAME', 'DB_RUNTIME_PASSWORD', 'A6_CUSTOMER_BROWSER_FIXTURE', 'A13_NEGATIVE_FIXTURE'] as $name) {
    $environment[$name] = false;
}
$server = new Process([PHP_BINARY, '-S', '127.0.0.1:8017', '-t', 'public', 'tests/Support/stateful-browser-router.php'], $root, $environment);
$server->setTimeout(null);
exit($server->run(function ($type, $buffer): void {
    echo $buffer;
}));
