<?php

use App\Enums\AuditActorKind;
use App\Enums\ValidityStatus;
use App\Services\TravelCompletionService;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Travel\TravelEvidenceCorrection;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Test-only independent PostgreSQL connection, not a production queue worker.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::setDefaultConnection('pgsql_runtime');
$db = DB::connection();
if (! $app->environment('testing') || $db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated test database required.');
}
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db->statement("SET statement_timeout = '15000ms'");
echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid])."\n";
flush();
$clock = new class implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-10-05T00:00Z');
    }
};
$operation = new OperationContext($input['operation'], new ActorContext(AuditActorKind::Operator, $input['admin']),
    's7-phase-a-v1', new JsonObject((object) []), $clock);
try {
    $service = $app->make(TravelCompletionService::class);
    $result = $input['mode'] === 'finalize'
        ? $service->finalizeDeparture($operation, $input['departure'], $input['reason'])
        : $service->correctTravelEvidence($operation, new TravelEvidenceCorrection($input['fact'], BusinessDate::parse($input['date']),
            $input['participant'], ValidityStatus::Valid, 'Verified corrected manifest', $input['reason'], new JsonObject((object) $input['expected'])));
    echo json_encode($result)."\n";
} catch (ApplicationError $e) {
    echo $e->reasonCode."\n";
}
