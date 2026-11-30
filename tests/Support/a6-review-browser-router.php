<?php

// Standalone test-server bootstrap, never loaded by public/index.php or a provider.
use App\Support\Application\Registration\FakeRegistrationSms;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

if (getenv('A6_REVIEW_BROWSER_FIXTURE') !== '1' || getenv('APP_ENV') !== 'testing') {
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
$app->make(Vite::class)->useHotFile(sys_get_temp_dir().'/tourism-a6-review-browser/no-vite-server');
$app->instance(FakeRegistrationSms::class, new class extends FakeRegistrationSms
{
    public function send(string $phone, #[SensitiveParameter] string $code): void
    {
        parent::send($phone, $code);
        // Encrypted fixture capture, read only by the host Playwright process. No HTTP inbox.
        file_put_contents(sys_get_temp_dir().'/tourism-a6-review-browser/'.hash('sha256', $phone).'.capture', Crypt::encryptString($code));
    }
});
$response = $kernel->handle($request = Request::capture());
$response->send();
$kernel->terminate($request, $response);
