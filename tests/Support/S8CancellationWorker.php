<?php

use App\Enums\AuditActorKind;
use App\Services\ActivityService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Independent concurrency-test process only, never a production job/worker.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::setDefaultConnection('pgsql_runtime');
$db = DB::connection();
if (! $app->environment('testing') || $db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated test database required.');
}
$input = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
$db->statement("SET statement_timeout = '15000ms'");
echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid])."\n";
flush();
$clock = new class implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-10-01T01:00Z');
    }
};
$op = new OperationContext($input->operation, new ActorContext(AuditActorKind::Operator, $input->admin), 's8-vip-v1', new JsonObject((object) []), $clock);
try {
    $service = $app->make(ActivityService::class);
    $result = match ($input->mode) {
        'archive' => $service->archiveActivity($op, $input->activity, 'Close admission'),
        'cancel' => $service->cancelRegistration($op, $input->registration, 'Requested cancellation'),
        'amend' => $service->amendActivity($op, $input->activity, ['capacity' => 2], new JsonObject($input->expected), 'Explicit capacity increase'),
        default => $service->confirmRegistration($op, $input->activity, $input->customer),
    };
    echo json_encode($result)."\n";
} catch (ApplicationError $e) {
    echo $e->reasonCode."\n";
}
