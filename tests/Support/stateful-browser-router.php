<?php

// Host-only browser bootstrap: use built assets without altering public/hot.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;

if (getenv('STATEFUL_BROWSER_FIXTURE') !== '1' || getenv('APP_ENV') !== 'testing') {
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
$app->make(Vite::class)->useHotFile(sys_get_temp_dir().'/tourism-stateful-no-vite-server');
$response = $kernel->handle($request = Request::capture());
$response->send();
$kernel->terminate($request, $response);
