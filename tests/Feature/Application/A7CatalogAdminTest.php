<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Queries\Admin\CatalogAdminRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation as Catalog;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\EnforcedFoundationCsrf;
use Tests\Support\MemberPortalFoundation as Portal;

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-08T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator);
});
afterEach(fn () => CarbonImmutable::setTestNow());
function a71Props($test, string $path): array
{
    return $test->get($path)->assertOk()->viewData('page')['props'];
}
function a71Tour($test): string
{
    $key = a71Props($test, '/admin/tours/create')['operation_key'];
    $test->post('/admin/tours', ['operation_key' => $key, 'title' => 'Coast', 'description' => 'Catalog content'])->assertRedirect();

    return DB::table('tours')->value('id');
}
function a71DraftInput($test, string $tour): array
{
    return ['operation_key' => a71Props($test, '/admin/tours/'.$tour.'/departures/create')['operation_key'],
        'starts_at' => '2035-01-10T09:00', 'ends_at' => '2035-01-10T18:00', 'capacity' => null,
        'tour_fee_amount' => '300.00', 'ticket_fee_amount' => '50.00', 'boat_ferry_amount' => '30.00'];
}
function a71Draft($test, string $tour): string
{
    $test->post('/admin/tours/'.$tour.'/departures', a71DraftInput($test, $tour))->assertRedirect();

    return DB::table('departures')->where('tour_id', $tour)->value('id');
}

it('creates and amends Tours with immutable request replay and audit', function () {
    $key = a71Props($this, '/admin/tours/create')['operation_key'];
    $data = ['operation_key' => $key, 'title' => 'Coast', 'description' => null];
    $this->post('/admin/tours', $data)->assertRedirect();
    $id = DB::table('tours')->value('id');
    $this->post('/admin/tours', $data)->assertRedirect('/admin/tours/'.$id);
    expect(DB::table('tours')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'tour.created')->count())->toBe(1);
    $this->postJson('/admin/tours', array_replace($data, ['title' => 'Different']))->assertStatus(409);
    $key = a71Props($this, '/admin/tours/'.$id.'/edit')['operation_key'];
    $this->patch('/admin/tours/'.$id, ['operation_key' => $key, 'title' => 'New title', 'description' => 'New text'])->assertRedirect();
    expect(a71Props($this, '/admin/tours/'.$id)['tour']['title'])->toBe('New title');
    expect(DB::table('audit_logs')->where('action', 'catalog.amended')->count())->toBe(1);
});
it('creates a nullable-capacity Draft with separate prices and Auckland instants', function () {
    $tour = a71Tour($this);
    $input = a71DraftInput($this, $tour);
    $this->post('/admin/tours/'.$tour.'/departures', $input)->assertRedirect();
    $id = DB::table('departures')->value('id');
    $this->post('/admin/tours/'.$tour.'/departures', $input)->assertRedirect('/admin/departures/'.$id);
    $d = a71Props($this, '/admin/departures/'.$id)['departure'];
    expect($d['status'])->toBe('Draft')->and($d['capacity'])->toBe(['total' => null, 'reserved' => 0, 'available' => null, 'review_required' => false, 'cancelled' => 0, 'travelled' => 0, 'no_show' => 0])
        ->and($d['catalog_prices'])->toBe(['tour_fee' => '300.00', 'ticket_fee' => '50.00', 'boat_ferry' => '30.00', 'currency' => 'NZD'])
        ->and($d['starts_at']['iso'])->toBe('2035-01-10T09:00:00+13:00');
    expect(DB::table('departures')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'departure.created')->count())->toBe(1);
    expect(a71Props($this, '/admin/departures')['records']['items'])->toHaveCount(1);
});
it('publishes only positive capacity and permits unset prices per existing contract', function () {
    $tour = a71Tour($this);
    $id = a71Draft($this, $tour);
    $key = a71Props($this, '/admin/departures/'.$id)['operations']['publish'];
    $this->postJson('/admin/departures/'.$id.'/publish', ['operation_key' => $key])->assertStatus(422);
    $edit = a71Props($this, '/admin/departures/'.$id.'/edit')['operation_key'];
    $this->patch('/admin/departures/'.$id, ['operation_key' => $edit, 'capacity' => 2, 'tour_fee_amount' => null, 'ticket_fee_amount' => null, 'boat_ferry_amount' => '0.00'])->assertRedirect();
    $this->post('/admin/departures/'.$id.'/publish', ['operation_key' => $key])->assertRedirect();
    $this->post('/admin/departures/'.$id.'/publish', ['operation_key' => $key])->assertRedirect();
    expect(DB::table('departures')->value('status'))->toBe('Published')->and(DB::table('audit_logs')->where('action', 'departure.published')->count())->toBe(1);
    expect(a71Props($this, '/admin/tours')['records']['items'][0]['published_count'])->toBe(1);
    $this->get('/tours')->assertOk();
});
it('counts reserved unpaid seats refuses capacity reduction and preserves snapshots on edits', function () {
    $customer = Customers::account();
    $booking = Portal::booking($customer->customer_id);
    $id = DB::table('bookings')->where('id', $booking)->value('departure_id');
    $snapshot = DB::table('booking_participants')->first();
    $before = a71Props($this, '/admin/departures/'.$id)['departure'];
    expect($before['capacity']['reserved'])->toBe(1)->and($before['capacity']['available'])->toBe($before['capacity']['total'] - 1);
    $key = a71Props($this, '/admin/departures/'.$id.'/edit')['operation_key'];
    $this->patchJson('/admin/departures/'.$id, ['operation_key' => $key, 'capacity' => 0])->assertStatus(422);
    $this->patch('/admin/departures/'.$id, ['operation_key' => $key, 'capacity' => 1, 'tour_fee_amount' => '400.00', 'ticket_fee_amount' => '60.00', 'boat_ferry_amount' => '40.00'])->assertRedirect();
    expect(DB::table('booking_participants')->first())->toEqual($snapshot);
    expect(a71Props($this, '/admin/departures/'.$id)['departure']['capacity']['available'])->toBe(0);
    $this->postJson('/admin/departures/'.$id.'/overbook', [])->assertNotFound();
});
it('cancels pre-start bookings releases seats and never posts financial effects', function () {
    $customer = Customers::account();
    $booking = Portal::booking($customer->customer_id);
    $id = DB::table('bookings')->where('id', $booking)->value('departure_id');
    $key = a71Props($this, '/admin/departures/'.$id)['operations']['cancel'];
    $input = ['operation_key' => $key, 'reason' => 'Weather safety'];
    $this->post('/admin/departures/'.$id.'/cancel', $input)->assertRedirect();
    $audits = DB::table('audit_logs')->count();
    $this->post('/admin/departures/'.$id.'/cancel', $input)->assertRedirect();
    expect(DB::table('bookings')->value('status'))->toBe('Cancelled')->and(DB::table('booking_participants')->value('travel_status'))->toBe('Cancelled')
        ->and(DB::table('audit_logs')->count())->toBe($audits);
    $d = a71Props($this, '/admin/departures/'.$id)['departure'];
    expect($d['capacity']['reserved'])->toBe(0)->and($d['can_amend'])->toBeFalse();
    foreach (['payments', 'refunds', 'sun_transactions'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    $this->get('/admin/departures/'.$id.'/edit')->assertStatus(409);
});
it('refuses negative and malformed money and invalid Auckland transport', function (string $field, mixed $value) {
    $tour = a71Tour($this);
    $data = a71DraftInput($this, $tour);
    $data[$field] = $value;
    $this->postJson('/admin/tours/'.$tour.'/departures', $data)->assertUnprocessable();
    expect(DB::table('departures')->count())->toBe(0);
})->with([['boat_ferry_amount', '-1.00'], ['ticket_fee_amount', 'NaN'], ['tour_fee_amount', 1.2], ['capacity', -1], ['starts_at', '2035-02-30T09:00'], ['starts_at', '2027-09-26T02:30'], ['starts_at', '2027-04-04T02:30']]);
it('rejects unsupported identity state date and price fields', function (string $field) {
    $tour = a71Tour($this);
    $id = a71Draft($this, $tour);
    $key = a71Props($this, '/admin/departures/'.$id.'/edit')['operation_key'];
    $this->patchJson('/admin/departures/'.$id, ['operation_key' => $key, 'capacity' => 4, $field => '2035-01-12'])->assertUnprocessable();
})->with(['tour_id', 'starts_at', 'ends_at', 'status', 'vip_discount_percentage', 'cash_amount']);
it('refuses Tour publication and archive fields and Customer booking routes', function () {
    $key = a71Props($this, '/admin/tours/create')['operation_key'];
    foreach (['published', 'archived', 'id'] as $field) {
        $this->postJson('/admin/tours', ['operation_key' => $key, 'title' => 'No', $field => true])->assertUnprocessable();
    }
    $this->get('/member/bookings/create')->assertNotFound(); // A7-2 now owns Admin creation; A8 remains absent.
    expect(DB::table('tours')->count())->toBe(0);
});
it('refuses wrong capability Customers and guests', function () {
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Guide']);
    $this->get('/admin/tours')->assertForbidden();
    $this->postJson('/admin/tours', [])->assertForbidden();
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->actingAs(Customers::account())->get('/admin/departures')->assertForbidden();
    $this->postJson('/admin/tours', [])->assertForbidden();
    auth()->logout();
    $this->get('/admin/tours')->assertRedirect('/admin/login');
});
it('binds keys to exact targets actions and session and refuses parent substitution', function () {
    $tour = a71Tour($this);
    $other = Catalog::tour('Other');
    $input = a71DraftInput($this, $tour);
    $this->postJson('/admin/tours/'.$other.'/departures', $input)->assertUnprocessable();
    $id = a71Draft($this, $tour);
    $otherId = Catalog::departure($other);
    $key = a71Props($this, '/admin/departures/'.$id)['operations']['cancel'];
    $this->postJson('/admin/departures/'.$otherId.'/cancel', ['operation_key' => $key, 'reason' => 'wrong target'])->assertUnprocessable();
    $this->postJson('/admin/departures/'.$id.'/publish', ['operation_key' => $key])->assertUnprocessable();
    $this->get('/admin/tours/'.$other.'/departures/'.$id)->assertNotFound();
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->postJson('/admin/departures/'.$id.'/cancel', ['operation_key' => $key, 'reason' => 'stale'])->assertUnprocessable();
});
it('rechecks pre-start restrictions at mutation time', function () {
    $tour = a71Tour($this);
    $id = a71Draft($this, $tour);
    $keys = a71Props($this, '/admin/departures/'.$id)['operations'];
    $edit = a71Props($this, '/admin/departures/'.$id.'/edit')['operation_key'];
    CarbonImmutable::setTestNow('2035-01-10T00:00:00Z');
    $this->postJson('/admin/departures/'.$id.'/publish', ['operation_key' => $keys['publish']])->assertStatus(409);
    $this->postJson('/admin/departures/'.$id.'/cancel', ['operation_key' => $keys['cancel'], 'reason' => 'Too late'])->assertStatus(409);
    $this->patchJson('/admin/departures/'.$id, ['operation_key' => $edit, 'capacity' => 10])->assertStatus(409);
});
it('paginates explicit DTOs with bounded aggregate queries independent of row count', function () {
    for ($i = 0; $i < 22; $i++) {
        Catalog::departure(Catalog::tour('Tour '.sprintf('%02d', $i)));
    }
    $read = app(CatalogAdminRead::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $tours = $read->tours(1, CarbonImmutable::now());
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2)->and($tours['items'])->toHaveCount(20)->and($tours['pagination']['total'])->toBe(22);
    DB::flushQueryLog();
    $departures = $read->departures(null, 1, CarbonImmutable::now());
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2)->and($departures['items'])->toHaveCount(20);
    DB::disableQueryLog();
    expect(array_keys($tours['items'][0]))->toBe(['id', 'title', 'departure_count', 'published_count', 'upcoming_count', 'next_at']);
    expect(array_keys($departures['items'][0]))->toBe(['id', 'tour', 'status', 'starts_at', 'ends_at', 'start_date', 'end_date', 'capacity', 'catalog_prices', 'created_at', 'updated_at', 'can_amend', 'can_publish', 'can_cancel']);
    expect(a71Props($this, '/admin/tours?page=2')['records']['items'])->toHaveCount(2);
});

it('requires CSRF and has no GET lifecycle mutations', function () {
    $tour = a71Tour($this);
    $id = a71Draft($this, $tour);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    foreach (['/admin/tours', '/admin/tours/'.$tour.'/departures', '/admin/departures/'.$id.'/publish', '/admin/departures/'.$id.'/cancel'] as $path) {
        $this->post($path, [])->assertStatus(419);
    }
    $this->patch('/admin/departures/'.$id, [])->assertStatus(419);
    $this->patch('/admin/tours/'.$tour, [])->assertStatus(419);
    $this->get('/admin/departures/'.$id.'/publish')->assertStatus(405);
    $this->get('/admin/departures/'.$id.'/cancel')->assertStatus(405);
});
it('refuses empty amendments and lowering positive capacity below reservations', function () {
    $customer = Customers::account();
    $booking = Portal::booking($customer->customer_id);
    $id = DB::table('bookings')->where('id', $booking)->value('departure_id');
    $p = (array) DB::table('booking_participants')->first();
    $p['id'] = (string) Str::uuid();
    DB::table('booking_participants')->insert($p);
    $key = a71Props($this, '/admin/departures/'.$id.'/edit')['operation_key'];
    $this->patchJson('/admin/departures/'.$id, ['operation_key' => $key])->assertUnprocessable();
    $this->patchJson('/admin/departures/'.$id, ['operation_key' => $key, 'capacity' => 1])->assertStatus(409);
    expect(a71Props($this, '/admin/departures/'.$id)['departure']['capacity']['reserved'])->toBe(2);
});

it('returns Inertia lifecycle refusals to the authorized page without trusting Referer', function () {
    $tour = a71Tour($this);
    $id = a71Draft($this, $tour);
    $this->withHeader('X-Inertia-Version', app(HandleInertiaRequests::class)->version(request()));
    $page = $this->withHeader('X-Inertia', 'true')->get('/admin/departures/'.$id)->assertOk();
    $key = $page->json('props.operations.publish');
    $this->withHeader('Referer', 'https://evil.example/')->post('/admin/departures/'.$id.'/publish', ['operation_key' => $key])
        ->assertRedirect('/admin/departures/'.$id)->assertSessionHasErrors('_form');
});
it('shows over-capacity legacy evidence for review and no availability on historical departures', function () {
    $customer = Customers::account();
    $booking = Portal::booking($customer->customer_id);
    $id = DB::table('bookings')->where('id', $booking)->value('departure_id');
    // An owner-loaded legacy discrepancy must be visible; this is not an Admin mutation.
    DB::connection('pgsql')->table('departures')->where('id', $id)->update(['capacity' => 0, 'status' => 'Draft']);
    $d = a71Props($this, '/admin/departures/'.$id)['departure'];
    expect($d['capacity']['available'])->toBe(-1)->and($d['capacity']['review_required'])->toBeTrue();
    CarbonImmutable::setTestNow('2036-01-01T00:00:00Z');
    expect(a71Props($this, '/admin/departures/'.$id)['departure']['capacity']['available'])->toBeNull();
});
