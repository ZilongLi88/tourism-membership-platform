<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RegistrationFoundation;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A3_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('A3 browser fixtures require the isolated test database.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
$directory = sys_get_temp_dir().'/tourism-a3-browser';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
foreach (glob($directory.'/*.capture') as $file) {
    unlink($file);
}
$guest = RegistrationFoundation::guest();
file_put_contents($directory.'/guest.capture', $guest['handoff']);
echo "Isolated A3 browser fixture ready.\n";
