<?php

use App\Enums\AuditActorKind;
use App\Services\BookingService;
use App\Support\Application\CustomerBooking\BookingTransport;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::setDefaultConnection('pgsql_runtime');
$db = DB::connection();
if (! $app->environment('testing') || $db->selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
    throw new RuntimeException('Isolated database required');
}
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db->statement("SET statement_timeout = '15000ms'");
echo json_encode(['pid' => $db->selectOne('SELECT pg_backend_pid() AS pid')->pid])."\n";
flush();
$clock = new class implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-10-01T00:00Z');
    }
};
$op = new OperationContext($input['operation'], new ActorContext(AuditActorKind::System), 'a8-booking-v1', new JsonObject((object) []), $clock);
try {
    $command = $app->make(BookingTransport::class)->command($input['draft'], $input['fingerprint']);
    $app->make(BookingService::class)->create($op, $command);
    echo "created\n";
} catch (ApplicationError $e) {
    echo $e->reasonCode."\n";
}
