<?php

use App\Enums\AuditActorKind;
use App\Http\Middleware\HandleInertiaRequests;
use App\Queries\Admin\BookingCreateRead;
use App\Services\CustomerService;
use App\Services\SettingsService;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation as Catalog;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\EnforcedFoundationCsrf;

function a72Op($test): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $test->operator->operator_id), 'a72-test', new JsonObject((object) []), app(Clock::class));
}
function a72Form($test): array
{
    $response = $test->get('/admin/bookings/create')->assertRedirect();

    return $test->get($response->headers->get('Location'))->assertOk()->viewData('page')['props'];
}
function a72PreviewInput($test, bool $guest = false): array
{
    $props = a72Form($test);
    $id = $props['intent'];
    $d = $test->getJson('/admin/bookings/options?intent='.$id.'&kind=departures')->assertOk()->json('items.0.selection');
    $person = $guest ? ['name' => 'Reviewed new Guest', 'phone' => null, 'evidence' => 'Exact new identity reviewed', 'traveler' => true] : [
        'selection' => $test->getJson('/admin/bookings/options?intent='.$id.'&kind=customers&name=Exact%20Customer')->assertOk()->json('items.0.selection'), 'traveler' => true];

    return ['intent' => $id, 'operation_key' => $props['operation_key'], 'departure' => $d, 'people' => [$person]];
}
function a72Review($test, array $input): array
{
    $test->post('/admin/bookings/preview', $input)->assertRedirect('/admin/bookings/create/'.$input['intent']);
    $preview = $test->get('/admin/bookings/create/'.$input['intent'])->assertOk()->viewData('page')['props']['preview'];

    return ['intent' => $input['intent'], 'operation_key' => $input['operation_key'], 'reviewed_pricing_fingerprint' => $preview['fingerprint']];
}
function a72Vip($test): void
{
    for ($i = 1; $i <= 12; $i++) {
        DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $test->customer, 'travel_date' => '2026-09-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'source_type' => 'manual_verified_history', 'source_reference' => 'a72-'.$i, 'source_key' => 'a72-'.$i, 'verified_by' => $test->operator->operator_id, 'verified_at' => '2026-09-20T00:00Z', 'evidence_note' => 'Verified fixture', 'validity_status' => 'Valid']);
    }
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-08T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator);
    $this->customer = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $this->customer, 'display_name' => 'Exact Customer']);
    $this->departure = Catalog::departure(Catalog::tour(), extra: ['tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30', 'capacity' => 2]);
    app(SettingsService::class)->appendVipDiscountVersion(a72Op($this), '20', 'Approved test rate');
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('previews and creates an exact Guest with complete Normal provenance and durable replay', function () {
    $input = a72PreviewInput($this);
    $final = a72Review($this, $input);
    expect(DB::table('bookings')->count())->toBe(0);
    $this->post('/admin/bookings', $final)->assertRedirect();
    $p = DB::table('booking_participants')->first();
    expect($p->customer_id)->toBe($this->customer)->and($p->tour_fee_amount)->toBe('300.00')->and($p->ticket_fee_amount)->toBe('50.00')->and($p->boat_ferry_amount)->toBe('30.00')
        ->and($p->pricing_membership_status)->toBe('Normal')->and($p->vip_discount_rate_snapshot)->toBe('0.000000')->and($p->vip_discount_amount_snapshot)->toBe('0.00')->and($p->cash_amount)->toBe('380.00');
    DB::table('departures')->where('id', $this->departure)->update(['tour_fee_amount' => '400', 'ticket_fee_amount' => '55', 'boat_ferry_amount' => '35']);
    CarbonImmutable::setTestNow('2026-10-09T00:00:00Z');
    app(SettingsService::class)->appendVipDiscountVersion(a72Op($this), '15', 'New rate');
    a72Vip($this);
    $this->post('/admin/bookings', $final)->assertRedirect();
    expect(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1)->and(DB::table('booking_participants')->first())->toEqual($p);
    expect(DB::table('payments')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
});
it('uses authoritative VIP and discounts only Tour Fee', function () {
    a72Vip($this);
    $input = a72PreviewInput($this);
    $final = a72Review($this, $input);
    $props = $this->get('/admin/bookings/create/'.$input['intent'])->viewData('page')['props'];
    expect($props['preview']['participants'][0]['net_tour_fee'])->toBe('240.00')->and($props['preview']['total'])->toBe('320.00');
    $this->post('/admin/bookings', $final)->assertRedirect();
    $p = DB::table('booking_participants')->first();
    expect($p->pricing_membership_status)->toBe('VIP')->and($p->vip_discount_rate_snapshot)->toBe('20.000000')->and($p->vip_discount_amount_snapshot)->toBe('60.00')->and($p->cash_amount)->toBe('320.00')->and($p->vip_discount_setting_id)->not->toBeNull();
});
it('atomically creates reviewed new Guest without registration DOB verification or account', function () {
    $input = a72PreviewInput($this, true);
    $count = DB::table('customers')->count();
    $final = a72Review($this, $input);
    expect(DB::table('customers')->count())->toBe($count);
    $this->post('/admin/bookings', $final)->assertRedirect();
    $p = DB::table('booking_participants')->first();
    $c = DB::table('customers')->where('id', $p->customer_id)->first();
    expect($c->display_name)->toBe('Reviewed new Guest')->and($c->registered_at)->toBeNull()->and($c->date_of_birth)->toBeNull()->and($c->phone_verified_at)->toBeNull()->and(DB::table('auth_accounts')->where('customer_id', $c->id)->exists())->toBeFalse();
});
it('refuses stale component previews without any booking or capacity consumption', function (string $field) {
    $input = a72PreviewInput($this, true);
    $final = a72Review($this, $input);
    $count = DB::table('customers')->count();
    DB::table('departures')->where('id', $this->departure)->update([$field => '100.00']);
    $this->postJson('/admin/bookings', $final)->assertStatus(409)->assertJsonPath('error.code', 'pricing_review_changed');
    expect(DB::table('bookings')->count())->toBe(0)->and(DB::table('booking_participants')->count())->toBe(0)->and(DB::table('customers')->count())->toBe($count);
    expect($this->get('/admin/bookings/create/'.$input['intent'])->viewData('page')['props']['preview'])->toBeNull();
    $this->post('/admin/bookings', a72Review($this, $input))->assertRedirect();
})->with(['tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount']);
it('requires fresh review after membership or global version changes', function (string $change) {
    $input = a72PreviewInput($this);
    $final = a72Review($this, $input);
    if ($change === 'membership') {
        a72Vip($this);
    } else {
        CarbonImmutable::setTestNow('2026-10-09T00:00:00Z');
        app(SettingsService::class)->appendVipDiscountVersion(a72Op($this), '15', 'Changed rate');
    }
    $this->postJson('/admin/bookings', $final)->assertStatus(409);
    expect(DB::table('bookings')->count())->toBe(0);
})->with(['membership', 'setting']);
it('refuses substituted selections and client pricing authority', function () {
    $input = a72PreviewInput($this);
    $bad = $input;
    $bad['people'][0]['selection'] = $this->customer;
    $this->postJson('/admin/bookings/preview', $bad)->assertStatus(422);
    $final = a72Review($this, $input);
    $this->postJson('/admin/bookings', $final + ['cash_amount' => '1.00'])->assertStatus(422);
    $final['reviewed_pricing_fingerprint'] = 'pricing-review-v1:'.str_repeat('a', 64);
    $this->postJson('/admin/bookings', $final)->assertStatus(409);
    expect(DB::table('bookings')->count())->toBe(0);
});
it('refuses a Departure that becomes ineligible after selection', function (string $state) {
    $input = a72PreviewInput($this);
    DB::table('departures')->where('id', $this->departure)->update(['status' => $state]);
    $this->postJson('/admin/bookings/preview', $input)->assertStatus(409);
    expect(DB::table('bookings')->count())->toBe(0);
})->with(['Draft', 'Cancelled']);
it('refuses lost capacity atomically and does not reserve on preview', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 1]);
    $first = a72Review($this, a72PreviewInput($this));
    $second = a72Review($this, a72PreviewInput($this));
    $this->post('/admin/bookings', $first)->assertRedirect();
    $this->postJson('/admin/bookings', $second)->assertStatus(409);
    expect(DB::table('bookings')->count())->toBe(1)->and(DB::table('booking_participants')->count())->toBe(1);
});
it('keeps lookup exact bounded and free of credentials', function () {
    $p = a72Form($this);
    $url = '/admin/bookings/options?intent='.$p['intent'].'&kind=customers';
    $this->getJson($url.'&name=Exact')->assertOk()->assertJsonCount(0, 'items');
    $data = $this->getJson($url)->assertOk()->json();
    expect($data['items'])->toHaveCount(1)->and(array_keys($data['items'][0]))->toBe(['name', 'phone', 'date_of_birth', 'registered', 'status', 'selection']);
});
it('selects the exact DOB among same-name Customers through opaque tokens and authoritative submission', function () {
    $first = (string) Str::uuid();
    $selected = (string) Str::uuid();
    foreach ([[$first, '1950-06-15'], [$selected, '1960-08-13']] as [$id, $dob]) {
        DB::table('customers')->insert(['id' => $id, 'display_name' => 'Same Name Customer', 'date_of_birth' => $dob]);
    }
    $props = a72Form($this);
    $url = '/admin/bookings/options?intent='.$props['intent'].'&kind=customers&name=Same%20Name%20Customer';
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'items');
    $this->getJson($url.'&date_of_birth=1950-06-15')->assertOk()->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.date_of_birth', '1950-06-15');
    $row = $this->getJson($url.'&date_of_birth=1960-08-13')->assertOk()->assertJsonCount(1, 'items')->json('items.0');
    expect($row['date_of_birth'])->toBe('1960-08-13')->and($row)->not->toHaveKey('id')
        ->and($row['selection'])->not->toBe($selected)->not->toBe($first);
    $departure = $this->getJson('/admin/bookings/options?intent='.$props['intent'].'&kind=departures')->assertOk()->json('items.0.selection');
    $input = ['intent' => $props['intent'], 'operation_key' => $props['operation_key'], 'departure' => $departure,
        'people' => [['selection' => $row['selection'], 'traveler' => true]]];
    // A different session must not gain authority from copied intent/operation/selection tokens.
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->postJson('/admin/bookings/preview', $input)->assertStatus(422);
    expect(DB::table('bookings')->count())->toBe(0);
    // Obtain fresh session-bound selections rather than restoring copied authority.
    $props = a72Form($this);
    $url = '/admin/bookings/options?intent='.$props['intent'].'&kind=customers&name=Same%20Name%20Customer&date_of_birth=1960-08-13';
    $row = $this->getJson($url)->assertOk()->assertJsonCount(1, 'items')->json('items.0');
    $departure = $this->getJson('/admin/bookings/options?intent='.$props['intent'].'&kind=departures')->assertOk()->json('items.0.selection');
    $input = ['intent' => $props['intent'], 'operation_key' => $props['operation_key'], 'departure' => $departure,
        'people' => [['selection' => $row['selection'], 'traveler' => true]]];
    $final = a72Review($this, $input);
    $this->post('/admin/bookings', $final)->assertRedirect();
    $participant = DB::table('booking_participants')->sole();
    expect($participant->customer_id)->toBe($selected)->and($participant->cash_amount)->toBe('380.00')
        ->and($participant->pricing_membership_status)->toBe('Normal')
        ->and(DB::table('booking_participants')->where('customer_id', $first)->exists())->toBeFalse();
});
it('refuses Customer and unauthorized Operator portal access', function () {
    $this->actingAs(ApplicationFoundation::account());
    $this->get('/admin/bookings/create')->assertForbidden();
    $this->actingAs($this->operator);
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'ReadOnly']);
    $this->get('/admin/bookings/create')->assertForbidden();
});

it('creates for a registered Customer with a separate Booker and repeated exact traveler', function () {
    $account = CustomerLoginFoundation::account(['display_name' => 'Registered Traveler']);
    $input = a72PreviewInput($this);
    $input['people'][0]['traveler'] = false;
    $selection = $this->getJson('/admin/bookings/options?intent='.$input['intent'].'&kind=customers&name=Registered%20Traveler')->assertOk()->json('items.0.selection');
    $input['people'][] = ['selection' => $selection, 'traveler' => true];
    $input['people'][] = ['selection' => $selection, 'traveler' => true];
    $this->post('/admin/bookings', a72Review($this, $input))->assertRedirect();
    expect(DB::table('bookings')->value('booker_customer_id'))->toBe($this->customer)->and(DB::table('booking_participants')->where('customer_id', $account->customer_id)->count())->toBe(2);
});
it('keeps option queries bounded with pagination rather than per-row reads', function () {
    foreach (range(1, 23) as $i) {
        DB::table('customers')->insert(['id' => (string) Str::uuid(), 'display_name' => 'Page '.$i]);
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    $data = app(BookingCreateRead::class)->customers([], 2);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($data['items'])->toHaveCount(10)->and($data['last_page'])->toBe(3)->and($count)->toBe(2);
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(BookingCreateRead::class)->departures(1, CarbonImmutable::now());
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBe(2);
});
it('refuses another form selection and another form operation key', function () {
    $first = a72PreviewInput($this);
    $second = a72PreviewInput($this);
    $second['departure'] = $first['departure'];
    $this->postJson('/admin/bookings/preview', $second)->assertStatus(422);
    $first['operation_key'] = $second['operation_key'];
    $this->postJson('/admin/bookings/preview', $first)->assertStatus(422);
});
it('rejects stale identity evidence and leaves no new rows', function () {
    config(['authentication-proofs.key' => str_repeat('k', 32), 'authentication-proofs.key_id' => 'test-v1']);
    $input = a72PreviewInput($this);
    $account = CustomerLoginFoundation::account(['display_name' => 'Changing Customer']);
    $input['people'][0]['selection'] = $this->getJson('/admin/bookings/options?intent='.$input['intent'].'&kind=customers&name=Changing%20Customer')->assertOk()->json('items.0.selection');
    $op = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::System, initiatingCustomerId: $account->customer_id, initiatingAccountId: $account->id), 'a72-identity-test', new JsonObject((object) []), app(Clock::class));
    app(CustomerService::class)->updateProfile($op, $account->customer_id, ['name' => 'Changed identity'], ' exact-password ');
    $this->postJson('/admin/bookings/preview', $input)->assertStatus(409);
    expect(DB::table('bookings')->count())->toBe(0);
});
it('does not trim significant identity whitespace during Guest creation', function () {
    $input = a72PreviewInput($this, true);
    $input['people'][0]['name'] = "\tExact Guest\t";
    $this->post('/admin/bookings', a72Review($this, $input))->assertRedirect();
    expect(DB::table('booking_participants')->value('participant_identity_snapshot'))->toBe("\tExact Guest\t");
});
it('fails safely when commercial inputs are incomplete', function () {
    $input = a72PreviewInput($this);
    DB::table('departures')->where('id', $this->departure)->update(['boat_ferry_amount' => null]);
    $this->postJson('/admin/bookings/preview', $input)->assertStatus(409);
    expect(DB::table('bookings')->count())->toBe(0);
});
it('does not expose later booking or financial mutations', function () {
    foreach (['/admin/bookings/'.Str::uuid().'/reprice', '/admin/bookings/'.Str::uuid().'/move', '/member/bookings', '/admin/bookings/'.Str::uuid().'/pay'] as $url) {
        $this->postJson($url)->assertNotFound();
    }
});

it('returns stale Inertia reviews to the same safe intent path', function () {
    $input = a72PreviewInput($this);
    $final = a72Review($this, $input);
    DB::table('departures')->where('id', $this->departure)->update(['tour_fee_amount' => '310']);
    $this->withHeader('X-Inertia-Version', app(HandleInertiaRequests::class)->version(request()));
    $this->withHeader('X-Inertia', 'true')->get('/admin/bookings/create/'.$input['intent'])->assertOk();
    $this->withHeader('Referer', 'https://evil.example/')->post('/admin/bookings', $final)->assertRedirect('/admin/bookings/create/'.$input['intent'])->assertSessionHasErrors('_form');
});
it('requires CSRF for preview and create and rechecks session binding', function () {
    $input = a72PreviewInput($this);
    $final = a72Review($this, $input);
    $this->flushSession();
    $this->withCookie(config('session.cookie'), str_repeat('b', 40));
    $this->postJson('/admin/bookings', $final)->assertStatus(422);
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post('/admin/bookings/preview', $input)->assertStatus(419);
    $this->post('/admin/bookings', $final)->assertStatus(419);
});

it('integrates Admin VIP setting updates with fresh quotes and immutable completed bookings', function () {
    a72Vip($this);
    $update = function (string $value): void {
        $props = $this->get('/admin/settings')->assertOk()->viewData('page')['props'];
        $this->post('/admin/settings/vip-discount', ['operation_key' => $props['vip']['operation_key'],
            'mode' => 'update', 'value' => $value, 'reason' => 'Approved pricing update', 'confirmed' => true])->assertRedirect('/admin/settings');
    };
    CarbonImmutable::setTestNow('2026-10-08T00:00:01Z');
    $update('10');
    $input = a72PreviewInput($this);
    $final = a72Review($this, $input);
    expect($this->get('/admin/bookings/create/'.$input['intent'])->viewData('page')['props']['preview']['total'])->toBe('350.00');
    $this->post('/admin/bookings', $final)->assertRedirect();
    $original = DB::table('booking_participants')->first();
    $pending = a72PreviewInput($this);
    $stale = a72Review($this, $pending);
    CarbonImmutable::setTestNow('2026-10-08T00:00:02Z');
    $update('15');
    $this->postJson('/admin/bookings', $stale)->assertStatus(409)->assertJsonPath('error.code', 'pricing_review_changed');
    a72Review($this, $pending);
    expect($this->get('/admin/bookings/create/'.$pending['intent'])->viewData('page')['props']['preview']['total'])->toBe('335.00');
    $this->post('/admin/bookings', $final)->assertRedirect();
    expect(DB::table('booking_participants')->first())->toEqual($original)
        ->and($original->ticket_fee_amount)->toBe('50.00')->and($original->boat_ferry_amount)->toBe('30.00')
        ->and(DB::table('bookings')->count())->toBe(1);
});
