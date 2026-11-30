<?php

use App\Enums\AuditActorKind;
use App\Queries\Member\MemberPortalRead;
use App\Queries\Member\TripsRead;
use App\Support\Services\ActorContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\MemberPortalFoundation as Portal;

uses()->group('a5-2');
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated test database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-03T00:00:00Z');
    $this->withoutVite();
    $this->account = Customers::account();
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('requires Customer session on every Member read', function (string $path) {
    $this->get($path)->assertRedirect('/login');
    $this->actingAs(ApplicationFoundation::account('operator'))->get($path)->assertForbidden()->assertDontSee('dashboard');
})->with(['/member', '/member/trips', '/member/membership', '/member/suns', '/member/trips/00000000-0000-4000-8000-000000000000']);

it('shows only own authoritative dashboard summaries even with spoofed Customer input', function () {
    $other = Customers::account();
    Portal::suns($this->account->customer_id, 7);
    Portal::suns($other->customer_id, 900);
    $booking = Portal::booking($this->account->customer_id);
    Portal::booking($other->customer_id);
    $this->actingAs($this->account)->get('/member?customer_id='.$other->customer_id)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Member/home')->where('dashboard.suns.balance', '7')
            ->where('dashboard.membership.effective_level', 'Normal')->where('dashboard.upcoming_trip_count', 1)
            ->where('dashboard.next_trip.id', $booking)->where('dashboard.unread_notification_count', 0)->missing('customer')->missing('operation_key'));
});

it('groups own upcoming completed and cancelled records without dropping Guest-origin history', function () {
    $upcoming = Portal::booking($this->account->customer_id);
    $past = Portal::booking($this->account->customer_id, status: 'Completed', at: '2020-01-01T09:00:00+13:00');
    $cancelled = Portal::booking($this->account->customer_id, status: 'Cancelled');
    foreach (['upcoming' => $upcoming, 'past' => $past, 'cancelled' => $cancelled] as $group => $id) {
        $this->actingAs($this->account)->get('/member/trips?group='.$group)->assertOk()->assertInertia(fn (Assert $p) => $p->has('trips.items', 1)->where('trips.items.0.id', $id));
    }
});

it('hides other bookings before detail lookup and ignores request owner substitutions', function () {
    $other = Customers::account();
    $foreign = Portal::booking($other->customer_id);
    $this->actingAs($this->account)->get('/member/trips?customer_id='.$other->customer_id)->assertInertia(fn (Assert $p) => $p->has('trips.items', 0));
    $this->get('/member/trips/'.$foreign.'?customer_id='.$other->customer_id)->assertNotFound()->assertDontSee('Private traveler');
    $this->get('/member/trips/'.Str::uuid())->assertNotFound();
});

it('shows safe Booker totals but no other traveler private snapshots', function () {
    $other = Customers::account();
    $booking = Portal::booking($this->account->customer_id, $other->customer_id);
    Portal::payment($booking, $this->account->customer_id);
    $this->actingAs($this->account)->get('/member/trips/'.$booking)->assertInertia(fn (Assert $p) => $p->where('trip.payments', ['currency' => 'NZD', 'received' => '75.25', 'actual_refunded' => '0.00'])
        ->where('trip.participant_count', 1)->has('trip.own_participants', 0)->has('trip.own_saved_prices', 0)
        ->missing('trip.booker_customer_id')->missing('trip.payments.reserved'))->assertDontSee('Private traveler name')->assertDontSee($other->customer_id);
});

it('allows own participant detail without exposing the Bookers payment totals', function () {
    $other = Customers::account();
    $booking = Portal::booking($other->customer_id, $this->account->customer_id);
    Portal::payment($booking, $other->customer_id);
    $this->actingAs($this->account)->get('/member/trips/'.$booking)->assertInertia(fn (Assert $p) => $p->where('trip.payments', null)
        ->where('trip.participant_count', null)->where('trip.is_booker', false)->where('trip.is_participant', true)
        ->where('trip.own_saved_prices.0.cash', '100.00')->where('trip.starts_at.label', '2035年1月10日 09:00 NZDT'))->assertDontSee('75.25');
});

it('uses rolling qualification and manual precedence without membership writes', function (int $days, bool $manual, string $level) {
    Portal::travelDays($this->account->customer_id, $days);
    if ($manual) {
        Portal::grant($this->account->customer_id);
    }
    $before = DB::table('membership_history')->count();
    $this->actingAs($this->account)->get('/member/membership')->assertOk()->assertInertia(fn (Assert $p) => $p->where('membership.effective_level', $level)
        ->where('membership.qualifying_days', $days)->where('membership.qualification_source', $manual ? 'manual_grant' : 'rolling')
        ->where('membership.member_status', 'Inactive')->missing('membership.grant_id'));
    expect(DB::table('membership_history')->count())->toBe($before);
})->with([[11, false, 'Normal'], [12, false, 'VIP'], [1, true, 'VIP'], [12, true, 'VIP']]);

it('respects exclusive manual expiry and keeps overlapping evidence review-only', function () {
    Portal::grant($this->account->customer_id, '2026-10-03T00:00:00+13:00');
    $this->actingAs($this->account)->get('/member/membership')->assertInertia(fn (Assert $p) => $p->where('membership.effective_level', 'Normal'));
    Portal::grant($this->account->customer_id);
    Portal::grant($this->account->customer_id);
    $this->getJson('/member/membership')->assertStatus(409)->assertDontSee('Private grant rationale');
});

it('shows exact own Suns balance independent of the visible history page and hides provenance', function () {
    Portal::suns($this->account->customer_id, 10);
    Portal::suns($this->account->customer_id, -3);
    Portal::suns(Customers::account()->customer_id, 999);
    $this->actingAs($this->account)->get('/member/suns?per_page=1')->assertInertia(fn (Assert $p) => $p->where('suns.balance', '7')
        ->has('suns.items', 1)->where('suns.pagination.total', 2)->missing('suns.items.0.customer_id')->missing('suns.items.0.source_key')->missing('suns.items.0.reason'))
        ->assertDontSee('Private historical evidence');
    $this->post('/member/suns')->assertStatus(405);
});

it('paginates own trips without duplicates and holds query count constant', function () {
    Portal::booking($this->account->customer_id);
    $run = function (int $size) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = app(TripsRead::class)->page($this->account->customer_id, 'upcoming', '2026-10-03', $size, 1);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($queries as $q) {
            expect(strtolower(ltrim($q['query'])))->toStartWith('select');
        }

        return [count($queries), $data];
    };
    [$one] = $run(1);
    for ($i = 0; $i < 6; $i++) {
        Portal::booking($this->account->customer_id);
    }
    [$many, $data] = $run(20);
    expect($many)->toBe($one)->toBeLessThanOrEqual(3);
    expect($data['pagination']['total'])->toBe(7);
    $this->actingAs($this->account)->get('/member/trips?per_page=2')->assertInertia(fn (Assert $p) => $p->has('trips.items', 2)->where('trips.pagination.total', 7));
    $this->getJson('/member/trips?per_page=51')->assertUnprocessable();
});

it('renders empty states without exposing raw histories or issuing operation keys', function () {
    $this->actingAs($this->account)->get('/member')->assertInertia(fn (Assert $p) => $p->where('dashboard.next_trip', null)->where('dashboard.suns.balance', '0')->missing('operation_key'));
    $this->get('/member/trips')->assertInertia(fn (Assert $p) => $p->has('trips.items', 0));
    $this->get('/member/suns')->assertInertia(fn (Assert $p) => $p->has('suns.items', 0));
});

it('places a participant-only cancelled place in cancelled history without hiding the Booker record', function () {
    $booker = Customers::account();
    $booking = Portal::booking($booker->customer_id, $this->account->customer_id);
    DB::table('booking_participants')->where('booking_id', $booking)->update(['travel_status' => 'Cancelled']);
    $this->actingAs($this->account)->get('/member/trips')->assertInertia(fn (Assert $p) => $p->has('trips.items', 0));
    $this->get('/member/trips?group=cancelled')->assertInertia(fn (Assert $p) => $p->where('trips.items.0.id', $booking));
    session()->flush(); // A separate authenticated browser session for the Booker assertion.
    $this->actingAs($booker)->get('/member/trips')->assertInertia(fn (Assert $p) => $p->where('trips.items.0.id', $booking));
});

it('bounds dashboard reads while preserving unread recipient and processing independence', function () {
    $other = Customers::account();
    foreach ([$this->account->customer_id, $other->customer_id] as $customer) {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert(['id' => $id, 'source_type' => 'Customer', 'source_id' => $customer,
            'source_key' => 'Customer:'.$customer.':'.$id, 'recipient_customer_id' => $customer, 'notification_type' => 'activity.created',
            'payload' => '{"channel":"in_app"}', 'created_at' => now(), 'delivery_status' => 'Failed', 'attempt_count' => 1, 'last_error' => 'Private processing detail']);
    }
    Portal::booking($this->account->customer_id);
    $this->actingAs($this->account);
    $run = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $actor = new ActorContext(AuditActorKind::System,
            initiatingCustomerId: $this->account->customer_id, initiatingAccountId: $this->account->id);
        $data = app(MemberPortalRead::class)->dashboard($this->account->customer_id, $actor, CarbonImmutable::now())->toArray();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($log as $q) {
            expect(strtolower(ltrim($q['query'])))->toStartWith('select');
        }

        return [count($log), $data];
    };
    [$first] = $run();
    for ($i = 0; $i < 5; $i++) {
        Portal::booking($this->account->customer_id);
        Portal::suns($this->account->customer_id, 1);
    }
    [$count, $data] = $run();
    expect($count)->toBe($first)->toBeLessThanOrEqual(12);
    expect($data['unread_notification_count'])->toBe(1);
    expect($data['upcoming_trip_count'])->toBe(6);
    expect($data['suns']['balance'])->toBe('5');
    expect(array_keys($data))->toBe(['membership', 'suns', 'upcoming_trip_count', 'next_trip', 'unread_notification_count']);
});
