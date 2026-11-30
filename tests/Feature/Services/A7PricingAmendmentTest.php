<?php

use App\Enums\AuditActorKind;
use App\Models\BookingParticipant;
use App\Services\BookingService;
use App\Services\SettingsService;
use App\Services\TourService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Bookings\ParticipantQuote;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SourceType;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function a7op(string $operator, string $at = '2026-10-01T00:00:00Z', ?string $key = null): OperationContext
{
    $clock = new class($at) implements Clock
    {
        public function __construct(private string $at) {}

        public function now(): CarbonImmutable
        {
            return CarbonImmutable::parse($this->at);
        }
    };

    return new OperationContext($key ?? (string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $operator), 'a7-test', new JsonObject((object) []), $clock);
}
function a7request($test, bool $guest = false): BookingRequest
{
    $id = $guest ? (string) Str::uuid() : $test->customer;
    $identity = new BookingIdentity($id, 'Explicit traveler', '+64211234567', 'review/'.$id, $guest);

    return new BookingRequest((string) Str::uuid(), $test->departure, $identity, [new BookingTraveler((string) Str::uuid(), $identity)]);
}
function a7vip($test): void
{
    for ($i = 1; $i <= 12; $i++) {
        DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $test->customer, 'travel_date' => '2026-09-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'source_type' => 'manual_verified_history', 'source_reference' => 'fixture-'.$i, 'source_key' => 'fixture-'.$i, 'verified_by' => $test->operator, 'verified_at' => '2026-09-20T00:00Z', 'evidence_note' => 'Verified fixture history', 'validity_status' => 'Valid']);
    }
}
function a7reject(Closure $callback): void
{
    try {
        DB::transaction($callback);
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');

        return;
    }
    throw new RuntimeException('Expected constraint refusal');
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated DB required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $this->operator, 'display_name' => 'Admin', 'role_reference' => 'Admin']);
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Explicit traveler', 'phone' => '+64211234567']);
    $this->tour = (string) Str::uuid();
    DB::table('tours')->insert(['id' => $this->tour, 'title' => 'Pricing']);
    $this->departure = (string) Str::uuid();
    DB::table('departures')->insert(['id' => $this->departure, 'tour_id' => $this->tour, 'starts_at' => '2026-11-01T00:00Z', 'ends_at' => '2026-11-02T00:00Z',
        'start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'capacity' => 2, 'status' => 'Published', 'tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
    $this->setting = app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator, '2026-09-01T00:00Z'), '20', 'Explicit global setting');
});

it('calculates Normal including new Guests without discount and without rewards or payments', function (bool $guest) {
    $command = a7request($this, $guest);
    $result = app(BookingService::class)->create(a7op($this->operator), $command);
    $p = BookingParticipant::findOrFail($command->participants[0]->id);
    expect($p->boat_ferry_amount)->toBe('30.00')->and($p->ticket_fee_amount)->toBe('50.00')->and($p->cash_amount)->toBe('380.00')
        ->and($p->pricing_membership_status->value)->toBe('Normal')->and($p->vip_discount_rate_snapshot)->toBe('0.000000')
        ->and($p->vip_discount_amount_snapshot)->toBe('0.00')->and($p->vip_discount_setting_id)->toBe($this->setting->id)
        ->and($p->membership_level_snapshot)->toBeNull()->and($result->pricing_rule)->toBe('global-vip-v1');
    foreach (['payments', 'refunds', 'sun_transactions', 'referral_relationships'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
})->with([false, true]);

it('uses authoritative VIP evaluation and exact Tour Fee only discount', function (string $rate, string $discount, string $total) {
    a7vip($this);
    $setting = app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator, '2026-09-02T00:00Z'), $rate, 'Rate test');
    $command = a7request($this);
    app(BookingService::class)->create(a7op($this->operator), $command);
    $p = BookingParticipant::findOrFail($command->participants[0]->id);
    expect($p->pricing_membership_status->value)->toBe('VIP')->and($p->vip_discount_amount_snapshot)->toBe($discount)->and($p->cash_amount)->toBe($total)
        ->and($p->tour_fee_amount)->toBe('300.00')->and($p->ticket_fee_amount)->toBe('50.00')->and($p->boat_ferry_amount)->toBe('30.00')->and($p->vip_discount_setting_id)->toBe($setting->id);
})->with([['20', '60.00', '320.00'], ['0', '0.00', '380.00'], ['100', '300.00', '80.00']]);

it('validates percentages without floats or arbitrary ranges', function ($value) {
    expect(fn () => app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator), $value, 'invalid'))->toThrow(InvalidArgumentException::class);
})->with(['-1', '100.000001', 'NaN', '1.1234567', 20]);

it('versions and replays global setting changes with authority and audit', function () {
    $op = a7op($this->operator);
    $settings = app(SettingsService::class);
    $a = $settings->appendVipDiscountVersion($op, '15', 'Reviewed change');
    $b = $settings->appendVipDiscountVersion($op, '15', 'Reviewed change');
    expect($a->id)->toBe($b->id)->and($settings->effectiveVipDiscount(CarbonImmutable::parse('2026-10-02'))->id)->toBe($a->id)
        ->and($settings->effectiveVipDiscount(CarbonImmutable::parse('2026-09-15'))->id)->toBe($this->setting->id)
        ->and(DB::table('audit_logs')->where('action', 'vip-discount.changed')->count())->toBe(2);
    expect(fn () => $settings->appendVipDiscountVersion($op, '16', 'Reviewed change'))->toThrow(ApplicationError::class);
    DB::table('operators')->where('id', $this->operator)->update(['role_reference' => 'Guide']);
    expect(fn () => $settings->appendVipDiscountVersion(a7op($this->operator, '2026-10-03'), '10', 'No authority'))->toThrow(ApplicationError::class);
});

it('keeps snapshots and idempotent replay unchanged after all live inputs change', function () {
    a7vip($this);
    $command = a7request($this);
    $op = a7op($this->operator);
    app(BookingService::class)->create($op, $command);
    $before = (array) DB::table('booking_participants')->where('id', $command->participants[0]->id)->first();
    app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator, '2026-10-02'), '15', 'Future only');
    app(TourService::class)->amendCatalog(a7op($this->operator, '2026-10-02'), SourceType::Departure, $this->departure, ['tour_fee_amount' => '400', 'ticket_fee_amount' => '70', 'boat_ferry_amount' => '40']);
    // The rolling window later expires without rewriting qualification or old prices.
    expect(app(BookingService::class)->create(a7op($this->operator, '2028-10-01', $op->operationKey), $command)->booking_id)->toBe($command->id);
    expect((array) DB::table('booking_participants')->where('id', $command->participants[0]->id)->first())->toBe($before)
        ->and(DB::table('booking_participants')->count())->toBe(1);
    DB::connection('pgsql')->transaction(function () use ($command) {
        expect(fn () => DB::connection('pgsql')->table('booking_participants')->where('id', $command->participants[0]->id)->update(['cash_amount' => '1']))->toThrow(QueryException::class);
    });
});

it('keeps legacy quotes unchanged with NULL unknown provenance', function () {
    $base = a7request($this);
    $legacy = new BookingRequest($base->id, $base->departureId, $base->booker, [new ParticipantQuote($base->participants[0]->id, $base->booker, '100', '20', '117.89', 'existing-approval')]);
    app(BookingService::class)->create(a7op($this->operator), $legacy);
    $p = DB::table('booking_participants')->first();
    expect($p->cash_amount)->toBe('117.89')->and($p->boat_ferry_amount)->toBeNull()->and($p->pricing_membership_status)->toBeNull()
        ->and($p->vip_discount_setting_id)->toBeNull()->and($p->vip_discount_amount_snapshot)->toBeNull();
});

it('rejects incomplete commercial inputs atomically without leaving new Guests', function () {
    DB::table('departures')->where('id', $this->departure)->update(['boat_ferry_amount' => null]);
    $command = a7request($this, true);
    expect(fn () => app(BookingService::class)->create(a7op($this->operator), $command))->toThrow(ApplicationError::class);
    expect(DB::table('customers')->where('id', $command->booker->id)->exists())->toBeFalse()->and(DB::table('bookings')->count())->toBe(0);
});

it('handles zero boat and rounds the discount once in exact cents', function () {
    a7vip($this);
    app(TourService::class)->amendCatalog(a7op($this->operator), SourceType::Departure, $this->departure, ['tour_fee_amount' => '0.03', 'boat_ferry_amount' => '0']);
    app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator), '50', 'Half cents');
    app(BookingService::class)->create(a7op($this->operator), a7request($this));
    $p = DB::table('booking_participants')->first();
    expect($p->vip_discount_amount_snapshot)->toBe('0.02')->and($p->cash_amount)->toBe('50.01')->and($p->boat_ferry_amount)->toBe('0.00');
    expect(fn () => app(TourService::class)->amendCatalog(a7op($this->operator), SourceType::Departure, $this->departure, ['boat_ferry_amount' => '-1']))->toThrow(InvalidArgumentException::class);
});

it('enforces complete pricing constraints at the database boundary', function (array $changes) {
    $command = a7request($this);
    app(BookingService::class)->create(a7op($this->operator), $command);
    $row = (array) DB::table('booking_participants')->first();
    $row['id'] = (string) Str::uuid();
    a7reject(fn () => DB::table('booking_participants')->insert(array_replace($row, $changes)));
})->with([
    [['boat_ferry_amount' => '-1']], [['vip_discount_rate_snapshot' => '101']], [['vip_discount_amount_snapshot' => '-1']],
    [['vip_discount_amount_snapshot' => '301']], [['pricing_membership_status' => 'Admin']], [['vip_discount_setting_id' => null]],
    [['cash_amount' => '1']], [['vip_discount_rate_snapshot' => '20']],
]);

it('serializes two independent runtime processes competing for the last seat and the loser observes Pending Unpaid occupancy', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $customers = [a7request($this)->booker, a7request($this)->booker];
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('departures')->where('id', $this->departure)->lockForUpdate()->first();
    $workers = [];
    try {
        foreach ($customers as $customer) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/A7PricingWorker.php')], base_path(),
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
        expect(DB::table('booking_participants')->whereNotNull('pricing_membership_status')->count())->toBe(1);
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

it('rejects foreign setting provenance and does not permit historical snapshot edits', function () {
    $command = a7request($this);
    app(BookingService::class)->create(a7op($this->operator), $command);
    $sun = app(SettingsService::class)->appendSunValueVersion(a7op($this->operator), '1', 'Baseline');
    $row = (array) DB::table('booking_participants')->first();
    $row['id'] = (string) Str::uuid();
    $row['vip_discount_setting_id'] = $sun->id;
    a7reject(fn () => DB::table('booking_participants')->insert($row));
    $owner = DB::connection('pgsql');
    foreach (['boat_ferry_amount' => '99', 'pricing_membership_status' => null, 'vip_discount_rate_snapshot' => '99', 'vip_discount_amount_snapshot' => '99', 'cash_amount' => '999'] as $field => $value) {
        try {
            $owner->transaction(fn () => $owner->table('booking_participants')->where('id', $command->participants[0]->id)->update([$field => $value]));
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514');

            continue;
        }
        throw new RuntimeException('Expected immutable pricing refusal');
    }
});

it('rolls back calculated snapshots Guests and capacity if audit persistence fails', function () {
    $owner = DB::connection('pgsql');
    $owner->statement("CREATE OR REPLACE FUNCTION booking_pricing.fail_audit() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'fixture audit failure'; END; $$");
    $owner->statement('CREATE TRIGGER a7_fail BEFORE INSERT ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION booking_pricing.fail_audit()');
    $command = a7request($this, true);
    try {
        expect(fn () => app(BookingService::class)->create(a7op($this->operator), $command))->toThrow(QueryException::class);
    } finally {
        $owner->statement('DROP TRIGGER a7_fail ON public.audit_logs');
        $owner->statement('DROP FUNCTION booking_pricing.fail_audit()');
    }
    expect(DB::table('bookings')->count())->toBe(0)->and(DB::table('booking_participants')->count())->toBe(0)
        ->and(DB::table('customers')->where('id', $command->booker->id)->exists())->toBeFalse();
});

it('migrates populated legacy snapshots additively without fabricating provenance', function () {
    // No calculated rows exist; remove this amendment, create a genuine old-schema row, then upgrade.
    $migration = require database_path('migrations/2026_10_08_100052_add_booking_pricing_provenance.php');
    DB::table('departures')->where('id', $this->departure)->update(['boat_ferry_amount' => null]);
    $migration->down();
    $base = a7request($this);
    $legacy = new BookingRequest($base->id, $base->departureId, $base->booker, [new ParticipantQuote($base->participants[0]->id, $base->booker, '100', '20', '117.89', 'legacy')]);
    app(BookingService::class)->create(a7op($this->operator), $legacy);
    $before = (array) DB::table('booking_participants')->first();
    $migration->up();
    $after = (array) DB::table('booking_participants')->first();
    foreach ($before as $key => $value) {
        expect($after[$key])->toBe($value);
    }
    foreach (['boat_ferry_amount', 'pricing_membership_status', 'vip_discount_rate_snapshot', 'vip_discount_setting_id', 'vip_discount_amount_snapshot'] as $field) {
        expect($after[$field])->toBeNull();
    }
});

it('refuses mixed manual and calculated pricing inputs and requires configured global policy', function () {
    $base = a7request($this);
    expect(fn () => new BookingRequest($base->id, $base->departureId, $base->booker, [$base->participants[0], new ParticipantQuote((string) Str::uuid(), $base->booker, '1', '0', '1', 'manual')]))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(SettingsService::class)->effectiveVipDiscount(CarbonImmutable::parse('2020-01-01')))->toThrow(ApplicationError::class);
    expect(array_keys($base->participants[0]->json()->object() ? (array) $base->participants[0]->json()->object() : []))->toBe(['id', 'traveler']);
});

it('creates nullable Draft boat pricing and rejects negative database values', function () {
    $tours = app(TourService::class);
    $id = (string) Str::uuid();
    $tours->createDeparture(a7op($this->operator), $id, $this->tour, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02'), null, '300', '50', '0');
    expect(DB::table('departures')->where('id', $id)->value('boat_ferry_amount'))->toBe('0.00');
    $tours->amendCatalog(a7op($this->operator), SourceType::Departure, $id, ['boat_ferry_amount' => null]);
    expect(DB::table('departures')->where('id', $id)->value('boat_ferry_amount'))->toBeNull();
    a7reject(fn () => DB::table('departures')->where('id', $id)->update(['boat_ferry_amount' => '-1']));
    a7reject(fn () => DB::table('departures')->where('id', $id)->update(['boat_ferry_amount' => 'NaN']));
});

it('uses new current prices and membership for a later booking without repricing history', function () {
    a7vip($this);
    $first = a7request($this);
    app(BookingService::class)->create(a7op($this->operator), $first);
    $original = (array) DB::table('booking_participants')->where('id', $first->participants[0]->id)->first();
    app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator, '2028-10-01'), '15', 'Future policy');
    $newDeparture = (string) Str::uuid();
    $tour = app(TourService::class);
    $tour->createDeparture(a7op($this->operator, '2028-10-02'), $newDeparture, $this->tour, CarbonImmutable::parse('2028-11-01'), CarbonImmutable::parse('2028-11-02'), 2, '400', '70', '40');
    $tour->publishDeparture(a7op($this->operator, '2028-10-02'), $newDeparture);
    $this->departure = $newDeparture;
    $next = a7request($this);
    app(BookingService::class)->create(a7op($this->operator, '2028-10-02'), $next);
    $p = DB::table('booking_participants')->where('id', $next->participants[0]->id)->first();
    expect($p->pricing_membership_status)->toBe('Normal')->and($p->vip_discount_rate_snapshot)->toBe('0.000000')->and($p->cash_amount)->toBe('510.00')
        ->and((array) DB::table('booking_participants')->where('id', $first->participants[0]->id)->first())->toBe($original);
});

it('preserves pricing timestamp precision immediately after a setting update and on replay', function (bool $vip) {
    if ($vip) {
        a7vip($this);
    }
    $settings = app(SettingsService::class);
    $setting = $settings->appendVipDiscountVersion(a7op($this->operator, '2026-10-01T00:00:00.123456Z'), '20', 'Immediate pricing policy');
    $at = '2026-10-01T00:00:00.123457Z';
    $op = a7op($this->operator, $at);
    $command = a7request($this);
    $service = app(BookingService::class);
    $receipt = $service->create($op, $command);
    $row = DB::table('booking_participants')->where('id', $command->participants[0]->id)->first();
    expect(CarbonImmutable::parse($row->price_snapshot_at)->utc()->format('Y-m-d H:i:s.u'))->toBe('2026-10-01 00:00:00.123457')
        ->and(CarbonImmutable::parse(DB::table('system_settings')->where('id', $setting->id)->value('effective_from'))->utc()->format('u'))->toBe('123456')
        ->and($row->vip_discount_setting_id)->toBe($setting->id)
        ->and($settings->effectiveVipDiscount(CarbonImmutable::parse($row->price_snapshot_at))->id)->toBe($setting->id)
        ->and($row->pricing_membership_status)->toBe($vip ? 'VIP' : 'Normal')
        ->and($row->vip_discount_rate_snapshot)->toBe($vip ? '20.000000' : '0.000000')
        ->and($row->vip_discount_amount_snapshot)->toBe($vip ? '60.00' : '0.00')
        ->and($row->ticket_fee_amount)->toBe('50.00')->and($row->boat_ferry_amount)->toBe('30.00')
        ->and($row->cash_amount)->toBe($vip ? '320.00' : '380.00');
    $settings->appendVipDiscountVersion(a7op($this->operator, '2026-10-01T00:00:00.123458Z'), '15', 'Future pricing only');
    $retry = $service->create(a7op($this->operator, '2026-10-01T00:00:00.999999Z', $op->operationKey), $command);
    expect($retry)->toEqual($receipt)->and(DB::table('booking_participants')->where('id', $row->id)->first())->toEqual($row)
        ->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'booking.created')->count())->toBe(1);
})->with([true, false]);

it('retains the precision provenance constraint and atomically rolls back genuinely invalid evidence', function () {
    app(SettingsService::class)->appendVipDiscountVersion(a7op($this->operator, '2026-10-01T00:00:00.123456Z'), '20', 'Microsecond policy');
    $service = app(BookingService::class);
    $service->create(a7op($this->operator, '2026-10-01T00:00:00.123457Z'), a7request($this));
    $booking = (array) DB::table('bookings')->first();
    $participant = (array) DB::table('booking_participants')->first();
    $booking['id'] = (string) Str::uuid();
    $participant['id'] = (string) Str::uuid();
    $participant['booking_id'] = $booking['id'];
    // A timestamp one microsecond before the setting is genuinely invalid, even in the same second.
    $participant['price_snapshot_at'] = '2026-10-01T00:00:00.123455Z';
    a7reject(function () use ($booking, $participant) {
        DB::table('bookings')->insert($booking);
        DB::table('booking_participants')->insert($participant);
    });
    expect(DB::table('bookings')->where('id', $booking['id'])->exists())->toBeFalse()
        ->and(DB::table('booking_participants')->where('id', $participant['id'])->exists())->toBeFalse()
        ->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1);
    // The failed transaction consumed no seat: the remaining seat still accepts a real Booking.
    $service->create(a7op($this->operator, '2026-10-01T00:00:00.123459Z'), a7request($this));
    expect(DB::table('booking_participants')->count())->toBe(2);
});
