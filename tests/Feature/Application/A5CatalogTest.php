<?php

use App\Queries\PublicTourCatalog;
use App\Support\Presentation\AucklandDates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation as Catalog;

uses()->group('a5-1');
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
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('serves a published catalog to guests with an explicit public projection', function () {
    $tour = Catalog::tour();
    $departure = Catalog::departure($tour);
    $this->get('/tours')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Public/Tours/Index')
        ->where('auth.authenticated', false)->has('catalog.items', 1)->where('catalog.items.0.id', $tour)
        ->where('catalog.items.0.departure.id', $departure)->missing('customer')->missing('membership')->missing('balance'));
    $item = app(PublicTourCatalog::class)->index('upcoming', 20, 1)['items'][0];
    expect(array_keys($item))->toBe(['id', 'title', 'departure']);
    expect(array_keys($item['departure']))->toBe(['id', 'status', 'start_date', 'end_date', 'starts_at', 'ends_at', 'indicative_prices']);
    expect($item['departure']['indicative_prices'])->toBe(['kind' => 'indicative', 'currency' => 'NZD', 'tour_fee' => '120.50', 'ticket_fee' => null]);
});

it('hides tours without published children and nonpublic departures', function (string $status) {
    $hidden = Catalog::tour('Hidden');
    $extra = $status === 'Completed' ? ['completed_confirmed_by' => ApplicationFoundation::account('operator')->operator_id, 'completed_confirmed_at' => '2026-10-01T00:00:00Z', 'completion_operation_key' => (string) Str::uuid()] : [];
    Catalog::departure($hidden, $status, extra: $extra);
    $empty = Catalog::tour('Empty');
    $visible = Catalog::tour();
    $published = Catalog::departure($visible);
    if ($extra !== []) {
        $extra['completion_operation_key'] = (string) Str::uuid();
    }
    Catalog::departure($visible, $status, extra: $extra);
    $this->get('/tours')->assertInertia(fn (Assert $p) => $p->has('catalog.items', 1)->where('catalog.items.0.id', $visible));
    $this->get('/tours/'.$hidden)->assertNotFound();
    $this->get('/tours/'.$empty)->assertNotFound();
    $this->get('/tours/'.$visible)->assertInertia(fn (Assert $p) => $p->has('departures.items', 1)->where('departures.items.0.id', $published));
})->with(['Draft', 'Cancelled', 'InProgress', 'Completed']);

it('keeps past Published rows public through explicit date filters without transitioning them', function () {
    $tour = Catalog::tour();
    $past = Catalog::departure($tour, 'Published', '2026-01-01T09:00:00+13:00');
    $this->get('/tours')->assertInertia(fn (Assert $p) => $p->has('catalog.items', 0));
    $this->get('/tours?period=past')->assertInertia(fn (Assert $p) => $p->has('catalog.items', 1));
    $this->get('/tours/'.$tour)->assertOk()->assertInertia(fn (Assert $p) => $p->has('departures.items', 0));
    $this->get('/tours/'.$tour.'?period=all')->assertInertia(fn (Assert $p) => $p->where('departures.items.0.id', $past));
    expect(DB::table('departures')->where('id', $past)->value('status'))->toBe('Published');
});

it('does not disclose operational fields or serialize models on detail', function () {
    $tour = Catalog::tour();
    Catalog::departure($tour, extra: ['capacity' => 0, 'tour_fee_amount' => null]);
    $result = app(PublicTourCatalog::class)->show($tour, 'all', 20, 1);
    expect(array_keys($result['tour']))->toBe(['id', 'title', 'description']);
    expect($result['departures']['items'][0])->not->toHaveKeys(['capacity', 'completed_confirmed_by', 'completion_operation_key', 'tour_id', 'quote', 'customer_id']);
    expect($result['departures']['items'][0]['indicative_prices']['tour_fee'])->toBeNull();
    $this->get('/tours/'.$tour)->assertInertia(fn (Assert $p) => $p->component('Public/Tours/Show')->where('tour.id', $tour));
    $this->get('/tours/not-a-uuid')->assertNotFound();
    $this->get('/tours/'.Str::uuid())->assertNotFound();
});

it('uses bounded deterministic pagination for tours and departures', function () {
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
        $id = Catalog::tour();
        Catalog::departure($id);
        $ids[] = $id;
    }
    sort($ids);
    $this->get('/tours?per_page=2')->assertInertia(fn (Assert $p) => $p->has('catalog.items', 2)->where('catalog.items.0.id', $ids[0])
        ->where('catalog.pagination.total', 3)->where('catalog.pagination.next', '/tours?period=upcoming&per_page=2&page=2'));
    $this->get('/tours?per_page=2&page=2')->assertInertia(fn (Assert $p) => $p->has('catalog.items', 1)->where('catalog.items.0.id', $ids[2]));
    Catalog::departure($ids[0]);
    $this->get('/tours/'.$ids[0].'?per_page=1')->assertInertia(fn (Assert $p) => $p->has('departures.items', 1)->where('departures.pagination.total', 2));
    $this->getJson('/tours?per_page=51')->assertUnprocessable();
    $this->getJson('/tours?period=Draft')->assertUnprocessable();
});

it('keeps catalog results independent of Customer or Operator membership', function (string $type) {
    $tour = Catalog::tour();
    Catalog::departure($tour);
    $before = app(PublicTourCatalog::class)->index('upcoming', 20, 1);
    $this->actingAs(ApplicationFoundation::account($type))->get('/tours')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('catalog', $before)->missing('bookings')->missing('suns')->missing('notifications'));
})->with(['customer', 'operator']);

it('bounds query counts independently of page size and performs no writes or quote issuance', function () {
    $tour = Catalog::tour();
    Catalog::departure($tour);
    $run = function (int $size) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(PublicTourCatalog::class)->index('upcoming', $size, 1);
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($log as $query) {
            expect(strtolower(ltrim($query['query'])))->toStartWith('select');
        }

        return count($log);
    };
    $one = $run(1);
    for ($i = 0; $i < 10; $i++) {
        Catalog::departure(Catalog::tour());
    }
    expect($run(20))->toBe($one)->toBeLessThanOrEqual(3);
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(PublicTourCatalog::class)->show($tour, 'all', 20, 1);
    $log = DB::getQueryLog();
    DB::disableQueryLog();
    expect(count($log))->toBeLessThanOrEqual(3);
    foreach ($log as $query) {
        expect(strtolower(ltrim($query['query'])))->toStartWith('select');
    }
    expect(DB::table('bookings')->count())->toBe(0);
});

it('preserves business date strings and Auckland DST timestamps', function () {
    expect(AucklandDates::instant('2026-09-26T14:00:00Z'))->toBe(['iso' => '2026-09-27T03:00:00+13:00', 'label' => '2026年9月27日 03:00 NZDT']);
    expect(AucklandDates::instant('2026-07-01T00:00:00Z')['iso'])->toBe('2026-07-01T12:00:00+12:00');
    CarbonImmutable::setTestNow('2026-10-02T12:30:00Z');
    expect(AucklandDates::today())->toBe('2026-10-03');
    $tour = Catalog::tour();
    Catalog::departure($tour, 'Published', '2026-10-02T23:00:00+13:00');
    $data = app(PublicTourCatalog::class)->show($tour, 'past', 20, 1);
    expect($data['departures']['items'][0]['start_date'])->toBe('2026-10-02');
    expect($data['departures']['items'][0]['end_date'])->toBe('2026-10-03');
});
