<?php

use App\Enums\AuditActorKind;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\SettingsService;
use App\Support\Application\ErrorOutcomes;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Bookings\GuestIdentityConflict;
use App\Support\Bookings\PricingReviewFingerprint;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\CatalogFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\MemberPortalFoundation;

function gcOp(?string $operator = null): OperationContext
{
    $clock = new class implements Clock
    {
        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse('2026-10-01T00:00Z');
        }
    };

    return new OperationContext((string) Str::uuid(), new ActorContext($operator ? AuditActorKind::Operator : AuditActorKind::System, $operator), 'a8-guest-test', new JsonObject((object) []), $clock);
}
function gcRequest($test, array $names = ['Zhang San'], bool $guard = true): BookingRequest
{
    $people = array_map(fn ($name) => new BookingIdentity((string) Str::uuid(), $name, null, 'server-declaration', true), $names);

    return new BookingRequest((string) Str::uuid(), $test->departure, $people[0], array_map(fn ($p) => new BookingTraveler((string) Str::uuid(), $p), $people), str_repeat('b', 64), recheckDeclaredGuests: $guard);
}
function gcCounts(): array
{
    return array_map(fn ($t) => DB::table($t)->count(), ['customers', 'bookings', 'booking_participants', 'audit_logs', 'notifications', 'payments', 'sun_transactions']);
}
function gcWorker(array $input): Process
{
    $worker = new Process([PHP_BINARY, base_path('tests/Support/A8GuestConflictWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
    $worker->setInput(json_encode($input));
    $worker->setTimeout(20);
    $worker->start();

    return $worker;
}
function gcWait(Process $worker, $owner): void
{
    $deadline = microtime(true) + 10;
    do {
        $pid = json_decode(explode("\n", $worker->getOutput())[0])->pid ?? null;
        if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
            return;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Worker did not reach a database lock: '.$worker->getOutput().$worker->getErrorOutput());
}
function gcOutcome(Process $worker): string
{
    $worker->wait();
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());

    return trim(explode("\n", trim($worker->getOutput()))[1] ?? 'missing');
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $this->operator, 'display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour(), extra: ['tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
    app(SettingsService::class)->appendVipDiscountVersion(gcOp($this->operator), '20', 'Approved setting');
});
it('creates protected new Guests atomically with Normal pricing and no account privileges', function () {
    $command = gcRequest($this, ['Booker', 'Companion']);
    app(BookingService::class)->create(gcOp(), $command);
    expect(DB::table('customers')->count())->toBe(2)->and(DB::table('bookings')->count())->toBe(1);
    foreach (DB::table('booking_participants')->get() as $p) {
        expect($p->pricing_membership_status)->toBe('Normal')->and($p->cash_amount)->toBe('380.00')->and($p->vip_discount_amount_snapshot)->toBe('0.00');
    }
    expect(DB::table('auth_accounts')->count())->toBe(0)->and(DB::table('customers')->whereNotNull('registered_at')->count())->toBe(0);
});
it('rechecks new and changed conflicting names after preliminary review with full rollback', function (bool $rename) {
    $command = gcRequest($this, ['First safe person', 'Zhang San']);
    expect(app(GuestIdentityConflict::class)->conflicts(DB::connection(), ['Zhang San']))->toBe([]);
    $id = (string) Str::uuid();
    if ($rename) {
        config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1']);
        $account = CustomerLoginFoundation::account(['display_name' => 'Before rename']);
        $op = gcOp();
        $op = new OperationContext($op->operationKey, new ActorContext(AuditActorKind::System, initiatingCustomerId: $account->customer_id, initiatingAccountId: $account->id), $op->ruleVersion, $op->command, $op->clock);
        app(CustomerService::class)->updateProfile($op, $account->customer_id, ['name' => 'Zhang San'], ' exact-password ');
        $id = $account->customer_id;
    } else {
        DB::table('customers')->insert(['id' => $id, 'display_name' => ' Zhang San ']);
    }
    $before = gcCounts();
    try {
        app(BookingService::class)->create(gcOp(), $command);
        $this->fail('Expected identity review');
    } catch (ApplicationError $e) {
        expect($e->reasonCode)->toBe('identity_requires_review');
        $safe = app(ErrorOutcomes::class)->from($e);
        expect($safe->status)->toBe(409)->and($safe->message)->not->toContain($id, 'VIP', 'Zhang');
    }
    expect(gcCounts())->toBe($before);
})->with([false, true]);
it('allows repeated canonical names inside one command but refuses an external canonical match', function () {
    $command = gcRequest($this, [" Jose\u{0301} ", 'José']);
    app(BookingService::class)->create(gcOp(), $command);
    expect(DB::table('customers')->count())->toBe(2)->and(DB::table('booking_participants')->count())->toBe(2);
    expect(fn () => app(BookingService::class)->create(gcOp(), gcRequest($this, ['José'])))->toThrow(ApplicationError::class, 'identity_requires_review');
    expect(DB::table('bookings')->count())->toBe(1);
});
it('does not fuzzy match case phone or significant whitespace', function () {
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Zhang San', 'phone' => '+64211234567']);
    app(BookingService::class)->create(gcOp(), gcRequest($this, ["Zhang San\t", 'zhang san']));
    expect(DB::table('customers')->count())->toBe(3);
});
it('returns completed replay before rechecking its own Guests or later conflicts', function () {
    $command = gcRequest($this);
    $op = gcOp();
    $first = app(BookingService::class)->create($op, $command);
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Zhang San']);
    $before = gcCounts();
    expect(app(BookingService::class)->create($op, $command))->toEqual($first)->and(gcCounts())->toBe($before);
});
it('preserves opt-out Admin semantics and old command evidence while binding opted-in evidence', function () {
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Zhang San']);
    $command = gcRequest($this, guard: false);
    expect(property_exists($command->json()->object(), 'recheck_declared_guests'))->toBeFalse();
    app(BookingService::class)->create(gcOp($this->operator), $command);
    expect(DB::table('customers')->count())->toBe(2)->and(gcRequest($this)->json()->object()->recheck_declared_guests)->toBeTrue();
});
it('rolls back all Guests and evidence when capacity or fingerprint fails after the check', function (bool $stale) {
    $c = gcRequest($this, ['First new person', 'Second new person']);
    if (! $stale) {
        DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    }
    $c = new BookingRequest($c->id, $c->departureId, $c->booker, $c->participants, $c->guestSessionDigest, reviewedPricingFingerprint: $stale ? 'pricing-review-v1:'.str_repeat('0', 64) : null, recheckDeclaredGuests: true);
    $before = gcCounts();
    expect(fn () => app(BookingService::class)->create(gcOp(), $c))->toThrow(ApplicationError::class, $stale ? 'pricing_review_changed' : 'departure_full');
    expect(gcCounts())->toBe($before);
})->with([false, true]);
it('serializes two genuinely concurrent normalized-name declarations before Guest insertion', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    app(GuestIdentityConflict::class)->lock(new TransactionScope($owner, gcOp()), ['Zhang San']);
    $workers = [];
    try {
        foreach (['Zhang San', ' Zhang San '] as $name) {
            $workers[] = gcWorker(['operation' => (string) Str::uuid(), 'customer' => (string) Str::uuid(), 'name' => $name, 'booking' => (string) Str::uuid(), 'participant' => (string) Str::uuid(), 'departure' => $this->departure]);
        }
        foreach ($workers as $w) {
            gcWait($w, $owner);
        }
        $owner->commit();
        $outcomes = array_map(gcOutcome(...), $workers);
        sort($outcomes);
        expect($outcomes)->toBe(['created', 'identity_requires_review'])->and(DB::table('customers')->count())->toBe(1)
            ->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->where('travel_status', 'Booked')->count())->toBe(1);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }
        foreach ($workers as $w) {
            if ($w->isRunning()) {
                $w->stop();
            }
        }
    }
});
it('coordinates with a concurrent Customer profile rename rather than checking stale state', function () {
    $account = CustomerLoginFoundation::account(['display_name' => 'Previous name']);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('customers')->where('id', $account->customer_id)->lockForUpdate()->first();
    $workers = [];
    try {
        $workers[] = gcWorker(['operation' => (string) Str::uuid(), 'profile_customer' => $account->customer_id, 'account' => $account->id, 'name' => 'Zhang San']);
        gcWait($workers[0], $owner);
        $workers[] = gcWorker(['operation' => (string) Str::uuid(), 'customer' => (string) Str::uuid(), 'name' => 'Zhang San', 'booking' => (string) Str::uuid(), 'participant' => (string) Str::uuid(), 'departure' => $this->departure]);
        gcWait($workers[1], $owner);
        $owner->commit();
        expect(gcOutcome($workers[0]))->toBe('profile-updated')->and(gcOutcome($workers[1]))->toBe('identity_requires_review');
        expect(DB::table('customers')->count())->toBe(1)->and(DB::table('bookings')->count())->toBe(0);
    } finally {
        if ($owner->transactionLevel()) {
            $owner->rollBack();
        }
        foreach ($workers as $w) {
            if ($w->isRunning()) {
                $w->stop();
            }
        }
    }
});

it('never transfers the VIP Booker membership to a protected Guest companion', function () {
    $account = CustomerLoginFoundation::account(['display_name' => 'VIP Booker']);
    MemberPortalFoundation::grant($account->customer_id);
    $booker = new BookingIdentity($account->customer_id, 'VIP Booker', '+64211234567', 'trusted-self');
    $guest = gcRequest($this, ['Independent Guest']);
    $c = new BookingRequest($guest->id, $guest->departureId, $booker, [new BookingTraveler((string) Str::uuid(), $booker), ...$guest->participants], recheckDeclaredGuests: true);
    app(BookingService::class)->create(gcOp($this->operator), $c);
    expect(DB::table('booking_participants')->where('customer_id', $booker->id)->value('pricing_membership_status'))->toBe('VIP');
    expect(DB::table('booking_participants')->where('customer_id', $guest->booker->id)->value('pricing_membership_status'))->toBe('Normal');
});

it('binds the opt-in guard to durable replay evidence without changing pricing fingerprints', function () {
    $c = gcRequest($this);
    $op = gcOp();
    $receipt = app(BookingService::class)->create($op, $c);
    $unprotected = new BookingRequest($c->id, $c->departureId, $c->booker, $c->participants, $c->guestSessionDigest);
    expect(PricingReviewFingerprint::from($c, (array) $receipt->pricing))
        ->toBe(PricingReviewFingerprint::from($unprotected, (array) $receipt->pricing));
    expect(fn () => app(BookingService::class)->create($op, $unprotected))->toThrow(ApplicationError::class, 'idempotency_conflict');
});
