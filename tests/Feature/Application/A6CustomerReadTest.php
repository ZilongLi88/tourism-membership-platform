<?php

use App\Data\Admin\AdminHistoryItem;
use App\Enums\AuditActorKind;
use App\Queries\Admin\CustomerHistoryRead;
use App\Queries\Admin\CustomersRead;
use App\Services\MembershipService;
use App\Services\ReferralService;
use App\Support\Financial\FinancialContext;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation as Customers;
use Tests\Support\MemberPortalFoundation as Portal;

uses()->group('a6-1');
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
    $this->operator = ApplicationFoundation::account('operator');
    $this->customer = Customers::account();
    $this->base = '/admin/customers/'.$this->customer->customer_id;
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('requires Admin capability rather than a broad Operator portal bypass', function () {
    $this->get('/admin/customers')->assertRedirect('/admin/login');
    $this->actingAs($this->customer)->get('/admin/customers')->assertForbidden();
    $this->flushSession();
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Guide']);
    $this->actingAs($this->operator)->get('/admin/customers')->assertForbidden();
    $this->get($this->base)->assertForbidden();
    $this->get($this->base.'/suns')->assertForbidden();
});

it('lists explicit Customer state and authoritative membership without secrets', function () {
    Portal::grant($this->customer->customer_id);
    $guest = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $guest, 'display_name' => 'Legacy Guest']);
    $this->actingAs($this->operator)->get('/admin/customers')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Admin/Customers/Index')->has('customers.items', 2)
        ->where('customers.items.0.name', 'Jane Smith')->where('customers.items.0.membership.effective_level', 'VIP')
        ->where('customers.items.0.member_status', 'Inactive')->where('customers.items.1.registered_at', null)->where('customers.items.1.account.exists', false)
        ->missing('customers.items.0.password')->missing('customers.items.0.auth_account_id')->missing('customers.items.0.email')->missing('operation_key'));
});

it('uses exact normalized search and bounded transport filters', function () {
    Customers::account(['display_name' => 'Jane Smithson', 'member_status' => 'Active']);
    $this->actingAs($this->operator)->get('/admin/customers?name=Jane')->assertInertia(fn (Assert $p) => $p->has('customers.items', 0));
    $this->get('/admin/customers?name=%20Jane%20Smith%20&phone=0211234567&date_of_birth=1990-02-03&status=Inactive&registration=registered&account=enabled')
        ->assertOk()->assertInertia(fn (Assert $p) => $p->has('customers.items', 1)->where('customers.items.0.id', $this->customer->customer_id));
    $this->get('/admin/customers?status=Active')->assertInertia(fn (Assert $p) => $p->has('customers.items', 1)->where('customers.items.0.name', 'Jane Smithson'));
    $this->get('/admin/customers?per_page=500')->assertStatus(422);
});

it('paginates deterministically and retains filters', function () {
    Customers::account(['display_name' => 'Zed']);
    $this->actingAs($this->operator)->get('/admin/customers?per_page=1&registration=registered')->assertInertia(fn (Assert $p) => $p->has('customers.items', 1)->where('customers.pagination.total', 2)->where('customers.pagination.next', fn ($v) => str_contains($v, 'registration=registered') && str_contains($v, 'per_page=1')));
});

it('reads overview totals without exposing credentials or loading lifetime records', function () {
    $booking = Portal::booking($this->customer->customer_id);
    Portal::payment($booking, $this->customer->customer_id);
    Portal::suns($this->customer->customer_id, 8);
    Portal::travelDays($this->customer->customer_id, 2);
    $this->actingAs($this->operator)->get($this->base)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Admin/Customers/Show')
        ->where('customer.id', $this->customer->customer_id)->where('summary.bookings', 1)->where('summary.travel_facts', 2)->where('summary.suns_balance', '8')
        ->where('summary.booker_payments.received', '75.25')->where('customer.membership.qualifying_days', 2)->missing('customer.password')->missing('customer.remember_token')->missing('customer.auth_account_id'));
});

it('runs every history projection safely and refuses unknown child records', function (string $section) {
    $this->actingAs($this->operator)->get($this->base.'/'.$section)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Admin/Customers/History')->has('history.items', 0));
    $this->get($this->base.'/'.$section.'/'.Str::uuid())->assertNotFound();
})->with(array_keys(AdminHistoryItem::FIELDS));

it('scopes histories and child reads to the selected Customer including old trips', function () {
    $other = Customers::account();
    $trip = Portal::booking($this->customer->customer_id, status: 'Completed', at: '2020-01-01T09:00:00+13:00');
    $foreign = Portal::booking($other->customer_id);
    Portal::payment($trip, $this->customer->customer_id);
    $sun = Portal::suns($this->customer->customer_id, 9);
    $grant = Portal::grant($this->customer->customer_id);
    Portal::travelDays($this->customer->customer_id, 1);
    $this->actingAs($this->operator);
    foreach (['trips' => $trip, 'participants' => DB::table('booking_participants')->where('booking_id', $trip)->value('id'), 'suns' => $sun, 'manual-vip' => $grant, 'travel' => DB::table('travel_day_facts')->where('customer_id', $this->customer->customer_id)->value('id'), 'payments' => DB::table('payments')->where('booking_id', $trip)->value('id')] as $section => $record) {
        $this->get($this->base.'/'.$section)->assertOk()->assertInertia(fn (Assert $p) => $p->has('history.items', 1));
        $this->get($this->base.'/'.$section.'/'.$record)->assertOk()->assertInertia(fn (Assert $p) => $p->where('record.id', $record));
        $this->get('/admin/customers/'.$other->customer_id.'/'.$section.'/'.$record)->assertNotFound();
    }
    $this->get($this->base.'/trips/'.$foreign.'?customer_id='.$other->customer_id)->assertNotFound();
    $this->get($this->base.'/trips/'.$trip)->assertInertia(fn (Assert $p) => $p->where('payments.received', '75.25')->where('record.starts_at', '2020年1月1日 09:00 NZDT'));
});

it('keeps list query count constant as its bounded page grows', function () {
    $read = app(CustomersRead::class);
    DB::enableQueryLog();
    $read->page([], CarbonImmutable::now());
    $one = count(DB::getQueryLog());
    DB::disableQueryLog();
    for ($i = 0; $i < 4; $i++) {
        Customers::account(['display_name' => 'Customer '.$i]);
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    $read->page([], CarbonImmutable::now());
    $many = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($one)->toBe(5)->and($many)->toBe($one);
});

it('preserves exact name whitespace and NFC without fuzzy or case-folded authority', function () {
    Customers::account(['display_name' => "\tÉlodie\t"]);
    $this->actingAs($this->operator)->get('/admin/customers?'.http_build_query(['name' => "\tE\u{0301}lodie\t"]))->assertInertia(fn (Assert $p) => $p->has('customers.items', 1)->where('customers.items.0.name', "\tÉlodie\t"));
    $this->get('/admin/customers?'.http_build_query(['name' => 'Élodie']))->assertInertia(fn (Assert $p) => $p->has('customers.items', 0));
});

it('filters safe account and incomplete enrollment states independently', function () {
    $disabled = Customers::account(['display_name' => 'Disabled'], ['disabled_at' => now()]);
    $guest = (string) Str::uuid();
    DB::table('customers')->insert(['id' => $guest, 'display_name' => 'Guest']);
    $this->actingAs($this->operator)->get('/admin/customers?account=disabled')->assertInertia(fn (Assert $p) => $p->has('customers.items', 1)->where('customers.items.0.id', $disabled->customer_id));
    $this->get('/admin/customers?missing=dob&phone_verification=unverified&registration=guest&account=missing')->assertInertia(fn (Assert $p) => $p->has('customers.items', 1)->where('customers.items.0.id', $guest));
    $this->get('/admin/customers?customer_id='.$this->customer->customer_id)->assertInertia(fn (Assert $p) => $p->has('customers.items', 1));
});

it('shows durable membership and referral history without changing it', function () {
    $actor = new ActorContext(AuditActorKind::Operator, $this->operator->operator_id);
    $operation = fn () => new OperationContext((string) Str::uuid(), $actor, 'a6-read-fixture', new JsonObject((object) []), app(Clock::class));
    app(MembershipService::class)->reevaluateCustomer($operation(), $this->customer->customer_id, 'Initial read fixture');
    $referrer = Customers::account();
    app(ReferralService::class)->establish($operation(), new RelationshipEvidence($this->customer->customer_id, $referrer->customer_id, 'read-fixture', 'Explicit test provenance', CarbonImmutable::parse('2026-09-01')));
    $before = DB::table('membership_history')->get()->toJson();
    $this->actingAs($this->operator);
    foreach (['membership' => 'membership_history', 'referrals' => 'referral_relationship_history'] as $section => $table) {
        $id = DB::table($table)->value('id');
        $this->get($this->base.'/'.$section)->assertOk()->assertInertia(fn (Assert $p) => $p->has('history.items', 1));
        $this->get($this->base.'/'.$section.'/'.$id)->assertOk();
        $unrelated = Customers::account();
        $this->get('/admin/customers/'.$unrelated->customer_id.'/'.$section.'/'.$id)->assertNotFound();
    }
    expect(DB::table('membership_history')->get()->toJson())->toBe($before);
});

it('shows booking-labelled refunds and keeps unrelated Customer histories hidden', function () {
    $booking = Portal::booking($this->customer->customer_id);
    Portal::payment($booking, $this->customer->customer_id);
    $id = (string) Str::uuid();
    DB::table('refunds')->insert(['id' => $id, 'booking_id' => $booking, 'payment_id' => DB::table('payments')->value('id'), 'participant_id' => DB::table('booking_participants')->value('id'),
        'confirmed_cash_refund_amount' => '10', 'confirmed_by' => $this->operator->operator_id, 'confirmed_at' => now(), 'reason' => 'Historical refund fixture', 'status' => 'Pending', 'operation_key' => $id, 'source_key' => $id]);
    $this->actingAs($this->operator)->get($this->base.'/refunds')->assertOk()->assertInertia(fn (Assert $p) => $p->has('history.items', 1)->where('history.items.0.confirmed_cash_refund_amount', '10.00')->missing('history.items.0.reason'));
    $this->get($this->base.'/refunds/'.$id)->assertOk();
    $other = Customers::account();
    $this->get('/admin/customers/'.$other->customer_id.'/refunds/'.$id)->assertNotFound();
});

it('keeps rolling VIP evaluation authoritative and does not write membership decisions', function () {
    Portal::travelDays($this->customer->customer_id, 12);
    $before = DB::table('membership_history')->count();
    $this->actingAs($this->operator)->get($this->base)->assertInertia(fn (Assert $p) => $p->where('customer.membership.effective_level', 'VIP')->where('customer.membership.qualification_source', 'rolling'));
    expect(DB::table('membership_history')->count())->toBe($before);
});

it('returns filters as an object for an empty directory search', function () {
    $response = $this->actingAs($this->operator)->get('/admin/customers');
    $response->assertOk();
    expect($response->viewData('page')['props']['filters'])->toBeInstanceOf(stdClass::class);
    $this->get('/admin/customers?'.http_build_query(['customer_id' => '', 'name' => 'Jane Smith', 'phone' => '', 'date_of_birth' => '', 'missing' => '', 'phone_verification' => '', 'registration' => '', 'status' => '', 'account' => '', 'sort' => 'name']))->assertOk();
});

it('bounds history queries and exposes only GET read routes', function () {
    Portal::booking($this->customer->customer_id);
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(CustomerHistoryRead::class)->page($this->customer->customer_id, 'trips', 20, 1);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBe(2);
    foreach (app('router')->getRoutes() as $route) {
        if (str_starts_with($route->getName() ?? '', 'admin.customers.')) {
            expect($route->methods())->toBe(['GET', 'HEAD'])->and($route->gatherMiddleware())->toContain('web', 'portal:admin', 'auth.session');
        }
    }
});

it('reads saved referral events for either involved Customer without activating rewards', function () {
    config(['referrals.enabled' => false, 'referrals.approval_reference' => 'test-only-disabled-policy']);
    $actor = new ActorContext(AuditActorKind::Operator, $this->operator->operator_id);
    $operation = fn () => new OperationContext((string) Str::uuid(), $actor, 'a6-event-fixture', new JsonObject((object) []), app(Clock::class));
    $referrer = Customers::account();
    $service = app(ReferralService::class);
    $root = $service->establish($operation(), new RelationshipEvidence($this->customer->customer_id, $referrer->customer_id, 'event-fixture', 'Explicit test provenance', CarbonImmutable::parse('2026-09-01')));
    $history = DB::table('referral_relationship_history')->where('relationship_id', $root->id)->value('id');
    $booking = Portal::booking($this->customer->customer_id, at: '2026-09-29T09:00:00+13:00');
    $participant = DB::table('booking_participants')->where('booking_id', $booking)->value('id');
    DB::table('booking_participants')->where('id', $participant)->update(['travel_status' => 'Travelled', 'actual_completed_on' => '2026-09-29', 'completion_confirmed_at' => now(), 'completion_confirmed_by' => $this->operator->operator_id, 'completion_source_key' => 'completion:'.$participant]);
    DB::table('travel_day_facts')->insert(['id' => (string) Str::uuid(), 'customer_id' => $this->customer->customer_id, 'participant_id' => $participant, 'travel_date' => '2026-09-29', 'source_type' => 'system_trip', 'source_reference' => 'attendance', 'source_key' => $participant.':2026-09-29', 'verified_by' => $this->operator->operator_id, 'verified_at' => now(), 'validity_status' => 'Valid']);
    $event = (new Transactions(DB::connection()))->run($operation(), function ($scope) use ($root, $referrer, $booking, $history, $participant, $service) {
        $locks = app(FinancialContext::class)->lockSet($scope, [$booking], [$this->customer->customer_id, $referrer->customer_id], [$root->id]);

        return $service->settleInTransaction($scope, $locks, $history, $participant, new OperationIds);
    });
    $this->actingAs($this->operator);
    foreach ([$this->customer->customer_id, $referrer->customer_id] as $id) {
        $this->get('/admin/customers/'.$id.'/referral-events')->assertOk()->assertInertia(fn (Assert $p) => $p->has('history.items', 1)->where('history.items.0.id', $event->id)->missing('history.items.0.last_error')->missing('history.items.0.source_key'));
        $this->get('/admin/customers/'.$id.'/referral-events/'.$event->id)->assertOk();
    }
    $other = Customers::account();
    $this->get('/admin/customers/'.$other->customer_id.'/referral-events/'.$event->id)->assertNotFound();
    expect(DB::table('sun_transactions')->count())->toBe(0);
});
