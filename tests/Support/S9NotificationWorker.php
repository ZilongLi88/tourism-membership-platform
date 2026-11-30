<?php

use App\Enums\AuditActorKind;
use App\Services\NotificationService;
use App\Support\Notifications\ProcessingFailure;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Test process only; not a delivery job or dispatcher.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::setDefaultConnection('pgsql_runtime');
$db = DB::connection();
if (! $app->environment('testing') || $db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated test database required.');
}
config(['notification-processing.max_attempts' => 2, 'notification-processing.lease_seconds' => 60, 'notification-processing.batch_size' => 100]);
$input = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
$db->statement("SET statement_timeout = '15000ms'");
echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid])."\n";
flush();
$clock = new class($input->at) implements Clock
{
    public function __construct(private string $at) {}

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->at);
    }
};
$actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $input->mode === 'read' ? $input->customer : null,
    initiatingAccountId: $input->mode === 'read' ? $input->account : null);
$op = new OperationContext($input->operation, $actor, 's9-in-app-v1', new JsonObject((object) []), $clock);
try {
    $service = $app->make(NotificationService::class);
    $result = match ($input->mode) {
        'claim' => $service->claim($op, $input->notification),
        'ack' => $service->acknowledge($op, $input->notification, $input->token),
        'fail' => $service->recordFailure($op, $input->notification, $input->token, ProcessingFailure::ProcessingFailed),
        'read' => $service->markRead($op, $input->notification),
    };
    echo json_encode($result)."\n";
} catch (ApplicationError $e) {
    echo $e->reasonCode."\n";
}
