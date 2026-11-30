<?php

use App\Enums\AuditActorKind;
use App\Queries\CustomerBookingReceipt;
use App\Queries\Member\TripsRead;
use App\Services\BookingService;
use App\Services\SettingsService;
use App\Services\TourService;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\CustomerLoginFoundation;

function a83Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a83-test', new JsonObject((object) []), app(Clock::class));
}
function a83Draft($test, bool $member = false, bool $travels = true, array $companions = [], string $name = 'New public Booker'): string
{
    $path = $test->post($member ? '/member/departures/'.$test->departure.'/booking' : '/booking/departures/'.$test->departure)->assertStatus(303)->headers->get('Location');
    $test->put($path, ['booker_travels' => $travels, 'travelers' => array_map(fn ($n) => ['name' => $n, 'phone' => null], $companions)] + ($member ? [] : ['name' => $name, 'phone' => null]))->assertRedirect();

    return $path;
}
function a83Preview($test, string $path): array
{
    $test->post($path.'/preview')->assertRedirect($path.'/review');

    return $test->get($path.'/review')->assertOk()->viewData('page')['props'];
}
function a83Final(array $p): array
{
    return ['confirmed' => true, 'operation_key' => $p['operation_key'], 'reviewedPricingFingerprint' => $p['preview']['reviewedPricingFingerprint']];
}
function a83Result($test, string $path): array
{
    return $test->get($path.'/review')->assertOk()->viewData('page')['props'];
}
function a83Counts(): array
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
    app(SettingsService::class)->appendVipDiscountVersion(a83Op($this), '20', 'Approved global rate');
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('shows a scoped Member success and My Trips for traveling and separate Bookers', function (bool $travels) {
    $account = CustomerLoginFoundation::account();
    $this->actingAs($account);
    $path = a83Draft($this, true, $travels, ['Receipt companion']);
    $preview = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($preview))->assertRedirect();
    $page = $this->get($path.'/review')->assertOk()->viewData('page');
    expect($page['component'])->toBe('Booking/Success');
    $r = $page['props']['result'];
    expect($r['booker_travels'])->toBe($travels)->and($r['travelers'])->toBe($travels ? 2 : 1)
        ->and($r['status'])->toBe('Pending')->and($r['payment'])->toBe('Unpaid')
        ->and($r['total'])->toBe($travels ? '760.00' : '380.00')->and($r['reference'])->toMatch('/^RT-[A-F0-9]{20}$/');
    $booking = DB::table('bookings')->value('id');
    expect(json_encode($r))->not->toContain('setting_version', 'fingerprint', $account->customer_id);
    $list = $this->get('/member/trips')->assertOk()->viewData('page')['props']['trips'];
    expect($list['items'][0]['id'])->toBe($booking)->and($list['items'][0]['reference'])->toBe($r['reference']);
    $trip = $this->get($r['trip_url'])->assertOk()->viewData('page')['props']['trip'];
    expect($trip['booking_total'])->toBe($r['total'])->and($trip['participant_count'])->toBe($r['travelers'])
        ->and($trip['own_saved_prices'])->toHaveCount($travels ? 1 : 0);
    expect(json_encode($trip))->not->toContain('Receipt companion');
    $other = CustomerLoginFoundation::account(['display_name' => 'Other member']);
    session()->forget('password_hash_web');
    session()->save();
    $this->actingAs($other)->get($path.'/review')->assertNotFound();
    $this->get('/member/trips/'.$booking)->assertNotFound();
})->with([true, false]);

it('refreshes a Guest receipt without creating account or claim authority and recovers lost transport state', function () {
    $path = a83Draft($this, companions: ['Receipt companion']);
    $p = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    $before = a83Counts();
    $r = a83Result($this, $path)['result'];
    expect($r['trip_url'])->toBeNull()->and($r['people'])->toHaveCount(2);
    expect(json_encode($r))->not->toContain(DB::table('bookings')->value('id'), 'customer_id', 'handoff', 'claim');
    $draft = session('booking_entry.'.$p['intent']);
    unset($draft['result'], $draft['receipt_purpose']);
    $draft['expires'] = time() - 10;
    $this->withSession(['booking_entry' => [$p['intent'] => $draft]]);
    session()->save();
    expect(a83Result($this, $path)['result'])->toBe($r);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    expect(a83Result($this, $path)['result'])->toBe($r)->and(a83Counts())->toBe($before);
    expect(DB::table('auth_accounts')->count())->toBe(1);
    $this->get('/member/trips')->assertRedirect();
    $this->get('/booking/guest/'.Str::uuid().'/review')->assertNotFound();
    $this->withSession(['booking_entry' => []]);
    session()->save();
    $this->get($path.'/review')->assertNotFound();
});

it('rejects wrong receipt purpose and session without exposing a Booking', function (string $field, string $value) {
    $path = a83Draft($this);
    $p = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    $draft = session('booking_entry.'.$p['intent']);
    $draft[$field] = $value;
    $this->withSession(['booking_entry' => [$p['intent'] => $draft]]);
    session()->save();
    $this->get($path.'/review')->assertNotFound();
    expect(DB::table('bookings')->count())->toBe(1);
})->with([['receipt_purpose', 'registration'], ['session', 'foreign-session'], ['purpose', 'admin-booking']]);

it('reads receipts with three constant queries for multiple travelers', function () {
    $path = a83Draft($this, companions: array_fill(0, 8, 'Repeated legitimate traveler'));
    $p = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $receipt = app(CustomerBookingReceipt::class)->read(session('booking_entry.'.$p['intent']));
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBe(3)->and($receipt['travelers'])->toBe(9)->and($receipt['total'])->toBe('3420.00');
});

it('surfaces the existing in-app event once and preserves recipient read scoping', function () {
    $account = CustomerLoginFoundation::account();
    $this->actingAs($account);
    $path = a83Draft($this, true);
    $p = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    $inbox = $this->get('/member/notifications')->assertOk()->viewData('page')['props']['inbox'];
    expect($inbox['items'])->toHaveCount(1)->and($inbox['items'][0]['title'])->toBe('报名已提交')->and($inbox['items'][0]['read_at'])->toBeNull();
    $notification = $inbox['items'][0]['id'];
    $detail = $this->get('/member/notifications/'.$notification)->assertOk()->viewData('page')['props'];
    $this->patch('/member/notifications/'.$notification.'/read', ['operation_key' => $detail['operation_key']])->assertRedirect();
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    $after = $this->get('/member/notifications')->assertOk()->viewData('page')['props']['inbox'];
    expect($after['items'])->toHaveCount(1)->and($after['items'][0]['read_at'])->not->toBeNull();
    $other = CustomerLoginFoundation::account(['display_name' => 'Unrelated member']);
    session()->forget('password_hash_web');
    session()->save();
    $this->actingAs($other)->get('/member/notifications/'.$notification)->assertNotFound();
    expect(DB::table('payments')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('refreshes operational status while preserving historical amounts after Admin lifecycle actions', function (string $action) {
    $path = a83Draft($this, companions: ['Unchanged companion']);
    $p = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    $booking = DB::table('bookings')->value('id');
    $before = a83Result($this, $path)['result'];
    if ($action === 'departure') {
        app(TourService::class)->cancelDeparture(a83Op($this), $this->departure, 'Weather');
    } elseif ($action === 'participant') {
        app(BookingService::class)->cancelParticipant(a83Op($this), DB::table('booking_participants')->value('id'), 'Requested');
    } elseif ($action === 'booking') {
        app(BookingService::class)->cancelBooking(a83Op($this), $booking, 'Requested');
    } else {
        app(BookingService::class)->confirm(a83Op($this), $booking, 'Confirmed by staff');
    }
    $after = a83Result($this, $path)['result'];
    expect($after['total'])->toBe($before['total'])->and($after['reference'])->toBe($before['reference'])
        ->and($after['payment'])->toBe('Unpaid')->and(array_column($after['people'], 'amount'))->toBe(array_column($before['people'], 'amount'));
    if ($action === 'departure') {
        expect($after['departure_status'])->toBe('Cancelled');
    } elseif ($action === 'participant') {
        expect($after['reserved'])->toBe(1);
    } elseif ($action === 'booking') {
        expect($after['status'])->toBe('Cancelled')->and($after['reserved'])->toBe(0);
    } else {
        expect($after['status'])->toBe('Confirmed');
    }
    expect(DB::table('payments')->count())->toBe(0);
})->with(['confirm', 'booking', 'participant', 'departure']);

it('keeps post-booking My Trips reads bounded without companion snapshot expansion', function () {
    $account = CustomerLoginFoundation::account();
    $this->actingAs($account);
    $path = a83Draft($this, true, false, array_fill(0, 8, 'Same named companion'));
    $p = a83Preview($this, $path);
    $this->post($path.'/confirm', a83Final($p))->assertRedirect();
    $booking = DB::table('bookings')->value('id');
    $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $account->customer_id, initiatingAccountId: $account->id);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $list = app(TripsRead::class)->page($account->customer_id, 'upcoming', '2026-10-01', 20, 1);
    $listCount = count(DB::getQueryLog());
    DB::flushQueryLog();
    $detail = app(TripsRead::class)->detail($account->customer_id, $actor, $booking)->toArray();
    $detailCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($listCount)->toBe(3)->and($detailCount)->toBe(7)
        ->and($list['items'])->toHaveCount(1)->and($detail['participant_count'])->toBe(8)
        ->and($detail['booking_total'])->toBe('3040.00')->and($detail['own_saved_prices'])->toBe([]);
});
