<?php

// Dedicated container acceptance only, never a production command.
use App\Services\NotificationService;
use App\Support\Notifications\NotificationOperations;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local') || getenv('A12_ACCEPTANCE') !== 'isolated'
    || config('database.connections.pgsql.host') !== 'postgres'
    || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated container fixture required.');
}
if (($argv[1] ?? '') === 'produce') {
    $customer = DB::table('customers')->value('id');
    if ($customer === null) {
        $customer = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $customer, 'display_name' => 'Isolated container fixture', 'member_status' => 'Active',
            'registered_at' => '2026-01-01', 'registration_source' => 'verified']);
    }
    $message = new NotificationMessage(new SourceReference(SourceType::Customer, $customer), 'a123-container-source', $customer,
        'customer.profile-updated', new JsonObject((object) ['channel' => 'in_app']));
    (new Transactions(DB::connection()))->run(app(NotificationOperations::class)->context((string) Str::uuid()),
        fn ($scope) => app(NotificationService::class)->recordInTransaction($scope, $message));
}
echo json_encode(['notifications' => DB::table('notifications')->count(),
    'delivered' => DB::table('notifications')->where('delivery_status', 'Delivered')->count(),
    'acknowledged' => DB::table('audit_logs')->where('action', 'notification.acknowledged')->count(),
    'jobs' => DB::table('jobs')->count()])."\n";
