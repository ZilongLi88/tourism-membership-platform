<?php

use App\Enums\AuditActorKind;
use App\Services\BookingService;
use App\Services\LittleSunService;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Services\TourService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\ParticipantQuote;
use App\Support\Financial\CashSource;
use App\Support\Financial\ReceiptInput;
use App\Support\Financial\RefundAuthorization;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SourceType;
use App\Support\Services\TransactionScope;
use App\Support\Suns\Redemption;
use App\Support\Suns\ReturnDecision;
use App\Support\Suns\SunAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses()->group('services', 's6');

function s6op(?string $operator = null, ?string $key = null, ?ActorContext $actor = null, ?string $at = null): OperationContext
{
    $clock = new class($at) implements Clock
    {
        public function __construct(private ?string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at ?? '2026-10-01T00:00:00Z');
        }
    };

    return new OperationContext($key ?? (string) Str::uuid(), $actor ?? ($operator === null ? new ActorContext(AuditActorKind::System) : new ActorContext(AuditActorKind::Operator, $operator)),
        's6-approved-v1', new JsonObject((object) []), $clock);
}

function s6identity(bool $new = false): BookingIdentity
{
    $id = (string) Str::uuid();
    if (! $new) {
        DB::table('customers')->insert(['id' => $id, 'display_name' => 'Explicit traveler', 'phone' => '+64211234567']);
    }

    return new BookingIdentity($id, 'Explicit traveler', '+64211234567', 'completed-identity-review/'.$id, $new);
}

function s6request(string $departure, int $count = 1, ?BookingIdentity $booker = null): BookingRequest
{
    $booker ??= s6identity();
    $participants = [];
    for ($i = 0; $i < $count; $i++) {
        $participants[] = new ParticipantQuote((string) Str::uuid(), $booker, '100.01', '20.02', '117.89', 'approved-quote/'.$i);
    }

    return new BookingRequest((string) Str::uuid(), $departure, $booker, $participants, str_repeat('b', 64));
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S6 requires the isolated PostgreSQL test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $this->operator, 'display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->tour = (string) Str::uuid();
    DB::table('tours')->insert(['id' => $this->tour, 'title' => 'Original tour']);
    $this->departure = (string) Str::uuid();
    DB::table('departures')->insert(['id' => $this->departure, 'tour_id' => $this->tour,
        'starts_at' => '2026-11-01T00:00Z', 'ends_at' => '2026-11-02T00:00Z', 'start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'capacity' => 2, 'status' => 'Published']);
    $this->bookingService = app(BookingService::class);
    $this->tourService = app(TourService::class);
});

it('creates a Pending Guest booking with approved exact snapshots without registration or a pricing formula', function () {
    $request = s6request($this->departure, 2, s6identity(true));
    $result = $this->bookingService->create(s6op(), $request);
    expect($result->booking_id)->toBe($request->id)->and($result->status)->toBe('Pending')
        ->and(DB::table('booking_participants')->count())->toBe(2)
        ->and(DB::table('booking_participants')->value('cash_amount'))->toBe('117.89')
        ->and(DB::table('booking_participants')->value('tour_fee_amount'))->toBe('100.01')
        ->and(DB::table('booking_participants')->value('membership_snapshot_at'))->toBeNull()
        ->and(DB::table('customers')->value('registered_at'))->toBeNull()
        ->and(DB::table('auth_accounts')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0)
        ->and(DB::table('membership_history')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'booking.created')->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe(1);
});

it('allows an authenticated Member Booker who is not a traveler and shared identities without merging', function () {
    $booker = s6identity();
    DB::table('customers')->where('id', $booker->id)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified fixture']);
    $account = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $account, 'customer_id' => $booker->id, 'password' => 'hash']);
    $traveler = s6identity();
    $request = new BookingRequest((string) Str::uuid(), $this->departure, $booker,
        [new ParticipantQuote((string) Str::uuid(), $traveler, '10', '0', '10', 'approved')]);
    $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $booker->id, initiatingAccountId: $account);
    $this->bookingService->create(s6op(actor: $actor), $request);
    expect(DB::table('bookings')->value('booker_customer_id'))->toBe($booker->id)
        ->and(DB::table('booking_participants')->value('customer_id'))->toBe($traveler->id)->and(DB::table('customers')->count())->toBe(2);
});

it('replays booking creation without duplicated participants capacity audit or outbox and rejects changed intent', function () {
    $request = s6request($this->departure);
    $op = s6op();
    $first = $this->bookingService->create($op, $request);
    expect($this->bookingService->create($op, $request))->toEqual($first);
    $conflict = new BookingRequest($request->id, $request->departureId, $request->booker,
        [new ParticipantQuote($request->participants[0]->id, $request->booker, '100.01', '20.02', '118', 'different')], $request->guestSessionDigest);
    expect(fn () => $this->bookingService->create($op, $conflict))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1)
        ->and(DB::table('audit_logs')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
});

it('refuses NULL zero or unavailable departure capacity without leaving Guests or bookings', function (?int $capacity, string $status) {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => $capacity, 'status' => $status]);
    $request = s6request($this->departure, 1, s6identity(true));
    expect(fn () => $this->bookingService->create(s6op(), $request))->toThrow(ApplicationError::class);
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('bookings')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0);
})->with([[null, 'Published'], [0, 'Published'], [2, 'Draft'], [2, 'Cancelled']]);

it('keeps Pending and Unpaid seats reserved with no timeout and rejects oversubscription', function () {
    $request = s6request($this->departure, 2);
    $this->bookingService->create(s6op(), $request);
    expect(fn () => $this->bookingService->create(s6op(at: '2026-10-30T00:00Z'), s6request($this->departure)))->toThrow(ApplicationError::class, 'departure_full');
    expect(DB::table('payments')->count())->toBe(0)->and(DB::table('bookings')->value('status'))->toBe('Pending');
    $this->bookingService->confirm(s6op($this->operator), $request->id, 'Explicit confirmation');
    expect(fn () => $this->bookingService->create(s6op(), s6request($this->departure)))->toThrow(ApplicationError::class, 'departure_full');
    expect(DB::table('bookings')->value('status'))->toBe('Confirmed');
});

it('replays each booking lifecycle mutation and rejects conflicting reuse', function (string $method) {
    $request = s6request($this->departure, 2);
    $this->bookingService->create(s6op(), $request);
    $target = $method === 'cancelParticipant' ? $request->participants[0]->id : $request->id;
    $op = s6op($this->operator);
    $result = $this->bookingService->{$method}($op, $target, 'Approved action');
    $count = DB::table('notifications')->count();
    expect($this->bookingService->{$method}($op, $target, 'Approved action'))->toEqual($result);
    expect(fn () => $this->bookingService->{$method}($op, $target, 'Different reason'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('notifications')->count())->toBe($count)->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(2);
})->with(['confirm', 'cancelBooking', 'cancelParticipant']);

it('releases only the cancelled participant seat and preserves parent prices and the other traveler', function () {
    $request = s6request($this->departure, 2);
    $this->bookingService->create(s6op(), $request);
    $this->bookingService->cancelParticipant(s6op($this->operator), $request->participants[0]->id, 'Participant cancelled');
    $this->bookingService->create(s6op(), s6request($this->departure));
    expect(fn () => $this->bookingService->create(s6op(), s6request($this->departure)))->toThrow(ApplicationError::class, 'departure_full');
    expect(DB::table('bookings')->where('id', $request->id)->value('status'))->toBe('Pending')
        ->and(DB::table('booking_participants')->where('id', $request->participants[1]->id)->value('travel_status'))->toBe('Booked')
        ->and(DB::table('booking_participants')->where('id', $request->participants[0]->id)->value('cash_amount'))->toBe('117.89')
        ->and(DB::table('refunds')->count())->toBe(0)->and(DB::table('sun_returns')->count())->toBe(0);
});

it('releases cancelled booking seats once while retaining confirmation and cancellation evidence', function () {
    $request = s6request($this->departure, 2);
    $this->bookingService->create(s6op(), $request);
    $this->bookingService->confirm(s6op($this->operator), $request->id, 'Confirm');
    $this->bookingService->cancelBooking(s6op($this->operator), $request->id, 'Cancel');
    $this->bookingService->create(s6op(), s6request($this->departure, 2));
    $row = DB::table('bookings')->where('id', $request->id)->first();
    $audit = json_decode(DB::table('audit_logs')->where('entity_id', $request->id)->where('action', 'booking.cancelled')->value('after_values'));
    expect($row->confirmed_at)->not->toBeNull()->and($row->cancelled_at)->not->toBeNull()->and($audit->status)->toBe('Cancelled')
        ->and(DB::table('booking_participants')->where('booking_id', $request->id)->where('travel_status', 'Cancelled')->count())->toBe(2);
});

it('refuses unprivileged and post-start booking lifecycle changes', function (string $method) {
    $request = s6request($this->departure);
    $this->bookingService->create(s6op(), $request);
    $target = $method === 'cancelParticipant' ? $request->participants[0]->id : $request->id;
    expect(fn () => $this->bookingService->{$method}(s6op(), $target, 'Unsupported'))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->bookingService->{$method}(s6op($this->operator, at: '2026-11-01T00:00Z'), $target, 'Too late'))->toThrow(ApplicationError::class, 'invalid_departure_state');
})->with(['confirm', 'cancelBooking', 'cancelParticipant']);

it('creates and replays Tour and nullable Draft Departure then requires positive publication capacity', function () {
    $tour = (string) Str::uuid();
    $tourOp = s6op($this->operator);
    $first = $this->tourService->createTour($tourOp, $tour, 'New tour');
    expect($this->tourService->createTour($tourOp, $tour, 'New tour'))->toEqual($first);
    expect(fn () => $this->tourService->createTour($tourOp, $tour, 'Changed'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $id = (string) Str::uuid();
    $op = s6op($this->operator);
    $start = CarbonImmutable::parse('2026-11-03T12:00Z');
    $end = $start->addDay();
    $first = $this->tourService->createDeparture($op, $id, $tour, $start, $end);
    expect($this->tourService->createDeparture($op, $id, $tour, $start, $end))->toEqual($first);
    expect(fn () => $this->tourService->createDeparture($op, $id, $tour, $start, $end, 2))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('departures')->where('id', $id)->value('capacity'))->toBeNull()
        ->and(DB::table('departures')->where('id', $id)->value('start_date'))->toBe('2026-11-04');
    expect(fn () => $this->tourService->publishDeparture(s6op($this->operator), $id))->toThrow(ApplicationError::class);
    $this->tourService->amendCatalog(s6op($this->operator), SourceType::Departure, $id, ['capacity' => 0]);
    expect(fn () => $this->tourService->publishDeparture(s6op($this->operator), $id))->toThrow(ApplicationError::class);
    $this->tourService->amendCatalog(s6op($this->operator), SourceType::Departure, $id, ['capacity' => 3]);
    $publish = s6op($this->operator);
    $result = $this->tourService->publishDeparture($publish, $id);
    expect($this->tourService->publishDeparture($publish, $id))->toEqual($result)->and($result->status)->toBe('Published');
    // Catalog-only work has no invented Customer notification audience.
    expect(DB::table('notifications')->count())->toBe(0);
});

it('amends only catalog fields without changing saved booking prices and replays safely', function () {
    $request = s6request($this->departure, 2);
    $this->bookingService->create(s6op(), $request);
    $before = DB::table('booking_participants')->orderBy('id')->get()->toJson();
    $op = s6op($this->operator);
    $result = $this->tourService->amendCatalog($op, SourceType::Tour, $this->tour, ['title' => 'New title']);
    expect($this->tourService->amendCatalog($op, SourceType::Tour, $this->tour, ['title' => 'New title']))->toEqual($result);
    expect(fn () => $this->tourService->amendCatalog($op, SourceType::Tour, $this->tour, ['title' => 'Conflict']))->toThrow(ApplicationError::class, 'idempotency_conflict');
    $this->tourService->amendCatalog(s6op($this->operator), SourceType::Departure, $this->departure, ['tour_fee_amount' => '999.99']);
    expect(DB::table('booking_participants')->orderBy('id')->get()->toJson())->toBe($before);
    foreach ([null, 0, 1] as $capacity) {
        expect(fn () => $this->tourService->amendCatalog(s6op($this->operator), SourceType::Departure, $this->departure, ['capacity' => $capacity]))->toThrow(ApplicationError::class);
    }
    expect(fn () => $this->tourService->amendCatalog(s6op($this->operator), SourceType::Departure, $this->departure, ['starts_at' => '2027-01-01']))->toThrow(InvalidArgumentException::class);
});

it('cancels the entire Departure atomically and replays without deleting history or refunding', function () {
    $one = s6request($this->departure);
    $two = s6request($this->departure);
    $this->bookingService->create(s6op(), $one);
    $this->bookingService->create(s6op(), $two);
    $op = s6op($this->operator);
    $result = $this->tourService->cancelDeparture($op, $this->departure, 'Weather');
    $count = DB::table('notifications')->count();
    expect($this->tourService->cancelDeparture($op, $this->departure, 'Weather'))->toEqual($result);
    expect(fn () => $this->tourService->cancelDeparture($op, $this->departure, 'Different'))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('notifications')->count())->toBe($count)->and(DB::table('bookings')->where('status', 'Cancelled')->count())->toBe(2)
        ->and(DB::table('booking_participants')->where('travel_status', 'Cancelled')->count())->toBe(2)
        ->and(DB::table('departures')->value('status'))->toBe('Cancelled')->and(DB::table('refunds')->count())->toBe(0);
});

it('rolls back domain state when required audit or outbox insertion fails', function (string $table) {
    DB::connection('pgsql')->statement("CREATE FUNCTION public.s6_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced persistence failure'; END $$");
    DB::connection('pgsql')->statement("CREATE TRIGGER s6_fail BEFORE INSERT ON public.{$table} FOR EACH ROW EXECUTE FUNCTION public.s6_fail()");
    try {
        expect(fn () => $this->bookingService->create(s6op(), s6request($this->departure, 1, s6identity(true))))->toThrow(QueryException::class);
        expect(DB::table('bookings')->count())->toBe(0)->and(DB::table('booking_participants')->count())->toBe(0)
            ->and(DB::table('customers')->count())->toBe(0)->and(DB::table('audit_logs')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
    } finally {
        DB::connection('pgsql')->statement("DROP TRIGGER s6_fail ON public.{$table}");
        DB::connection('pgsql')->statement('DROP FUNCTION public.s6_fail()');
    }
})->with(['audit_logs', 'notifications']);

it('has no workflow for expiry settlement payment or automatic benefit decisions', function () {
    foreach (['expire', 'startDeparture', 'complete', 'calculatePrice', 'autoRedeem', 'refund', 'settle', 'registerNew'] as $method) {
        expect(method_exists($this->bookingService, $method))->toBeFalse()->and(method_exists($this->tourService, $method))->toBeFalse();
    }
    expect(fn () => new ParticipantQuote((string) Str::uuid(), s6identity(), '100', '0', '100', ''))->toThrow(InvalidArgumentException::class);
});

it('serializes two independent runtime processes competing for the last seat and the loser observes Pending Unpaid occupancy', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $customers = [s6identity(), s6identity()];
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('departures')->where('id', $this->departure)->lockForUpdate()->first();
    $workers = [];
    try {
        foreach ($customers as $customer) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/S6BookingWorker.php')], base_path(),
                ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $process->setInput(json_encode(['customer' => $customer->id, 'departure' => $this->departure,
                'booking' => (string) Str::uuid(), 'participant' => (string) Str::uuid(), 'operation' => (string) Str::uuid()]));
            $process->setTimeout(20);
            $process->start();
            $workers[] = $process;
        }
        $deadline = microtime(true) + 10;
        do {
            $waiting = 0;
            foreach ($workers as $process) {
                $line = explode("\n", $process->getOutput())[0];
                $pid = json_decode($line)->pid ?? null;
                if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
                    $waiting++;
                }
            }
            if ($waiting === 2) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($waiting)->toBe(2);
        $owner->commit();
        $outcomes = [];
        foreach ($workers as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $outcomes[] = trim(explode("\n", trim($process->getOutput()))[1] ?? 'missing');
        }
        sort($outcomes);
        expect($outcomes)->toBe(['created', 'departure_full'])->and(DB::table('bookings')->count())->toBe(1)
            ->and(DB::table('bookings')->value('status'))->toBe('Pending')->and(DB::table('booking_participants')->count())->toBe(1)
            ->and(DB::table('payments')->count())->toBe(0)->and(DB::table('audit_logs')->where('action', 'booking.created')->count())->toBe(1);
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        foreach ($workers as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }
});

it('joins explicit referral establishment without reward enablement and replays without duplicates', function () {
    $request = s6request($this->departure, 1, s6identity(true));
    $referrer = s6identity();
    $entry = new RelationshipEvidence($request->booker->id, $referrer->id, 'explicit source', 'Verified attribution',
        CarbonImmutable::parse('2026-10-01T00:00Z'), bookingId: $request->id);
    $request = new BookingRequest($request->id, $request->departureId, $request->booker, $request->participants, $request->guestSessionDigest, referrals: [$entry]);
    $op = s6op();
    $this->bookingService->create($op, $request);
    $this->bookingService->create($op, $request);
    expect(DB::table('referral_relationships')->count())->toBe(1)->and(DB::table('referral_relationship_history')->value('source_booking_id'))->toBe($request->id)
        ->and(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('rolls back all booking cancellations if whole-departure outbox persistence fails', function () {
    $request = s6request($this->departure, 2);
    $this->bookingService->create(s6op(), $request);
    $auditCount = DB::table('audit_logs')->count();
    $notificationCount = DB::table('notifications')->count();
    DB::connection('pgsql')->statement("CREATE FUNCTION public.s6_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.notification_type = 'departure.cancelled' THEN RAISE EXCEPTION 'forced persistence failure'; END IF; RETURN NEW; END $$");
    DB::connection('pgsql')->statement('CREATE TRIGGER s6_fail BEFORE INSERT ON public.notifications FOR EACH ROW EXECUTE FUNCTION public.s6_fail()');
    try {
        expect(fn () => $this->tourService->cancelDeparture(s6op($this->operator), $this->departure, 'Weather'))->toThrow(QueryException::class);
        expect(DB::table('departures')->value('status'))->toBe('Published')->and(DB::table('bookings')->value('status'))->toBe('Pending')
            ->and(DB::table('booking_participants')->where('travel_status', 'Booked')->count())->toBe(2)
            ->and(DB::table('audit_logs')->count())->toBe($auditCount)->and(DB::table('notifications')->count())->toBe($notificationCount);
    } finally {
        DB::connection('pgsql')->statement('DROP TRIGGER s6_fail ON public.notifications');
        DB::connection('pgsql')->statement('DROP FUNCTION public.s6_fail()');
    }
});

/** Test-only exact authorization, never bound in production. */
final class S6ExplicitSunAuthority implements SunAuthority
{
    public function __construct(private JsonObject $subject) {}

    public function verify(TransactionScope $scope, string $capability, ?string $reference, JsonObject $subject): void
    {
        if ($capability !== 'redemption' || $reference !== 'test-approved-explicit-source') {
            throw new ApplicationError('policy_pending');
        }
        $this->subject->assertSame($subject);
    }
}

function s6redemption(string $departure, string $operator, string $discount = '1.01'): BookingRequest
{
    $identity = s6identity();
    // Existing audited ledger facts only; no S6 adjustment/earning implementation.
    DB::transaction(function () use ($identity, $operator) {
        $id = (string) Str::uuid();
        $key = (string) Str::uuid();
        DB::table('sun_transactions')->insert(['id' => $id, 'customer_id' => $identity->id, 'transaction_type' => 'manual_adjustment', 'signed_suns' => 10,
            'operation_key' => $key, 'source_key' => 'fixture:'.$key, 'business_date' => '2026-09-01', 'performed_by' => $operator, 'reason' => 'Existing audited fixture']);
        DB::table('audit_logs')->insert(['id' => (string) Str::uuid(), 'entity_type' => 'SunTransaction', 'entity_id' => $id, 'action' => 'fixture',
            'actor_kind' => 'Operator', 'performed_by' => $operator, 'performed_at' => '2026-09-01', 'reason' => 'Existing audited fixture', 'operation_key' => $key,
            'after_values' => json_encode(['customer_id' => $identity->id, 'signed_suns' => 10, 'correction_of_transaction_id' => null])]);
    });
    DB::table('system_settings')->insert(['id' => (string) Str::uuid(), 'setting_key' => 'sun_nzd_value', 'version' => 1, 'value_type' => 'decimal', 'value' => '0.335000',
        'effective_from' => '2026-09-01', 'changed_at' => '2026-09-01', 'changed_by' => $operator, 'reason' => 'Existing setting fixture']);
    $booking = (string) Str::uuid();
    $participant = (string) Str::uuid();
    $redemption = new Redemption($booking, $identity->id, 'explicit-source/'.$booking, [$participant => 3], 'test-approved-explicit-source');

    return new BookingRequest($booking, $departure, $identity,
        [new ParticipantQuote($participant, $identity, '100', '20', '118.99', 'approved-explicit-quote', 3, $discount)],
        str_repeat('b', 64), $redemption);
}

it('joins authorized explicit redemption with exact allocations and leaves later returns as separate approved decisions', function () {
    $request = s6redemption($this->departure, $this->operator);
    app()->instance(SunAuthority::class, new S6ExplicitSunAuthority($request->redemption->json()));
    $service = app(BookingService::class);
    $op = s6op($this->operator);
    $first = $service->create($op, $request);
    expect($service->create($op, $request))->toEqual($first);
    $p = DB::table('booking_participants')->first();
    expect($p->suns_used_total)->toBe(3)->and($p->sun_discount_amount_total)->toBe('1.01')->and($p->cash_amount)->toBe('118.99')
        ->and(DB::table('sun_redemption_allocations')->count())->toBe(1)->and(DB::table('sun_transactions')->where('transaction_type', 'redemption')->value('signed_suns'))->toBe(-3);
    $cancel = s6op($this->operator);
    $service->cancelParticipant($cancel, $p->id, 'Approved cancellation');
    $audit = DB::table('audit_logs')->where('entity_id', $p->id)->where('action', 'participant.cancelled')->first();
    expect(DB::table('sun_returns')->count())->toBe(0);
    $decision = new ReturnDecision(DB::table('sun_redemption_allocations')->value('id'), 3, $audit->id, 'Separately approved Sun Return');
    $returned = app(LittleSunService::class)->returnSuns(s6op($this->operator, $cancel->operationKey), $decision);
    expect($returned->signed_suns)->toBe(3)->and(DB::table('sun_returns')->count())->toBe(1);
});

it('refuses absent production spending authority without a silent cash-only booking', function () {
    $request = s6redemption($this->departure, $this->operator);
    expect(fn () => $this->bookingService->create(s6op($this->operator), $request))->toThrow(ApplicationError::class, 'policy_pending');
    expect(DB::table('bookings')->count())->toBe(0)->and(DB::table('booking_participants')->count())->toBe(0)
        ->and(DB::table('sun_transactions')->count())->toBe(1)->and(DB::table('sun_redemption_allocations')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('rolls back ledger allocation referral and booking when the approved quote differs from exact saved allocations', function () {
    $request = s6redemption($this->departure, $this->operator, '1.00');
    $referrer = s6identity();
    $entry = new RelationshipEvidence($request->booker->id, $referrer->id, 'explicit source', 'Verified attribution',
        CarbonImmutable::parse('2026-10-01T00:00Z'), bookingId: $request->id);
    $request = new BookingRequest($request->id, $request->departureId, $request->booker, $request->participants, $request->guestSessionDigest, $request->redemption, [$entry]);
    app()->instance(SunAuthority::class, new S6ExplicitSunAuthority($request->redemption->json()));
    expect(fn () => app(BookingService::class)->create(s6op($this->operator), $request))->toThrow(ApplicationError::class, 'quote_allocation_conflict');
    expect(DB::table('bookings')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(1)
        ->and(DB::table('sun_redemption_allocations')->count())->toBe(0)->and(DB::table('referral_relationships')->count())->toBe(0)
        ->and(DB::table('referral_relationship_history')->count())->toBe(0)->and(DB::table('notifications')->count())->toBe(0);
});

it('refuses disabled Member and unbound Guest contexts without exposing identity history', function () {
    $booker = s6identity();
    DB::table('customers')->where('id', $booker->id)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified fixture']);
    $account = (string) Str::uuid();
    DB::table('auth_accounts')->insert(['id' => $account, 'customer_id' => $booker->id, 'password' => 'hash', 'disabled_at' => '2026-09-01']);
    $request = s6request($this->departure, booker: $booker);
    expect(fn () => $this->bookingService->create(s6op(actor: new ActorContext(AuditActorKind::System, initiatingCustomerId: $booker->id, initiatingAccountId: $account)), $request))->toThrow(ApplicationError::class, 'forbidden');
    $request = new BookingRequest($request->id, $request->departureId, $request->booker, $request->participants);
    expect(fn () => $this->bookingService->create(s6op(), $request))->toThrow(ApplicationError::class, 'guest_session_required');
    expect(DB::table('bookings')->count())->toBe(0);
});

it('refuses stale identity evidence instead of overwriting or merging a Customer', function () {
    $request = s6request($this->departure);
    // This is a changed verified profile, not a request to rewrite historical Booking snapshots.
    DB::connection('pgsql')->table('customers')->where('id', $request->booker->id)->update(['email' => 'optional@example.test']);
    $identity = new BookingIdentity($request->booker->id, 'Unverified different name', $request->booker->phone, 'stale review');
    $bad = new BookingRequest($request->id, $request->departureId, $identity,
        [new ParticipantQuote((string) Str::uuid(), $identity, '10', '0', '10', 'approved')], str_repeat('b', 64));
    expect(fn () => $this->bookingService->create(s6op(), $bad))->toThrow(ApplicationError::class, 'identity_requires_review');
    expect(DB::table('customers')->count())->toBe(1)->and(DB::table('customers')->value('display_name'))->toBe('Explicit traveler');
});

it('allows separate explicit bookings by the same Booker without inventing a Booker Departure unique rule', function () {
    $booker = s6identity();
    $this->bookingService->create(s6op(), s6request($this->departure, booker: $booker));
    $this->bookingService->create(s6op(), s6request($this->departure, booker: $booker));
    expect(DB::table('bookings')->count())->toBe(2)->and(DB::table('booking_participants')->count())->toBe(2);
});

it('rejects unsupported catalog values and additional lifecycle fields', function () {
    foreach ([['capacity' => -1], ['capacity' => 1.5], ['tour_fee_amount' => 1.23], ['tour_fee_amount' => '-1'], ['status' => 'Completed']] as $change) {
        expect(fn () => $this->tourService->amendCatalog(s6op($this->operator), SourceType::Departure, $this->departure, $change))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => $this->tourService->createTour(s6op($this->operator), (string) Str::uuid(), ' '))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->tourService->createDeparture(s6op($this->operator), (string) Str::uuid(), $this->tour, CarbonImmutable::parse('2026-11-02'), CarbonImmutable::parse('2026-11-01')))->toThrow(InvalidArgumentException::class);
});

it('enforces Admin scope for every Tour operation', function () {
    expect(fn () => $this->tourService->createTour(s6op(), (string) Str::uuid(), 'Title'))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->tourService->amendCatalog(s6op(), SourceType::Tour, $this->tour, ['title' => 'Title']))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->tourService->createDeparture(s6op(), (string) Str::uuid(), $this->tour, CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-02')))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->tourService->publishDeparture(s6op(), $this->departure))->toThrow(ApplicationError::class, 'forbidden');
    expect(fn () => $this->tourService->cancelDeparture(s6op(), $this->departure, 'Reason'))->toThrow(ApplicationError::class, 'forbidden');
});

it('rejects float quote values rather than coercing them to decimal strings', function () {
    $identity = s6identity();
    expect(fn () => new ParticipantQuote((string) Str::uuid(), $identity, 1.25, '0', '1.25', 'approved'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new ParticipantQuote((string) Str::uuid(), $identity, '1.25', '0', '1.25', 'approved', 1.5))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->tourService->createDeparture(s6op($this->operator), (string) Str::uuid(), $this->tour,
        CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-02'), 1.5))->toThrow(InvalidArgumentException::class);
});

it('scopes request identities to explicit targets and cannot substitute a different session on replay', function () {
    $one = s6request($this->departure);
    $two = s6request($this->departure);
    $op = s6op(key: 'independently-scoped-key');
    $this->bookingService->create($op, $one);
    $this->bookingService->create($op, $two);
    $changed = new BookingRequest($one->id, $one->departureId, $one->booker, $one->participants, str_repeat('c', 64));
    expect(fn () => $this->bookingService->create($op, $changed))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(DB::table('bookings')->count())->toBe(2);
});

it('rolls back each booking lifecycle mutation when its required outbox write fails', function (string $method) {
    $request = s6request($this->departure);
    $this->bookingService->create(s6op(), $request);
    DB::connection('pgsql')->statement("CREATE FUNCTION public.s6_fail() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'forced failure'; END $$");
    DB::connection('pgsql')->statement('CREATE TRIGGER s6_fail BEFORE INSERT ON public.notifications FOR EACH ROW EXECUTE FUNCTION public.s6_fail()');
    try {
        $target = $method === 'cancelParticipant' ? $request->participants[0]->id : $request->id;
        expect(fn () => $this->bookingService->{$method}(s6op($this->operator), $target, 'Approved'))->toThrow(QueryException::class);
        expect(DB::table('bookings')->value('status'))->toBe('Pending')->and(DB::table('booking_participants')->value('travel_status'))->toBe('Booked')
            ->and(DB::table('audit_logs')->count())->toBe(1)->and(DB::table('notifications')->count())->toBe(1);
    } finally {
        DB::connection('pgsql')->statement('DROP TRIGGER s6_fail ON public.notifications');
        DB::connection('pgsql')->statement('DROP FUNCTION public.s6_fail()');
    }
})->with(['confirm', 'cancelBooking', 'cancelParticipant']);

it('rejects conflicting publication evidence and post-start departure cancellation', function () {
    DB::table('departures')->where('id', $this->departure)->update(['status' => 'Draft']);
    $op = s6op($this->operator);
    $this->tourService->publishDeparture($op, $this->departure);
    $conflict = new OperationContext($op->operationKey, $op->actor, 'different-rule', $op->command, $op->clock);
    expect(fn () => $this->tourService->publishDeparture($conflict, $this->departure))->toThrow(ApplicationError::class, 'idempotency_conflict');
    expect(fn () => $this->tourService->cancelDeparture(s6op($this->operator, at: '2026-11-01T00:00Z'), $this->departure, 'Too late'))->toThrow(ApplicationError::class, 'invalid_departure_state');
});

it('keeps the outer transaction owned by the public workflow', function () {
    DB::beginTransaction();
    try {
        expect(fn () => $this->tourService->createTour(s6op($this->operator), (string) Str::uuid(), 'Nested'))->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }
});

it('keeps actual payment receipts independent from confirmation and provides usable explicit cash-refund cancellation evidence', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $request = s6request($this->departure);
    $this->bookingService->create(s6op(), $request);
    $receipt = new ReceiptInput($request->id, new CashSource('bank', 'verified-receipt'), '50.01',
        CarbonImmutable::parse('2026-09-30T00:00Z'), 'Verified receipt', $request->booker->id);
    $payment = app(PaymentService::class)->recordReceipt(s6op($this->operator), $receipt);
    expect(DB::table('bookings')->value('status'))->toBe('Pending');
    expect(fn () => $this->bookingService->create(s6op(), s6request($this->departure)))->toThrow(ApplicationError::class, 'departure_full');
    $this->bookingService->cancelBooking(s6op($this->operator), $request->id, 'Approved cancellation');
    $this->bookingService->create(s6op(), s6request($this->departure));
    expect(DB::table('refunds')->count())->toBe(0);
    $audit = DB::table('audit_logs')->where('entity_id', $request->id)->where('action', 'booking.cancelled')->first();
    $refund = new RefundAuthorization($payment->id, $request->participants[0]->id,
        new CashSource('admin-decision', 'explicit-refund'), '25.01', $audit->id,
        'Separately approved cash amount', 'Explicit bank receipt linkage');
    app(RefundService::class)->authorizeRefund(s6op($this->operator), $refund);
    expect(DB::table('refunds')->value('confirmed_cash_refund_amount'))->toBe('25.01')
        ->and(DB::table('refunds')->value('status'))->toBe('Pending')->and(DB::table('payments')->value('amount_received'))->toBe('50.01');
});
