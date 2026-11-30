<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Read-only connectivity probe. Creates no database, table or migration.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$result = DB::connection('pgsql')->selectOne('select version() as version');
echo $result->version.PHP_EOL;
