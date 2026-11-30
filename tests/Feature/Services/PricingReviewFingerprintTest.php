<?php

use App\Enums\AuditActorKind;
use App\Services\BookingService;
use App\Services\SettingsService;
use App\Services\TourService;
use App\Support\Application\ErrorOutcomes;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingPricing;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Bookings\ParticipantQuote;
use App\Support\Bookings\PricingReviewFingerprint;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\PostgresLocks;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function fpOp(string $operator, string $at = '2026-10-01T00:00:00Z', ?string $key = null): OperationContext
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
function fpRequest($test, bool $guest = false): BookingRequest
{
    $id = $guest ? (string) Str::uuid() : $test->customer;
    $identity = new BookingIdentity($id, 'Explicit traveler', '+64211234567', 'review/'.$id, $guest);

    return new BookingRequest((string) Str::uuid(), $test->departure, $identity, [new BookingTraveler((string) Str::uuid(), $identity)]);
}
function fpVip($test): void
{
    for ($i = 1; $i <= 12; $i++) {
        DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $test->customer, 'travel_date' => '2026-09-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'source_type' => 'manual_verified_history', 'source_reference' => 'fixture-'.$test->customer.'-'.$i, 'source_key' => 'fixture-'.$test->customer.'-'.$i, 'verified_by' => $test->operator, 'verified_at' => '2026-09-20T00:00Z', 'evidence_note' => 'Verified fixture history', 'validity_status' => 'Valid']);
    }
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
    $this->setting = app(SettingsService::class)->appendVipDiscountVersion(fpOp($this->operator, '2026-09-01T00:00Z'), '20', 'Explicit global setting');
});

/** Server preview fixture: shared pricing calculation under the same ordered input locks; no writes. */
function fpPreview($test, BookingRequest $command): array
{
    $op = fpOp($test->operator);

    return (new Transactions(DB::connection()))->run($op, function ($scope) use ($command, $op) {
        $locks = app(PostgresLocks::class);
        $locks->operation($scope, 'test.preview', []);
        app(SettingsService::class)->lockVipDiscount($scope);
        $locks->customers($scope, array_values(array_unique(array_map(fn ($p) => $p->traveler->id, $command->participants))));
        $scope->enterLockStage(3);
        $d = DB::table('departures')->where('id', $command->departureId)->lockForUpdate()->first();
        $prices = [];
        foreach ($command->participants as $p) {
            $prices[$p->id] = (object) app(BookingPricing::class)->capture($scope, $d, $p->traveler->id, $op->clock->now());
        }

        return [$prices, PricingReviewFingerprint::from($command, $prices)];
    });
}
function fpReviewed(BookingRequest $c, string $fingerprint): BookingRequest
{
    return new BookingRequest($c->id, $c->departureId, $c->booker, $c->participants, reviewedPricingFingerprint: $fingerprint);
}
function fpRefuses($test, BookingRequest $command): void
{
    $before = DB::table('customers')->count();
    try {
        app(BookingService::class)->create(fpOp($test->operator), $command);
        throw new RuntimeException('Expected stale review refusal');
    } catch (ApplicationError $e) {
        expect($e->reasonCode)->toBe('pricing_review_changed');
    }
    expect(DB::table('bookings')->count())->toBe(0)->and(DB::table('booking_participants')->count())->toBe(0)
        ->and(DB::table('customers')->count())->toBe($before)->and(DB::table('audit_logs')->where('action', 'booking.created')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
}
it('matches server pricing review and saves exactly reviewed Normal and VIP snapshots', function (bool $vip) {
    if ($vip) {
        fpVip($this);
    }
    $c = fpRequest($this);
    [$prices,$hash] = fpPreview($this, $c);
    expect(DB::table('bookings')->count())->toBe(0)->and($hash)->toMatch('/^pricing-review-v1:[a-f0-9]{64}$/');
    $result = app(BookingService::class)->create(fpOp($this->operator), fpReviewed($c, $hash));
    expect((array) $result->pricing)->toEqual($prices);
    foreach ((array) $prices[$c->participants[0]->id] as $field => $value) {
        expect(DB::table('booking_participants')->value($field))->toBe($value);
    }
})->with([false, true]);
it('refuses stale component previews with no Booking snapshot or occupied seat', function (string $field) {
    $c = fpRequest($this);
    [, $hash] = fpPreview($this, $c);
    app(TourService::class)->amendCatalog(fpOp($this->operator), SourceType::Departure, $this->departure, [$field => '400.00']);
    fpRefuses($this, fpReviewed($c, $hash));
})->with(['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount']);
it('detects setting version changes even for a Normal zero-discount traveler', function (bool $vip) {
    if ($vip) {
        fpVip($this);
    }
    $c = fpRequest($this);
    [, $hash] = fpPreview($this, $c);
    app(SettingsService::class)->appendVipDiscountVersion(fpOp($this->operator, '2026-09-30T00:00Z'), '20', 'New same-rate version');
    fpRefuses($this, fpReviewed($c, $hash));
})->with([false, true]);
it('detects a changed VIP rate and authoritative membership', function (string $change) {
    $c = fpRequest($this);
    [, $hash] = fpPreview($this, $c);
    if ($change === 'membership') {
        fpVip($this);
    } else {
        app(SettingsService::class)->appendVipDiscountVersion(fpOp($this->operator, '2026-09-30T00:00Z'), '15', 'Changed rate');
    }
    fpRefuses($this, fpReviewed($c, $hash));
})->with(['membership', 'rate']);
it('returns completed original receipt before comparing changed current inputs', function () {
    $c = fpRequest($this);
    [, $hash] = fpPreview($this, $c);
    $c = fpReviewed($c, $hash);
    $op = fpOp($this->operator);
    $first = app(BookingService::class)->create($op, $c);
    fpVip($this);
    app(SettingsService::class)->appendVipDiscountVersion(fpOp($this->operator, '2026-09-30T00:00Z'), '15', 'Changed rate');
    app(TourService::class)->amendCatalog(fpOp($this->operator), SourceType::Departure, $this->departure, ['tour_fee_amount' => '600.00', 'ticket_fee_amount' => '80.00', 'boat_ferry_amount' => '40.00']);
    $second = app(BookingService::class)->create($op, $c);
    expect($second)->toEqual($first)->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1);
    expect(fn () => app(BookingService::class)->create($op, fpReviewed($c, 'pricing-review-v1:'.str_repeat('0', 64))))->toThrow(ApplicationError::class);
});
it('refuses a random or caller-fabricated pricing digest without treating prices as authority', function (bool $fabricated) {
    $c = fpRequest($this);
    [$prices,$hash] = fpPreview($this, $c);
    if ($fabricated) {
        $prices[$c->participants[0]->id]->cash_amount = '1.00';
        $hash = PricingReviewFingerprint::from($c, $prices);
    } else {
        $hash = 'pricing-review-v1:'.str_repeat('0', 64);
    }
    fpRefuses($this, fpReviewed($c, $hash));
})->with([false, true]);
it('rolls back a newly staged Guest on mismatched review', function () {
    fpRefuses($this, fpReviewed(fpRequest($this, true), 'pricing-review-v1:'.str_repeat('0', 64)));
});
it('canonically binds all ordered participants their identities and the booking departure', function () {
    $c = fpRequest($this);
    $second = new BookingTraveler((string) Str::uuid(), $c->booker);
    $c = new BookingRequest($c->id, $c->departureId, $c->booker, [$c->participants[0], $second]);
    [$prices,$hash] = fpPreview($this, $c);
    $reordered = [];
    foreach (array_reverse($prices, true) as $id => $p) {
        $reordered[$id] = (object) array_reverse((array) $p, true);
    }
    expect(PricingReviewFingerprint::from($c, $reordered))->toBe($hash);
    foreach ([new BookingRequest($c->id, $c->departureId, $c->booker, array_reverse($c->participants)),
        new BookingRequest($c->id, $c->departureId, $c->booker, [$second])] as $changed) {
        fpRefuses($this, fpReviewed($changed, $hash));
    }
    $other = new BookingIdentity((string) Str::uuid(), 'Other', null, 'Exact test evidence');
    $changed = new BookingRequest($c->id, $c->departureId, $c->booker, [new BookingTraveler($c->participants[0]->id, $other), $second]);
    expect(PricingReviewFingerprint::from($changed, $prices))->not->toBe($hash);
    $changed = new BookingRequest($c->id, (string) Str::uuid(), $c->booker, $c->participants);
    expect(PricingReviewFingerprint::from($changed, $prices))->not->toBe($hash);
});
it('keeps null review absent from legacy canonical intent and accepts optional calculated callers', function () {
    $c = fpRequest($this);
    expect(property_exists($c->json()->object(), 'reviewed_pricing_fingerprint'))->toBeFalse();
    app(BookingService::class)->create(fpOp($this->operator), $c);
    expect(DB::table('bookings')->count())->toBe(1);
    expect(fn () => fpReviewed($c, 'malformed'))->toThrow(InvalidArgumentException::class);
    $legacy = new ParticipantQuote((string) Str::uuid(), $c->booker, '300.00', '50.00', '350.00', 'legacy-approved');
    expect(fn () => new BookingRequest((string) Str::uuid(), $c->departureId, $c->booker, [$legacy], reviewedPricingFingerprint: 'pricing-review-v1:'.str_repeat('0', 64)))->toThrow(InvalidArgumentException::class);
});
it('maps the refusal without exposing fingerprints or internal pricing data', function () {
    $outcome = app(ErrorOutcomes::class)->from(new ApplicationError('pricing_review_changed'));
    expect($outcome->status)->toBe(409)->and($outcome->message)->toBe('Pricing changed since review. Review the updated price before booking.');
});
it('compares reviewed prices after waiting on locks while preserving last-seat atomicity', function (bool $priceChanged) {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $commands = [fpRequest($this), fpRequest($this)];
    $hashes = array_map(fn ($c) => fpPreview($this, $c)[1], $commands);
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('departures')->where('id', $this->departure)->lockForUpdate()->first();
    if ($priceChanged) {
        $owner->table('departures')->where('id', $this->departure)->update(['boat_ferry_amount' => '99.00']);
    }
    $workers = [];
    try {
        foreach ($commands as $index => $command) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/A7PricingWorker.php')], base_path(),
                ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $process->setInput(json_encode(['fingerprint' => $hashes[$index], 'customer' => $command->booker->id, 'departure' => $this->departure,
                'booking' => $command->id, 'participant' => $command->participants[0]->id, 'operation' => (string) Str::uuid()]));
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
        $count = $priceChanged ? 0 : 1;
        expect($outcomes)->toBe($priceChanged ? ['pricing_review_changed', 'pricing_review_changed'] : ['created', 'departure_full']);
        expect(DB::table('bookings')->count())->toBe($count)
            ->and(DB::table('booking_participants')->whereNotNull('pricing_membership_status')->count())->toBe($count)
            ->and(DB::table('audit_logs')->where('action', 'booking.created')->count())->toBe($count);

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
})->with([false, true]);
it('reviews distinct Normal and VIP traveler results and detects a change to only one traveler', function () {
    fpVip($this);
    $c = fpRequest($this);
    $other = new BookingIdentity((string) Str::uuid(), 'Second traveler', null, 'Exact selected identity');
    DB::table('customers')->insert(['id' => $other->id, 'display_name' => $other->name]);
    $second = new BookingTraveler((string) Str::uuid(), $other);
    $c = new BookingRequest($c->id, $c->departureId, $c->booker, [$c->participants[0], $second]);
    [$prices,$hash] = fpPreview($this, $c);
    expect($prices[$c->participants[0]->id]->cash_amount)->toBe('320.00')->and($prices[$second->id]->cash_amount)->toBe('380.00');
    fpVip((object) ['customer' => $other->id, 'operator' => $this->operator]);
    fpRefuses($this, fpReviewed($c, $hash));
    [$updated,$fresh] = fpPreview($this, $c);
    $result = app(BookingService::class)->create(fpOp($this->operator), fpReviewed($c, $fresh));
    expect((array) $result->pricing)->toEqual($updated)->and(DB::table('booking_participants')->count())->toBe(2);
});
