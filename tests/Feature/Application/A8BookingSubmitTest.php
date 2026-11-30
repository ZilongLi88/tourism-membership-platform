<?php

use App\Enums\AuditActorKind;
use App\Queries\BookingEntryRead;
use App\Services\SettingsService;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation;

function a82Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a82-test', new JsonObject((object) []), app(Clock::class));
}
function a82Draft($test, bool $member = false, bool $travels = true, array $companions = [], string $name = 'New public Booker'): string
{
    $path = $test->post($member ? '/member/departures/'.$test->departure.'/booking' : '/booking/departures/'.$test->departure)->assertStatus(303)->headers->get('Location');
    $test->put($path, ['booker_travels' => $travels, 'travelers' => array_map(fn ($n) => ['name' => $n, 'phone' => null], $companions)] + ($member ? [] : ['name' => $name, 'phone' => null]))->assertRedirect();

    return $path;
}
function a82Preview($test, string $path): array
{
    $test->post($path.'/preview')->assertRedirect($path.'/review');

    return $test->get($path.'/review')->assertOk()->viewData('page')['props'];
}
function a82Final(array $p): array
{
    return ['confirmed' => true, 'operation_key' => $p['operation_key'], 'reviewedPricingFingerprint' => $p['preview']['reviewedPricingFingerprint']];
}
function a82Result($test, string $path): array
{
    return $test->get($path.'/review')->assertOk()->viewData('page')['props'];
}
function a82Counts(): array
{
    return array_map(fn ($t) => DB::table($t)->count(), ['customers', 'bookings', 'booking_participants', 'audit_logs', 'notifications', 'payments', 'sun_transactions']);
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-01T00:00:00Z');
    config(['booking-entry.check_per_minute' => 1000, 'booking-entry.start_per_minute' => 1000, 'booking-entry.confirm_per_minute' => 1000, 'booking-entry.confirm_per_day' => 1000]);
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour(), extra: ['tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30', 'capacity' => 10]);
    app(SettingsService::class)->appendVipDiscountVersion(a82Op($this), '20', 'Approved global rate');
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('previews public Guests without rows then commits an unpaid Booking with immutable snapshots', function () {
    $path = a82Draft($this, companions: ['New companion']);
    $before = a82Counts();
    $p = a82Preview($this, $path);
    expect(a82Counts())->toBe($before)->and($p['preview']['total'])->toBe('760.00')->and($p['preview']['participants'][0]['membership'])->toBe('Normal');
    expect(json_encode($p['preview']))->not->toContain('setting_id', 'customer_id', 'evidence_reference');
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    $result = a82Result($this, $path)['result'];
    expect($result['status'])->toBe('Pending')->and($result['payment'])->toBe('Unpaid')->and($result['total'])->toBe('760.00');
    expect(DB::table('customers')->count())->toBe(2)->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(2);
    foreach (DB::table('customers')->get() as $c) {
        expect($c->registered_at)->toBeNull()->and($c->date_of_birth)->toBeNull()->and($c->phone_verified_at)->toBeNull();
    }
    foreach (DB::table('booking_participants')->get() as $r) {
        expect($r->pricing_membership_status)->toBe('Normal')->and($r->vip_discount_rate_snapshot)->toBe('0.000000')->and($r->vip_discount_amount_snapshot)->toBe('0.00')->and($r->cash_amount)->toBe('380.00');
    }
    expect(DB::table('auth_accounts')->count())->toBe(1)->and(DB::table('membership_history')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
    expect(app(BookingEntryRead::class)->departure($this->departure)['available'])->toBe(8);
    foreach (DB::table('notifications')->pluck('payload') as $payload) {
        expect(json_decode($payload)->channel)->toBe('in_app');
    }
});
it('prices each Member traveler independently including a non-traveling VIP Booker', function (bool $vip, bool $self, bool $companion) {
    $a = CustomerLoginFoundation::account();
    $this->actingAs($a);
    if ($vip) {
        MemberPortalFoundation::grant($a->customer_id);
    }
    $path = a82Draft($this, true, $self, $companion ? ['New companion'] : []);
    $p = a82Preview($this, $path);
    $items = $p['preview']['participants'];
    expect($items[0]['membership'])->toBe($self && $vip ? 'VIP' : 'Normal')->and($items[0]['final'])->toBe($self && $vip ? '320.00' : '380.00');
    if ($self && $companion) {
        expect($items[1]['membership'])->toBe('Normal')->and($p['preview']['total'])->toBe($vip ? '700.00' : '760.00');
    }
    foreach ($items as $i) {
        expect($i['ticket'])->toBe('50.00')->and($i['boat'])->toBe('30.00');
    }
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    expect(DB::table('bookings')->value('booker_customer_id'))->toBe($a->customer_id)->and(DB::table('booking_participants')->where('customer_id', $a->customer_id)->count())->toBe($self ? 1 : 0);
})->with([[false, true, false], [true, true, false], [true, true, true], [true, false, true]]);
it('supports a non-traveling Guest Booker and repeated declared traveler names', function () {
    $path = a82Draft($this, travels: false, companions: ['Same companion', 'Same companion']);
    $p = a82Preview($this, $path);
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    expect(DB::table('customers')->count())->toBe(3)->and(DB::table('booking_participants')->count())->toBe(2);
    expect(DB::table('booking_participants')->where('customer_id', DB::table('bookings')->value('booker_customer_id'))->count())->toBe(0);
});
it('refuses stale components setting or membership without partial rows then requires fresh review', function (string $change) {
    $member = $change === 'membership';
    if ($member) {
        $a = CustomerLoginFoundation::account();
        $this->actingAs($a);
    }
    $path = a82Draft($this, $member);
    $p = a82Preview($this, $path);
    if ($change === 'membership') {
        MemberPortalFoundation::grant($a->customer_id);
    } elseif ($change === 'setting') {
        CarbonImmutable::setTestNow('2026-10-02T00:00Z');
        app(SettingsService::class)->appendVipDiscountVersion(a82Op($this), '15', 'New approved rate');
    } else {
        DB::table('departures')->where('id', $this->departure)->update([$change => '90']);
    }
    $before = a82Counts();
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    $q = a82Result($this, $path);
    expect($q['preview'])->toBeNull()->and($q['notice'])->toContain('价格已更新')->and(a82Counts())->toBe($before);
    $this->postJson($path.'/confirm', a82Final($p))->assertUnprocessable();
    $fresh = a82Preview($this, $path);
    $this->post($path.'/confirm', a82Final($fresh))->assertRedirect();
    expect(DB::table('bookings')->count())->toBe(1);
})->with(['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount', 'setting', 'membership']);
it('routes a newly conflicting identity back to review with no Guest or Booking effects', function () {
    $path = a82Draft($this);
    $p = a82Preview($this, $path);
    DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'New public Booker']);
    $before = a82Counts();
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    $q = a82Result($this, $path);
    expect($q['state'])->toBe('review')->and($q['preview'])->toBeNull()->and($q['notice'])->toContain('客服')->and(a82Counts())->toBe($before);
    $this->postJson($path.'/preview')->assertUnprocessable();
});
it('refuses review-required declarations at preview and rechecks newly visible conflicts', function (bool $beforePreview) {
    if (! $beforePreview) {
        CustomerLoginFoundation::account(['display_name' => 'New public Booker']);
    }
    $path = a82Draft($this);
    if ($beforePreview) {
        CustomerLoginFoundation::account(['display_name' => 'New public Booker']);
    }
    if ($beforePreview) {
        $p = a82Preview($this, $path);
        expect($p['state'])->toBe('review')->and($p['preview'])->toBeNull();
    } else {
        $this->postJson($path.'/preview')->assertUnprocessable();
    }
    expect(DB::table('bookings')->count())->toBe(0);
})->with([false, true]);
it('returns successful replay despite later prices conflicts expiry and new-attempt limits', function () {
    $path = a82Draft($this);
    $p = a82Preview($this, $path);
    $input = a82Final($p);
    $this->post($path.'/confirm', $input)->assertRedirect();
    $saved = DB::table('booking_participants')->first();
    DB::table('departures')->where('id', $this->departure)->update(['tour_fee_amount' => '900']);
    CustomerLoginFoundation::account(['display_name' => 'New public Booker']);
    $before = a82Counts();
    $id = $p['intent'];
    $d = session('booking_entry.'.$id);
    $d['expires'] = time() - 1;
    $this->withSession(['booking_entry' => [$id => $d]]);
    session()->save();
    config(['booking-entry.confirm_per_minute' => 0, 'booking-entry.confirm_per_day' => 0]);
    $this->post($path.'/confirm', $input)->assertRedirect();
    expect(a82Counts())->toBe($before)->and(DB::table('booking_participants')->first())->toEqual($saved);
    $this->putJson($path, ['name' => 'Replacement', 'booker_travels' => true, 'travelers' => []])->assertUnprocessable();
});
it('recovers a committed operation when transport completion state was lost', function () {
    $path = a82Draft($this);
    $p = a82Preview($this, $path);
    $input = a82Final($p);
    $this->post($path.'/confirm', $input)->assertRedirect();
    $d = session('booking_entry.'.$p['intent']);
    unset($d['result'], $d['receipt_purpose']);
    $d['expires'] = time() - 1;
    $this->withSession(['booking_entry' => [$p['intent'] => $d]]);
    session()->save();
    $this->post($path.'/confirm', $input)->assertRedirect();
    expect(DB::table('bookings')->count())->toBe(1)->and(a82Result($this, $path)['result'])->not->toBeNull();
});
it('rejects client authority tampering and composition changes invalidate earlier review', function () {
    $path = a82Draft($this);
    $p = a82Preview($this, $path);
    foreach (['customer_id', 'vip_rate', 'cash_amount', 'capacity', 'payment', 'membership'] as $key) {
        $this->postJson($path.'/confirm', a82Final($p) + [$key => 'tampered'])->assertUnprocessable();
    }
    $input = a82Final($p);
    $input['reviewedPricingFingerprint'] = 'pricing-review-v1:'.str_repeat('0', 64);
    $this->postJson($path.'/confirm', $input)->assertUnprocessable();
    $this->put($path, ['name' => 'New public Booker', 'booker_travels' => true, 'travelers' => [['name' => 'Added traveler']]])->assertRedirect();
    $this->postJson($path.'/confirm', a82Final($p))->assertUnprocessable();
    expect(DB::table('customers')->count())->toBe(0);
});
it('handles capacity loss and unavailable Departures without partial rows', function (string $state) {
    $path = a82Draft($this, companions: ['New companion']);
    $p = a82Preview($this, $path);
    if ($state === 'full') {
        DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    } else {
        DB::table('departures')->where('id', $this->departure)->update(['status' => $state]);
    }
    $before = a82Counts();
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    expect(a82Counts())->toBe($before)->and(a82Result($this, $path)['notice'])->not->toBeNull();
})->with(['full', 'Cancelled', 'Draft']);
it('preserves CSRF and refuses foreign Guest receipt sessions and Member substitution', function () {
    $path = a82Draft($this);
    $p = a82Preview($this, $path);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post($path.'/confirm', a82Final($p))->assertStatus(419);
    $d = session('booking_entry.'.$p['intent']);
    $d['session'] = 'foreign';
    $this->withSession(['booking_entry' => [$p['intent'] => $d]]);
    session()->save();
    $this->get($path.'/review')->assertNotFound();
});
it('bounds preview queries for one versus ten new travelers', function () {
    $counts = $reads = $locks = [];
    foreach ([0, 9] as $n) {
        $path = a82Draft($this, companions: array_map(fn ($i) => 'Person '.$i, range(1, $n ?: 1)));
        if ($n === 0) {
            $this->put($path, ['name' => 'New public Booker', 'booker_travels' => true, 'travelers' => []])->assertRedirect();
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->post($path.'/preview')->assertRedirect();
        $log = DB::getQueryLog();
        $counts[] = count($log);
        $locks[] = count(array_filter($log, fn ($q) => str_contains($q['query'], 'pg_advisory_xact_lock')));
        $reads[] = count($log) - end($locks);
        DB::disableQueryLog();
    }
    // Each additional declared identity requires one source lock and one canonical-name lock.
    expect($counts[0])->toBeLessThanOrEqual(40)->and($locks[1] - $locks[0])->toBe(18)
        ->and($reads[1])->toBe($reads[0])->and($counts[1])->toBeLessThanOrEqual(60);
    file_put_contents('/tmp/a82-query-counts.json', json_encode($counts));
});

it('preserves uncertain completed receipts when another intent starts after expiry', function () {
    $path = a82Draft($this);
    $p = a82Preview($this, $path);
    $input = a82Final($p);
    $this->post($path.'/confirm', $input)->assertRedirect();
    $d = session('booking_entry.'.$p['intent']);
    unset($d['result'], $d['receipt_purpose']);
    $d['expires'] = time() - 1;
    $this->withSession(['booking_entry' => [$p['intent'] => $d]]);
    session()->save();
    $this->post('/booking/departures/'.$this->departure)->assertRedirect();
    $this->post($path.'/confirm', $input)->assertRedirect();
    expect(DB::table('bookings')->count())->toBe(1)->and(a82Result($this, $path)['result'])->not->toBeNull();
});

it('keeps completed Member replay after membership and all catalog prices change without repricing', function () {
    $account = CustomerLoginFoundation::account();
    $this->actingAs($account);
    $path = a82Draft($this, true, true, ['New protected companion']);
    $p = a82Preview($this, $path);
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    $rows = DB::table('booking_participants')->orderBy('id')->get();
    MemberPortalFoundation::grant($account->customer_id);
    DB::table('departures')->where('id', $this->departure)->update(['tour_fee_amount' => '350', 'ticket_fee_amount' => '75', 'boat_ferry_amount' => '40']);
    CarbonImmutable::setTestNow('2026-10-02T00:00Z');
    app(SettingsService::class)->appendVipDiscountVersion(a82Op($this), '15', 'Later policy');
    $before = a82Counts();
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    expect(a82Counts())->toBe($before)->and(DB::table('booking_participants')->orderBy('id')->get())->toEqual($rows);
});

it('refuses mismatched operation keys and forged server identity without leaking another Member', function () {
    $account = CustomerLoginFoundation::account();
    $this->actingAs($account);
    $path = a82Draft($this, true);
    $p = a82Preview($this, $path);
    $other = CustomerLoginFoundation::account(['display_name' => 'Different Member']);
    $this->postJson($path.'/preview', ['customer_id' => $other->customer_id])->assertUnprocessable();
    $this->postJson($path.'/confirm', array_replace(a82Final($p), ['operation_key' => (string) Str::uuid()]))->assertUnprocessable();
    $d = session('booking_entry.'.$p['intent']);
    $d['people'][0]['id'] = $other->customer_id;
    $this->withSession(['booking_entry' => [$p['intent'] => $d]]);
    session()->save();
    $this->postJson($path.'/confirm', a82Final($p))->assertForbidden();
    expect(DB::table('bookings')->count())->toBe(0);
});

it('rolls back Guest creation when authoritative settings are unavailable at submission', function () {
    $path = a82Draft($this, companions: ['New companion']);
    $p = a82Preview($this, $path);
    // Simulate authoritative clock/config unavailability without deleting append-only settings.
    CarbonImmutable::setTestNow('2026-09-30T00:00Z');
    $before = a82Counts();
    $this->post($path.'/confirm', a82Final($p))->assertRedirect();
    expect(a82Counts())->toBe($before)->and(a82Result($this, $path)['preview'])->toBeNull();
});

it('serializes two reviewed Guest commands for the last seat with no losing Guest residue', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $inputs = [];
    foreach (['First independent Booker', 'Second independent Booker'] as $name) {
        $path = a82Draft($this, name: $name);
        $p = a82Preview($this, $path);
        $inputs[] = ['draft' => session('booking_entry.'.$p['intent']), 'fingerprint' => $p['preview']['reviewedPricingFingerprint'], 'operation' => (string) Str::uuid()];
    }
    expect(DB::table('customers')->count())->toBe(0);
    $owner = DB::connection('pgsql');
    $workers = [];
    $owner->beginTransaction();
    $owner->table('departures')->where('id', $this->departure)->lockForUpdate()->first();
    try {
        foreach ($inputs as $input) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/A8BookingSubmitWorker.php')], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $worker->setInput(json_encode($input));
            $worker->setTimeout(20);
            $worker->start();
            $workers[] = $worker;
        }
        foreach ($workers as $worker) {
            $deadline = microtime(true) + 10;
            do {
                $pid = json_decode(explode("\n", $worker->getOutput())[0])->pid ?? null;
                if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            expect($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists())->toBeTrue();
        }
    } finally {
        $owner->rollBack();
    }
    $outcomes = [];
    foreach ($workers as $worker) {
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
        $outcomes[] = trim(explode("\n", trim($worker->getOutput()))[1] ?? 'missing');
    }
    sort($outcomes);
    expect($outcomes)->toBe(['created', 'departure_full'])->and(DB::table('customers')->count())->toBe(1)
        ->and(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1)
        ->and(app(BookingEntryRead::class)->departure($this->departure)['available'])->toBe(0);
});

it('bounds submission preparation while retaining transactional per-traveler writes', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 30]);
    $counts = [];
    foreach ([1, 10] as $n) {
        $path = a82Draft($this, name: 'Budget Booker '.$n, companions: $n === 1 ? [] : array_map(fn ($i) => 'Budget traveler '.$i, range(1, 9)));
        $p = a82Preview($this, $path);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->post($path.'/confirm', a82Final($p))->assertRedirect();
        $counts[] = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect(a82Result($this, $path)['result']['travelers'])->toBe($n);
    }
    expect($counts[0])->toBeLessThanOrEqual(60)->and($counts[1])->toBeLessThanOrEqual(220);
    file_put_contents('/tmp/a82-submit-query-counts.json', json_encode($counts));
});
