<?php

// Isolated test fixture, never an application route/command or real enrollment workflow.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CustomerLoginFoundation;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A2_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Browser fixtures require the isolated test database and explicit test flag.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
CustomerLoginFoundation::account(['display_name' => 'Unique Browser Member'], ['password' => Hash::make('unique-browser-password')]);
CustomerLoginFoundation::account(['display_name' => 'Shared Browser Name'], ['password' => Hash::make('first-browser-password')]);
CustomerLoginFoundation::account(['display_name' => 'Shared Browser Name', 'phone' => '+64217654321'], ['password' => Hash::make('second-browser-password')]);
echo "Isolated A2 browser fixtures ready.\n";
