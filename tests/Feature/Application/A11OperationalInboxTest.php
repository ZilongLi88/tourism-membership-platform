<?php

use App\Queries\Admin\OperationalInboxRead;
use App\Support\Application\Admin\ReviewGate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CommunityFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\OperationalInboxFoundation as F;

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated test database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-17T01:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->member = CustomerLoginFoundation::account();
    $this->actingAs($this->operator);
    $this->source = F::sources($this->member->customer_id, $this->operator->operator_id);
});
afterEach(fn () => CarbonImmutable::setTestNow());
function a113Page($test, array $filters = []): array
{
    return $test->get('/admin/inbox?'.http_build_query($filters))->assertOk()->viewData('page')['props'];
}
it('projects persisted settlement holds without new mutation authority or raw diagnostics', function () {
    $p = a113Page($this);
    expect($p['inbox']['items'])->toHaveCount(1)->and($p['inbox']['items'][0]['actionability'])->toBe('gated')
        ->and($p['inbox']['items'][0]['destination'])->toBe('/admin/departures/'.$this->source['departure'].'/travel')
        ->and(json_encode($p['inbox']))->not->toContain('PRIVATE', 'last_settlement_error', 'operation_key');
});
it('keeps stored successful refund visible when latest reconciliation needs review and groups repeated evidence', function () {
    F::audit($this->operator->operator_id, 'Refund', $this->source['refund'], 'refund.reconciled', ['result' => ['outcome' => 'NeedsReview']], '2026-10-16');
    $filters = ['category' => 'refund', 'booking' => $this->source['booking']];
    $p = a113Page($this, $filters);
    expect($p['inbox']['items'])->toHaveCount(1)->and($p['inbox']['items'][0]['source_state'])->toBe('Succeeded')->and($p['inbox']['items'][0]['actionability'])->toBe('actionable');
    $key = $p['inbox']['items'][0]['key'];
    $this->get($p['inbox']['items'][0]['destination'])->assertOk();
    expect(a113Page($this, $filters)['inbox']['items'][0]['key'])->toBe($key);
    F::audit($this->operator->operator_id, 'Refund', $this->source['refund'], 'refund.reconciled', ['result' => ['outcome' => 'Succeeded']], '2026-10-17');
    expect(a113Page($this, $filters)['inbox']['items'])->toBeEmpty();
});
it('retains distinct immutable historical corrections without duplicating downstream categories', function () {
    $filters = ['category' => 'history', 'customer' => $this->member->customer_id];
    $first = a113Page($this, $filters)['inbox']['items'];
    expect($first)->toHaveCount(1)->and($first[0]['actionability'])->toBe('informational')->and($first[0]['factual_date'])->toBe('2026-09-01');
    F::audit($this->operator->operator_id, 'TravelDayFact', $this->source['fact'], 'history.fact-correction', ['travel_date' => '2026-09-02', 'review_impacts' => ['requires_review' => true]], '2026-10-16');
    expect(a113Page($this, $filters)['inbox']['items'])->toHaveCount(2);
    $this->get($first[0]['destination'])->assertOk();
    expect(a113Page($this, $filters)['inbox']['items'])->toHaveCount(2);
});
it('shows one global gate separately from source referral holds without posting rewards', function () {
    $before = [DB::table('sun_transactions')->count(), DB::table('notifications')->count()];
    $p = a113Page($this, ['category' => 'referral']);
    expect($p['referral_gate']['state'])->toBe('review')->and($p['inbox']['items'])->toHaveCount(1)->and($p['inbox']['items'][0]['actionability'])->toBe('gated');
    $this->get($p['inbox']['items'][0]['destination'])->assertOk();
    expect([DB::table('sun_transactions')->count(), DB::table('notifications')->count()])->toBe($before);
});
it('requires exact scope for audit-backed categories and prevents cross-source contamination', function () {
    foreach (['refund' => 'booking', 'history' => 'customer', 'recovery' => 'customer'] as $category => $required) {
        $p = a113Page($this, compact('category'));
        expect($p['required_scope'])->toBe($required)->and($p['inbox']['items'])->toBeEmpty();
    }
    $other = F::insert('customers', ['display_name' => 'Other']);
    expect(a113Page($this, ['category' => 'history', 'customer' => $other])['inbox']['items'])->toBeEmpty();
    $this->get('/admin/customers/'.$other.'/travel/'.$this->source['fact'])->assertNotFound();
    $this->get('/admin/inbox?category=refund&booking='.Str::uuid())->assertNotFound();
    expect(a113Page($this, ['category' => 'settlement', 'customer' => $other])['scope_label'])->toBeNull();
});
it('rejects unauthorized reads and has no generic mutation or client destination authority', function () {
    $this->get('/admin/inbox?category=arbitrary')->assertStatus(422);
    $this->get('/admin/inbox?per_page=1000')->assertStatus(422);
    foreach (['resolve', 'approve', 'reject', 'dismiss'] as $action) {
        $this->post('/admin/inbox/'.$action)->assertNotFound();
    }
    expect(collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'admin/inbox') && ! in_array('GET', $r->methods())))->toHaveCount(0);
    $p = a113Page($this, ['destination' => 'https://unsafe.example']);
    expect(json_encode($p['inbox']))->not->toContain('unsafe.example');
    session()->forget('password_hash_web');
    session()->save();
    $this->actingAs($this->member)->get('/admin/inbox')->assertForbidden();
    auth()->logout();
    $this->get('/admin/inbox')->assertRedirect('/admin/login');
});
it('uses bounded stable category pagination and filters without N plus one reads', function () {
    F::sources(F::insert('customers', ['display_name' => 'Second']), $this->operator->operator_id);
    $read = app(OperationalInboxRead::class);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $p1 = $read->page(['per_page' => 1]);
    expect(count(DB::getQueryLog()))->toBe(2);
    $p2 = $read->page(['per_page' => 1, 'page' => 2]);
    expect($p1['inbox']['items'][0]['key'])->not->toBe($p2['inbox']['items'][0]['key']);
    expect($p1['inbox']['pagination']['total'])->toBe(2);
    expect($read->page(['actionability' => 'actionable'])['inbox']['items'])->toBeEmpty();
    foreach (['refund' => ['booking' => $this->source['booking']], 'history' => ['customer' => $this->member->customer_id], 'recovery' => ['customer' => $this->member->customer_id], 'referral' => []] as $category => $scope) {
        DB::flushQueryLog();
        $read->page(['category' => $category] + $scope);
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
    }
    DB::disableQueryLog();
});
it('does not mutate domain records or turn stale source navigation into authorization', function () {
    $tables = ['audit_logs', 'notifications', 'sun_transactions', 'refunds', 'travel_day_facts', 'referral_reward_events'];
    $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->toJson()])->all();
    $before = $snapshot();
    foreach (['settlement', 'referral', 'refund', 'history', 'recovery'] as $category) {
        a113Page($this, ['category' => $category, 'customer' => $this->member->customer_id, 'booking' => $this->source['booking']]);
    }
    expect($snapshot())->toBe($before);
    $this->app->detectEnvironment(fn () => 'production');
    config(['admin-review.enabled' => true, 'authentication-proofs.key' => str_repeat('x', 32)]);
    expect(app(ReviewGate::class)->enabled())->toBeFalse();
    $this->get('/admin/customers/'.$this->member->customer_id.'/recovery')->assertStatus(503);
});
it('projects only Customer-scoped assisted grants without credential material and preserves expiry meaning', function () {
    $id = (string) Str::uuid();
    DB::transaction(function () use ($id) {
        $audit = F::audit($this->operator->operator_id, 'AuthAccount', $this->member->id, 'password_reset_authorized', [
            'customer_id' => $this->member->customer_id, 'source' => 'admin_identity_review', 'grant_id' => $id,
            'identity_evidence_reference' => 'PRIVATE identity evidence', 'authorizing_account_id' => $this->operator->id,
        ]);
        DB::table('customer_password_reset_grants')->insert(['id' => $id, 'customer_id' => $this->member->customer_id, 'auth_account_id' => $this->member->id,
            'authorization_audit_id' => $audit, 'source' => 'admin_identity_review', 'token_digest' => str_repeat('a', 64),
            'credential_state_digest' => str_repeat('b', 64), 'session_binding_digest' => str_repeat('c', 64), 'created_at' => '2026-10-17T00:55:00Z', 'expires_at' => '2026-10-17T01:10:00Z']);
    });
    $filters = ['category' => 'recovery', 'customer' => $this->member->customer_id];
    $p = a113Page($this, $filters);
    expect($p['inbox']['items'])->toHaveCount(1)->and($p['inbox']['items'][0]['actionability'])->toBe('gated')
        ->and(json_encode($p))->not->toContain(str_repeat('a', 64), 'token_digest', 'PRIVATE identity evidence');
    CarbonImmutable::setTestNow('2026-10-17T01:11:00Z');
    $expired = a113Page($this, $filters)['inbox']['items'][0];
    expect($expired['source_state'])->toBe('Expired')->and($expired['actionability'])->toBe('informational')->and($expired['key'])->toBe($p['inbox']['items'][0]['key']);
});
it('does not synthesize Guest intake Activity exceptions or notification failure tasks', function () {
    F::insert('customers', ['display_name' => 'Unclaimed Guest']);
    CommunityFoundation::activity('Draft');
    CommunityFoundation::notice($this->member->customer_id, processing: 'Failed');
    expect(a113Page($this)['inbox']['pagination']['total'])->toBe(1);
    $this->get('/admin/inbox?category=activity')->assertStatus(422);
    $this->get('/admin/inbox?category=guest')->assertStatus(422);
});
it('uses scoped audit plans and constant projection queries for larger pages', function () {
    $read = app(OperationalInboxRead::class);
    $counts = [];
    foreach (['settlement' => [], 'referral' => [], 'refund' => ['booking' => $this->source['booking']], 'history' => ['customer' => $this->member->customer_id]] as $category => $scope) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $read->page(['category' => $category] + $scope);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $counts[$category] = count($queries);
        foreach ($queries as $q) {
            $plan = DB::select('EXPLAIN (FORMAT JSON) '.$q['query'], $q['bindings']);
            expect($plan)->not->toBeEmpty();
        }
    }
    expect($counts)->toBe(['settlement' => 2, 'referral' => 2, 'refund' => 3, 'history' => 3]);
});
