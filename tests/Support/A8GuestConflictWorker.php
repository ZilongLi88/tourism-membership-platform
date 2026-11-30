<?php

use App\Enums\AuditActorKind;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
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
    throw new RuntimeException('Isolated test database required.');
}
config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1']);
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
$actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $input['profile_customer'] ?? null, initiatingAccountId: $input['account'] ?? null);
$op = new OperationContext($input['operation'], $actor, 'a8-guest-test', new JsonObject((object) []), $clock);
try {
    if (isset($input['profile_customer'])) {
        $app->make(CustomerService::class)->updateProfile($op, $input['profile_customer'], ['name' => $input['name']], ' exact-password ');
        echo "profile-updated\n";
    } else {
        $identity = new BookingIdentity($input['customer'], $input['name'], null, 'declared-session/'.$input['booking'], true);
        $command = new BookingRequest($input['booking'], $input['departure'], $identity,
            [new BookingTraveler($input['participant'], $identity)], str_repeat('b', 64), recheckDeclaredGuests: true);
        $app->make(BookingService::class)->create($op, $command);
        echo "created\n";
    }
} catch (ApplicationError $e) {
    echo $e->reasonCode."\n";
}
