<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFoundation as Catalog;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('A5_BROWSER_FIXTURE') !== '1' || ! $app->environment('testing')
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Browser fixtures require the isolated test database and explicit test flag.');
}
Artisan::call('migrate:fresh', ['--database' => 'pgsql', '--force' => true]);
$tour = Catalog::tour('海岸慢旅行');
Catalog::departure($tour, 'Published', '2035-01-10T09:00:00+13:00');
Catalog::departure($tour, 'Published', '2020-01-10T09:00:00+13:00');
Catalog::departure($tour, 'Draft', '2035-02-10T09:00:00+13:00');
Catalog::departure(Catalog::tour('不可见草稿'), 'Draft');
echo "Isolated A5 browser fixtures ready.\n";
