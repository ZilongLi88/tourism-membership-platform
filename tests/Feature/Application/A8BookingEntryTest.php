<?php

use App\Queries\BookingEntryRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation;

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-11T00:00Z');
    config(['booking-entry.start_per_minute' => 1000, 'booking-entry.check_per_minute' => 1000]);
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->tour = CatalogFoundation::tour();
    $this->departure = CatalogFoundation::departure($this->tour);
});
afterEach(fn () => CarbonImmutable::setTestNow());
function a81Start($t, bool $member = false): string
{
    return $t->post($member ? '/member/departures/'.$t->departure.'/booking' : '/booking/departures/'.$t->departure)->assertStatus(303)->headers->get('Location');
}
function a81Props($t, string $path): array
{
    return $t->get($path)->assertOk()->viewData('page')['props'];
}
function a81Input(array $changes = []): array
{
    return array_replace(['name' => 'New declared booker', 'phone' => '0211234567', 'booker_travels' => true, 'travelers' => []], $changes);
}
it('starts a public session intent with safe DTOs and no domain writes', function () {
    $page = $this->get('/booking/departures/'.$this->departure)->assertOk();
    expect($page->viewData('page')['props']['departure']['available'])->toBe(20);
    $path = a81Start($this);
    $this->put($path, a81Input())->assertRedirect();
    $p = a81Props($this, $path);
    expect($p['state'])->toBe('ready')->and($p['booker'])->toBeNull()->and($p['input']['phone'])->toBe('0211234567');
    foreach (['customers', 'bookings', 'booking_participants', 'payments', 'sun_transactions', 'auth_accounts'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(json_encode($p))->not->toContain('fingerprint', 'vip_discount', 'cash_amount', 'customer_id', 'audit_logs');
    expect($this->get('/tours/'.$this->tour)->viewData('page')['props']['booking_entries'])->toHaveKey($this->departure);
});
it('refuses ineligible Departures without intent or hidden catalog exposure', function (string $status, string $at, ?int $capacity) {
    $id = CatalogFoundation::departure($this->tour, $status, $at, ['capacity' => $capacity]);
    $this->get('/booking/departures/'.$id)->assertNotFound();
    $this->post('/booking/departures/'.$id)->assertNotFound();
})->with([['Draft', '2027-01-10T09:00+13:00', null], ['Cancelled', '2027-01-10T09:00+13:00', 20], ['Published', '2026-10-11T13:00+13:00', 20]]);
it('shows sold out and does not start or reserve seats', function () {
    $customer = CustomerLoginFoundation::account()->customer_id;
    $booking = MemberPortalFoundation::booking($customer);
    $id = DB::table('bookings')->where('id', $booking)->value('departure_id');
    DB::table('departures')->where('id', $id)->update(['capacity' => 1]);
    expect($this->get('/booking/departures/'.$id)->assertOk()->viewData('page')['props']['departure']['available'])->toBe(0);
    $this->postJson('/booking/departures/'.$id)->assertUnprocessable();
    expect(DB::table('bookings')->count())->toBe(1);
});
it('binds a Member Booker to their principal for all approved traveling patterns', function (bool $self, bool $companion) {
    $account = CustomerLoginFoundation::account(['display_name' => 'Trusted Booker']);
    $this->actingAs($account);
    $this->get('/booking/departures/'.$this->departure)->assertRedirect('/member/departures/'.$this->departure.'/booking');
    $path = a81Start($this, true);
    $this->put($path, ['booker_travels' => $self, 'travelers' => $companion ? [['name' => 'New companion', 'phone' => null]] : []])->assertRedirect();
    $p = a81Props($this, $path);
    expect($p['booker']['name'])->toBe('Trusted Booker')->and($p['state'])->toBe('ready');
    $d = session('booking_entry.'.$p['intent']);
    expect($d['people'][0]['id'])->toBe($account->customer_id)->and($d['people'][0]['identity'])->toBe('self')->and(DB::table('customers')->count())->toBe(1);
})->with([[true, false], [true, true], [false, true]]);
it('keeps companions Normal candidates even for a VIP Booker and permits separate repeated names', function () {
    $account = CustomerLoginFoundation::account();
    MemberPortalFoundation::grant($account->customer_id);
    $this->actingAs($account);
    $path = a81Start($this, true);
    $this->put($path, ['booker_travels' => true, 'travelers' => [['name' => 'Same New Name', 'phone' => null], ['name' => 'Same New Name', 'phone' => null]]])->assertRedirect();
    $p = a81Props($this, $path);
    $people = session('booking_entry.'.$p['intent'])['people'];
    expect($p['state'])->toBe('ready')->and($people[1]['id'])->not->toBe($people[2]['id'])->and($people[1]['pricing_basis'])->toBe('Normal')->and($people[2]['pricing_basis'])->toBe('Normal');
    expect(json_encode($p))->not->toContain('VIP', 'membership_history', 'customer_id');
});
it('routes exact normalized existing names to safe review without linking or disclosure', function () {
    $account = CustomerLoginFoundation::account(['display_name' => 'Existing Person']);
    MemberPortalFoundation::grant($account->customer_id);
    $path = a81Start($this);
    $this->put($path, a81Input(['name' => ' Existing Person ', 'phone' => null]))->assertRedirect();
    $p = a81Props($this, $path);
    expect($p['state'])->toBe('review')->and(json_encode($p))->not->toContain($account->customer_id, $account->id, 'VIP', 'registered_at');
    expect(session('booking_entry.'.$p['intent'])['people'][0]['id'])->not->toBe($account->customer_id);
    expect(DB::table('customers')->count())->toBe(1)->and(DB::table('bookings')->count())->toBe(0);
});
it('does not use phone equality fuzzy names or significant whitespace as identity', function () {
    CustomerLoginFoundation::account(['display_name' => 'Shared Person', 'phone' => '+64211234567']);
    $path = a81Start($this);
    $this->put($path, a81Input(['name' => "Shared Person\t"]))->assertRedirect();
    expect(a81Props($this, $path)['state'])->toBe('ready');
    $this->put($path, a81Input(['name' => 'Different Person']))->assertRedirect();
    expect(a81Props($this, $path)['state'])->toBe('ready');
});
it('supports a Guest Booker not traveling and requires at least one traveler', function () {
    $path = a81Start($this);
    $this->putJson($path, a81Input(['booker_travels' => false]))->assertUnprocessable();
    $this->put($path, a81Input(['booker_travels' => false, 'travelers' => [['name' => 'Traveling companion', 'phone' => null]]]))->assertRedirect();
    expect(a81Props($this, $path)['state'])->toBe('ready');
});
it('rejects customer departure price membership and purpose input substitution', function (array $extra) {
    $path = a81Start($this);
    $this->putJson($path, a81Input() + $extra)->assertUnprocessable();
    expect(DB::table('customers')->count())->toBe(0);
})->with([[['customer_id' => '00000000-0000-4000-8000-000000000000']], [['departure' => '00000000-0000-4000-8000-000000000000']], [['vip' => true]], [['cash_amount' => '1']], [['purpose' => 'admin']]]);
it('refuses traveler Customer ids and Member Booker replacement', function () {
    $path = a81Start($this);
    $this->putJson($path, a81Input(['travelers' => [['name' => 'New', 'customer_id' => (string) Str::uuid()]]]))->assertUnprocessable();
    $this->actingAs(CustomerLoginFoundation::account());
    $path = a81Start($this, true);
    $this->putJson($path, a81Input())->assertUnprocessable();
});
it('rejects foreign expired and purpose-confused intents', function (string $field) {
    $path = a81Start($this);
    $p = a81Props($this, $path);
    $d = session('booking_entry.'.$p['intent']);
    $d[$field] = $field === 'expires' ? time() - 1 : 'foreign';
    $this->withSession(['booking_entry' => [$p['intent'] => $d]]);
    session()->save();
    $this->get($path)->assertNotFound();
    $this->putJson($path, a81Input())->assertNotFound();
})->with(['session', 'purpose', 'account', 'expires']);
it('preserves portal CSRF and unauthenticated Member boundaries', function () {
    $this->get('/member/departures/'.$this->departure.'/booking')->assertRedirect('/login');
    $this->actingAs(ApplicationFoundation::account('operator'));
    $this->get('/booking/departures/'.$this->departure)->assertForbidden();
    $this->get('/member/departures/'.$this->departure.'/booking')->assertForbidden();
    auth()->logout();
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/booking/departures/'.$this->departure)->assertStatus(419);
});
it('bounds conflict and eligibility queries and applies public rate limits', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(BookingEntryRead::class)->departure($this->departure);
    app(BookingEntryRead::class)->conflicts(array_fill(0, 10, 'New name'));
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBe(2);
    config(['booking-entry.start_per_minute' => 1]);
    $this->post('/booking/departures/'.$this->departure)->assertStatus(303);
    $this->post('/booking/departures/'.$this->departure)->assertStatus(429);
});
it('keeps pricing submission receipt cancellation and financial routes absent', function () {
    foreach (['/booking/guest/preview', '/booking/guest', '/member/bookings', '/member/bookings/preview', '/booking/receipt', '/booking/cancel', '/booking/pay'] as $path) {
        $this->postJson($path)->assertNotFound();
    }
});

it('clears prior readiness on invalid replacement and keeps a safe intent return path', function () {
    $path = a81Start($this);
    $this->put($path, a81Input())->assertRedirect();
    expect(a81Props($this, $path)['state'])->toBe('ready');
    $this->putJson($path, a81Input(['name' => '', 'travelers' => []]))->assertUnprocessable();
    $props = a81Props($this, $path);
    expect($props['state'])->toBe('editing')->and(session('booking_entry.'.$props['intent'])['people'])->toBe([]);
    $this->put($path, a81Input(['phone' => 'invalid phone']))->assertRedirect(parse_url($path, PHP_URL_PATH))->assertSessionHasErrors('name');
});

it('bounds drafts and rejects missing foreign intents and malformed traveler declarations', function () {
    $this->get('/booking/guest/'.Str::uuid())->assertNotFound();
    for ($i = 0; $i < 6; $i++) {
        $path = a81Start($this);
    }
    expect(session('booking_entry'))->toHaveCount(5);
    $this->putJson($path, a81Input(['travelers' => array_fill(0, 10, ['name' => 'New person'])]))->assertUnprocessable();
    $this->putJson($path, a81Input(['travelers' => 'not an array']))->assertUnprocessable();
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('booking_participants')->count())->toBe(0);
});
