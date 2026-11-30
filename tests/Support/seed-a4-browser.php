<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CustomerLoginFoundation;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A4_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('A4 browser fixtures require the isolated database.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
$directory = sys_get_temp_dir().'/tourism-a4-browser';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
foreach (glob($directory.'/*.capture') as $file) {
    unlink($file);
}
CustomerLoginFoundation::account();
CustomerLoginFoundation::account(['display_name' => 'Profile Member', 'phone' => '+64221234567']);
CustomerLoginFoundation::account(['display_name' => 'Shared Name', 'phone' => '+64217654321']);
CustomerLoginFoundation::account(['display_name' => 'Shared Name', 'phone' => '+64227654321']);
echo "Isolated A4 browser fixture ready.\n";
