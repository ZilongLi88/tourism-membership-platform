<?php

// Standalone test-server bootstrap, never loaded by public/index.php or a provider.
use App\Support\Application\Registration\FakeRegistrationSms;
use App\Support\Services\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

if (getenv('A13_BROWSER_FIXTURE') !== '1' || getenv('APP_ENV') !== 'testing') {
    http_response_code(503);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__.'/../../public'.$path)) {
    return false;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
// Exercise the production build without touching a developer's existing Vite hot file.
$app->make(Vite::class)->useHotFile(sys_get_temp_dir().'/tourism-a13-browser/no-vite-server');
$app->instance(FakeRegistrationSms::class, new class extends FakeRegistrationSms
{
    public function send(string $phone, #[SensitiveParameter] string $code): void
    {
        parent::send($phone, $code);
        // Encrypted fixture capture, read only by the host Playwright process. No HTTP inbox.
        file_put_contents(sys_get_temp_dir().'/tourism-a13-browser/'.hash('sha256', $phone).'.capture', Crypt::encryptString($code));
    }
});
$clockFile = sys_get_temp_dir().'/tourism-a13-browser/clock';
if (is_file($clockFile)) {
    $app->instance(Clock::class, new class(file_get_contents($clockFile)) implements Clock
    {
        public function __construct(private string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at);
        }
    });
}
$queryCount = 0;
DB::listen(function () use (&$queryCount): void {
    $queryCount++;
});
$started = microtime(true);
$response = $kernel->handle($request = Request::capture());
$response->send();
$kernel->terminate($request, $response);

file_put_contents(sys_get_temp_dir().'/tourism-a13-browser/http-metrics.jsonl', json_encode([
    'method' => $request->method(), 'path' => $request->path(), 'status' => $response->getStatusCode(),
    'queries' => $queryCount, 'milliseconds' => round((microtime(true) - $started) * 1000, 2),
], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
