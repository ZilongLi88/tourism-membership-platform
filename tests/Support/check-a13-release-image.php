<?php

// Pipe to PHP inside an isolated production image, never execute on the host.
use App\Support\Application\Admin\ReviewGate;
use App\Support\Application\Recovery\FakeRecoverySms;
use App\Support\Application\Registration\FakeRegistrationSms;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

if (getcwd() !== '/var/www/html' || getenv('APP_ENV') !== 'production' || ! is_file('/.dockerenv')) {
    fwrite(STDERR, "Production image inspection requires an isolated container.\n");
    exit(1);
}
$checks = 0;
$check = function (bool $condition, string $label) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException('Release artifact check failed: '.$label);
    }
    $checks++;
};
$check(PHP_VERSION_ID >= 80400, 'PHP version');
foreach (['pdo_pgsql', 'mbstring', 'intl', 'zip', 'bcmath', 'pcntl', 'Zend OPcache'] as $extension) {
    $check(extension_loaded($extension), 'extension '.$extension);
}
foreach (['.env', '.env.example', 'tests', '.github', 'phpunit.xml', 'public/hot', 'public/storage', 'vendor/pestphp', 'vendor/phpunit'] as $path) {
    $check(! file_exists($path), 'excluded '.$path);
}
$check(glob('playwright*.ts') === [], 'no browser configurations');
$check(glob('storage/app/*') === [], 'no local application data');
$check(! is_writable('app') && is_writable('storage') && is_writable('bootstrap/cache'), 'runtime ownership');
$manifest = json_decode(file_get_contents('public/build/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$check(is_array($manifest) && count($manifest) > 0, 'asset manifest');
foreach ($manifest as $entry) {
    foreach ([$entry['file'], ...($entry['css'] ?? []), ...($entry['assets'] ?? [])] as $asset) {
        $check(is_file('public/build/'.$asset), 'packaged asset');
    }
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$check($app->environment('production') && ! config('app.debug'), 'production/debug defaults');
$check(config('queue.default') === 'database', 'database queue');
$check(config('referrals.enabled') === null, 'referral remains unapproved');
config(['registration.enabled' => true, 'registration.delivery' => 'fake', 'recovery.enabled' => true, 'recovery.delivery' => 'fake',
    'admin-review.enabled' => true, 'authentication-proofs.key' => str_repeat('synthetic-inspection-', 2)]);
foreach ([FakeRegistrationSms::class, FakeRecoverySms::class] as $adapter) {
    $refused = false;
    try {
        app($adapter)->available();
    } catch (ServiceUnavailableHttpException) {
        $refused = true;
    }
    $check($refused, 'production fake adapter refusal');
}
$check(! app(ReviewGate::class)->enabled(), 'production review refusal');
echo json_encode(['status' => 'passed', 'checks' => $checks, 'php' => PHP_VERSION, 'assets' => count($manifest)], JSON_THROW_ON_ERROR)."\n";
