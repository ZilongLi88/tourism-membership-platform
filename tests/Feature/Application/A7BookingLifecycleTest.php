<?php

use App\Enums\AuditActorKind;
use App\Http\Middleware\HandleInertiaRequests;
use App\Queries\Admin\BookingOperationsRead;
use App\Services\BookingService;
use App\Services\SettingsService;
use App\Services\TourService;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation;

function a73Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a73-test', new JsonObject((object) []), app(Clock::class));
}
function a73Create($test, int $count = 2): string
{
    $identity = new BookingIdentity($test->customer, 'Lifecycle Guest', null, 'Exact reviewed fixture');
    $participants = [];
    foreach (range(1, $count) as $i) {
        $participants[] = new BookingTraveler((string) Str::uuid(), $identity);
    }

    return app(BookingService::class)->create(a73Op($test), new BookingRequest((string) Str::uuid(), $test->departure, $identity, $participants))->booking_id;
}
function a73Detail($test, string $id): array
{
    return $test->get('/admin/bookings/'.$id)->assertOk()->viewData('page')['props'];
}
function a73Price(string $id): array
{
    return DB::table('booking_participants')->where('booking_id', $id)->orderBy('id')->get(['id', 'tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount', 'pricing_membership_status', 'vip_discount_rate_snapshot', 'vip_discount_setting_id', 'vip_discount_amount_snapshot', 'cash_amount', 'price_snapshot_at'])->all();
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-09T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator);
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Lifecycle Guest']);
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour('Lifecycle Coast'), extra: ['capacity' => 50, 'tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30']);
    app(SettingsService::class)->appendVipDiscountVersion(a73Op($this), '20', 'Fixture rate');
    $this->booking = a73Create($this);
});
afterEach(fn () => CarbonImmutable::setTestNow());
it('projects safe operational detail with immutable complete prices and factual payments', function () {
    $d = a73Detail($this, $this->booking);
    expect($d['booking']['status'])->toBe('Pending')->and($d['booking']['booker']['registered'])->toBeFalse()->and($d['booking']['captured_total'])->toBe('760.00')
        ->and($d['capacity']['reserved'])->toBe(2)->and($d['capacity']['available'])->toBe(48)->and($d['payment']['received'])->toBe('0.00');
    expect($d['participants']['items'][0]['price']['membership'])->toBe('Normal')->and($d['participants']['items'][0]['price']['boat'])->toBe('30.00');
    expect(json_encode([$d['booking'], $d['participants'], $d['payment']]))->not->toContain('password', 'evidence_reference', 'operation_intents', 'settlement_status');
});
it('confirms independently of payment with safe replay and unchanged historical prices', function () {
    $before = a73Price($this->booking);
    $key = a73Detail($this, $this->booking)['operations']['confirm'];
    $input = ['operation_key' => $key, 'reason' => 'Confirmed exact booking'];
    $this->post('/admin/bookings/'.$this->booking.'/confirm', $input)->assertRedirect();
    $this->post('/admin/bookings/'.$this->booking.'/confirm', $input)->assertRedirect();
    expect(DB::table('bookings')->value('status'))->toBe('Confirmed')->and(DB::table('payments')->count())->toBe(0)->and(a73Price($this->booking))->toEqual($before)
        ->and(DB::table('audit_logs')->where('action', 'booking.confirmed')->count())->toBe(1);
    $this->postJson('/admin/bookings/'.$this->booking.'/confirm', array_replace($input, ['reason' => 'Changed intent']))->assertStatus(409);
});
it('cancels whole Booking releasing seats without refund or pricing changes and replays once', function () {
    MemberPortalFoundation::payment($this->booking, $this->customer);
    $before = a73Price($this->booking);
    $key = a73Detail($this, $this->booking)['operations']['cancel'];
    $input = ['operation_key' => $key, 'reason' => 'Customer cancels'];
    $this->post('/admin/bookings/'.$this->booking.'/cancel', $input)->assertRedirect();
    $this->post('/admin/bookings/'.$this->booking.'/cancel', $input)->assertRedirect();
    $d = a73Detail($this, $this->booking);
    expect($d['booking']['status'])->toBe('Cancelled')->and($d['booking']['cancelled'])->toBe(2)->and($d['capacity']['reserved'])->toBe(0)->and($d['capacity']['available'])->toBe(50)
        ->and($d['payment']['received'])->toBe('75.25')->and($d['payment']['actual_refunded'])->toBe('0.00')->and(DB::table('refunds')->count())->toBe(0)->and(a73Price($this->booking))->toEqual($before)
        ->and(DB::table('audit_logs')->where('action', 'booking.cancelled')->count())->toBe(1);
});
it('cancels only selected Participant and never auto cancels the parent', function () {
    $d = a73Detail($this, $this->booking);
    $before = a73Price($this->booking);
    $p = $d['participants']['items'][0];
    $url = '/admin/bookings/'.$this->booking.'/participants/'.$p['id'].'/cancel';
    $input = ['operation_key' => $p['operation_key'], 'reason' => 'One traveler cancels'];
    $this->post($url, $input)->assertRedirect();
    $this->post($url, $input)->assertRedirect();
    $d = a73Detail($this, $this->booking);
    expect($d['booking']['status'])->toBe('Pending')->and($d['booking']['reserved'])->toBe(1)->and($d['capacity']['available'])->toBe(49)->and(a73Price($this->booking))->toEqual($before);
    $other = collect($d['participants']['items'])->firstWhere('status', 'Booked');
    $this->post('/admin/bookings/'.$this->booking.'/participants/'.$other['id'].'/cancel', ['operation_key' => $other['operation_key'], 'reason' => 'Second cancellation'])->assertRedirect();
    expect(a73Detail($this, $this->booking)['booking']['status'])->toBe('Pending')->and(DB::table('booking_participants')->where('travel_status', 'Booked')->count())->toBe(0);
});
it('scopes Participant routes and operation keys to exact parent targets', function () {
    $other = a73Create($this, 1);
    $d = a73Detail($this, $this->booking);
    $p = $d['participants']['items'][0];
    $this->postJson('/admin/bookings/'.$other.'/participants/'.$p['id'].'/cancel', ['operation_key' => $p['operation_key'], 'reason' => 'wrong parent'])->assertNotFound();
    $this->postJson('/admin/bookings/'.$other.'/cancel', ['operation_key' => $d['operations']['cancel'], 'reason' => 'wrong target'])->assertStatus(422);
    $this->postJson('/admin/bookings/'.$this->booking.'/cancel', ['operation_key' => $d['operations']['confirm'], 'reason' => 'wrong action'])->assertStatus(422);
});
it('shows Departure cascade impact without repricing or financial execution', function () {
    $before = a73Price($this->booking);
    app(TourService::class)->cancelDeparture(a73Op($this), $this->departure, 'Weather');
    $d = a73Detail($this, $this->booking);
    expect($d['booking']['status'])->toBe('Cancelled')->and($d['booking']['departure']['status'])->toBe('Cancelled')->and($d['booking']['reserved'])->toBe(0)
        ->and($d['operations']['confirm'])->toBeNull()->and($d['operations']['cancel'])->toBeNull()->and(a73Price($this->booking))->toEqual($before)->and(DB::table('refunds')->count())->toBe(0);
    $this->get('/admin/bookings?departure='.$this->departure)->assertOk();
});
it('refuses stale state and post-start actions safely', function () {
    $d = a73Detail($this, $this->booking);
    app(BookingService::class)->confirm(a73Op($this), $this->booking, 'Other operator confirmed');
    $this->postJson('/admin/bookings/'.$this->booking.'/confirm', ['operation_key' => $d['operations']['confirm'], 'reason' => 'Stale confirmation'])->assertStatus(409);
    CarbonImmutable::setTestNow('2036-01-01T00:00Z');
    $this->postJson('/admin/bookings/'.$this->booking.'/cancel', ['operation_key' => $d['operations']['cancel'], 'reason' => 'Too late'])->assertStatus(409);
});
it('paginates and filters with bounded aggregate reads', function () {
    foreach (range(1, 20) as $i) {
        a73Create($this, 1);
    }
    $data = $this->get('/admin/bookings')->assertOk()->viewData('page')['props']['records'];
    expect($data['items'])->toHaveCount(20)->and($data['pagination']['total'])->toBe(21);
    expect($this->get('/admin/bookings?page=2')->viewData('page')['props']['records']['items'])->toHaveCount(1);
    expect($this->get('/admin/bookings?status=Cancelled')->viewData('page')['props']['records']['items'])->toBe([]);
    expect($this->get('/admin/bookings?booking='.$this->booking)->viewData('page')['props']['records']['items'])->toHaveCount(1);
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(BookingOperationsRead::class)->page([], 1);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBe(2);
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(BookingOperationsRead::class)->detail($this->booking, a73Op($this)->actor, CarbonImmutable::now(), 1);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBeLessThanOrEqual(10);
});
it('refuses Customers wrong capabilities CSRF tampering and expired session intents', function () {
    $d = a73Detail($this, $this->booking);
    $input = ['operation_key' => $d['operations']['cancel'], 'reason' => 'No'];
    $this->postJson('/admin/bookings/'.$this->booking.'/cancel', $input + ['cash_amount' => '1'])->assertStatus(422);
    $this->actingAs(ApplicationFoundation::account());
    $this->get('/admin/bookings')->assertForbidden();
    $this->postJson('/admin/bookings/'.$this->booking.'/cancel', $input)->assertForbidden();
    $this->actingAs($this->operator);
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Guide']);
    $this->get('/admin/bookings/'.$this->booking)->assertForbidden();
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Admin']);
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->postJson('/admin/bookings/'.$this->booking.'/cancel', $input)->assertStatus(422);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/admin/bookings/'.$this->booking.'/cancel', $input)->assertStatus(419);
});
it('exposes no financial repricing movement or Customer Booking workflow', function () {
    foreach (['pay', 'refund', 'reprice', 'move', 'participants'] as $action) {
        $this->postJson('/admin/bookings/'.$this->booking.'/'.$action)->assertNotFound();
    }
    $this->postJson('/member/bookings')->assertNotFound();
    expect(DB::table('sun_transactions')->count())->toBe(0);
});

it('paginates Participants while retaining the full Booking totals', function () {
    $id = a73Create($this, 21);
    $d = a73Detail($this, $id);
    expect($d['participants']['items'])->toHaveCount(20)->and($d['participants']['pagination']['total'])->toBe(21)->and($d['booking']['captured_total'])->toBe('7980.00');
    expect($this->get('/admin/bookings/'.$id.'?page=2')->viewData('page')['props']['participants']['items'])->toHaveCount(1);
});
it('represents unknown legacy pricing provenance without current-policy reconstruction', function () {
    $id = MemberPortalFoundation::booking($this->customer);
    $d = a73Detail($this, $id);
    $price = $d['participants']['items'][0]['price'];
    expect($price['membership'])->toBeNull()->and($price['vip_rate'])->toBeNull()->and($price['boat'])->toBeNull()->and($price['net_tour_fee'])->toBeNull()->and($price['final'])->toBe('100.00');
});
it('filters exact Booker Departure Tour and Auckland date ranges without identity inference', function () {
    $tour = DB::table('departures')->where('id', $this->departure)->value('tour_id');
    foreach (['booker='.$this->customer, 'departure='.$this->departure, 'tour='.$tour, 'from=2027-01-10&to=2027-01-10'] as $filter) {
        expect($this->get('/admin/bookings?'.$filter)->viewData('page')['props']['records']['items'])->toHaveCount(1);
    }
    expect($this->get('/admin/bookings?from=2028-01-01')->viewData('page')['props']['records']['items'])->toBe([]);
});
it('returns stale Inertia refusals to the exact Booking without trusting another tab or Referer', function () {
    $d = a73Detail($this, $this->booking);
    app(BookingService::class)->cancelBooking(a73Op($this), $this->booking, 'Other action');
    $this->withHeader('X-Inertia-Version', app(HandleInertiaRequests::class)->version(request()));
    $this->withHeader('X-Inertia', 'true')->withHeader('Referer', 'https://evil.example/')->post('/admin/bookings/'.$this->booking.'/confirm', ['operation_key' => $d['operations']['confirm'], 'reason' => 'Stale'])
        ->assertRedirect('/admin/bookings/'.$this->booking)->assertSessionHasErrors('_form');
});
