<?php

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Queries\Admin\CustomerHistoryRead;
use App\Queries\Admin\TravelConsequenceRead;
use App\Queries\Admin\TravelRead;
use App\Queries\Member\MemberPortalRead;
use App\Support\Services\ActorContext;
use App\Support\Services\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;

function a102Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}
function a102View($t): array
{
    return $t->get($t->base)->assertOk()->viewData('page')['props'];
}
function a102Post($t, string $action, array $data = [])
{
    $view = a102View($t);
    $person = in_array($action, ['attendance', 'settle'], true);
    $key = $person ? collect($view['roster']['items'])->firstWhere('id', $t->participant)['operations'][$action] : $view['operations'][$action];
    $input = ['operation_key' => $key, 'reason' => 'Verified factual evidence'] + $data;
    $path = $t->base.($person ? '/participants/'.$t->participant : '').'/'.$action;
    $t->lastInput = $input;
    $t->lastPath = $path;

    return $t->post($path, $input);
}
function a102Start($t): void
{
    a102Post($t, 'start', ['started_at' => '2026-10-01T14:00:00+13:00', 'source' => 'driver-001'])->assertRedirect();
}
function a102Attend($t, array $dates = ['2026-10-01', '2026-10-02']): void
{
    a102Post($t, 'attendance', ['attendance' => 'Travelled', 'dates' => $dates, 'source' => 'attend-'.$t->participant, 'completed_at' => null])->assertRedirect();
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-05T00:00:00Z');
    $this->withoutVite()->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $this->operator = ApplicationFoundation::account('operator');
    $this->actingAs($this->operator);
    $this->customer = a102Insert('customers', ['display_name' => 'Guest traveler']);
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour('Attendance Coast'), at: '2026-10-01T13:00:00+13:00', extra: ['ends_at' => '2026-10-03T17:00:00+13:00', 'end_date' => '2026-10-03']);
    $this->booking = a102Insert('bookings', ['departure_id' => $this->departure, 'booker_customer_id' => $this->customer, 'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    $this->participant = a102Insert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => $this->customer,
        'participant_identity_snapshot' => 'Original guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '10.00', 'cash_amount' => '110.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->base = '/admin/departures/'.$this->departure.'/travel';
});
afterEach(fn () => CarbonImmutable::setTestNow());

function a102History($t, array $dates): void
{
    foreach ($dates as $date) {
        a102Insert('travel_day_facts', ['customer_id' => $t->customer, 'travel_date' => $date, 'source_type' => 'historical_import',
            'source_reference' => 'verified history', 'source_key' => (string) Str::uuid(), 'source_note' => 'Historical record',
            'imported_at' => '2026-09-20', 'verified_by' => $t->operator->operator_id, 'verified_at' => '2026-09-20', 'validity_status' => 'Valid']);
    }
}
function a102Complete($t, array $dates = ['2026-10-01', '2026-10-02', '2026-10-03']): array
{
    a102Start($t);
    a102Attend($t, $dates);
    a102Post($t, 'settle')->assertSessionHas('application_status', 'completed');

    return a102View($t)['roster']['items'][0]['facts'];
}

it('shows authoritative 11th 12th and 13th day consequences and source dates without requiring payment', function () {
    a102History($this, array_map(fn ($day) => sprintf('2026-09-%02d', $day), range(1, 10)));
    $facts = a102Complete($this);
    $values = array_column($facts, 'consequence');
    expect(array_column(array_column($values, 'decision'), 'membership'))->toBe(['Normal', 'VIP', 'VIP'])
        ->and(array_column(array_column($values, 'decision'), 'qualifying_days'))->toBe([11, 12, 13])
        ->and(array_column(array_column($values, 'own'), 'amount'))->toBe([2, 4, 4])
        ->and(array_column(array_column($values, 'decision'), 'threshold_day'))->toBe([false, true, false])
        ->and($values[0]['decision']['date'])->toBe('2026-10-01')
        ->and($values[0]['decision']['recorded_at']['label'])->toContain('10月5日')
        ->and(DB::table('payments')->count())->toBe(0);
    $page = $this->get('/admin/customers/'.$this->customer.'/travel')->assertOk()->viewData('page')['props'];
    expect($page['history']['consequences'][$facts[1]['id']])->toBe($values[1]);
    $detail = $this->get('/admin/customers/'.$this->customer.'/travel/'.$facts[1]['id'])->assertOk()->viewData('page')['props'];
    expect($detail['consequence'])->toBe($values[1]);
});

it('preserves distinct sources and rewards while qualification counts one Customer date', function () {
    $row = (array) DB::table('booking_participants')->where('id', $this->participant)->first();
    unset($row['id']);
    $second = a102Insert('booking_participants', $row);
    a102Complete($this, ['2026-10-01']);
    $this->participant = $second;
    a102Attend($this, ['2026-10-01']);
    a102Post($this, 'settle')->assertSessionHas('application_status', 'completed');
    $before = DB::table('notifications')->count();
    $audits = DB::table('audit_logs')->count();
    $this->post($this->lastPath, $this->lastInput)->assertSessionHas('application_status', 'completed');
    $people = a102View($this)['roster']['items'];
    foreach ($people as $person) {
        expect($person['facts'][0]['consequence']['decision']['actual_days'])->toBe(1)
            ->and($person['facts'][0]['consequence']['own']['amount'])->toBe(2);
    }
    expect(DB::table('sun_transactions')->count())->toBe(2)->and((int) DB::table('sun_transactions')->sum('signed_suns'))->toBe(4)
        ->and(DB::table('notifications')->count())->toBe($before)->and(DB::table('audit_logs')->count())->toBe($audits);
});

it('retains Guest qualification without reward or later registration backfill', function () {
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => null, 'member_status' => null, 'registration_source' => null]);
    $facts = a102Complete($this, ['2026-10-01']);
    expect($facts[0]['consequence']['guest_no_reward'])->toBeTrue()->and($facts[0]['consequence']['decision']['actual_days'])->toBe(1)
        ->and($facts[0]['consequence']['own'])->toBeNull();
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-10-05', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->post($this->lastPath, $this->lastInput)->assertSessionHas('application_status', 'completed');
    expect(a102View($this)['roster']['items'][0]['facts'][0]['consequence']['own'])->toBeNull()->and(DB::table('sun_transactions')->count())->toBe(0);
});

it('preserves settled consequences and surfaces correction impacts on later days', function () {
    $facts = a102Complete($this);
    $ledger = DB::table('sun_transactions')->orderBy('id')->get()->toJson();
    $history = DB::table('membership_history')->where('change_type', 'daily_evaluation')->orderBy('id')->get()->toJson();
    $path = $this->base.'/participants/'.$this->participant.'/facts/'.$facts[0]['id'];
    $key = $this->get($path)->assertOk()->viewData('page')['props']['operation_key'];
    $this->post($path, ['operation_key' => $key, 'date' => '2026-10-01', 'validity' => 'Invalid', 'reason' => 'Verified absence', 'evidence' => 'Corrected manifest'])->assertSessionHas('application_status', 'attention');
    $after = a102View($this)['roster']['items'][0]['facts'];
    foreach ($after as $fact) {
        expect($fact['consequence']['review'])->toBeTrue()->and($fact['consequence']['own']['amount'])->toBe(2);
    }
    expect($after[0]['consequence']['valid_source'])->toBeFalse()
        ->and(DB::table('sun_transactions')->orderBy('id')->get()->toJson())->toBe($ledger)
        ->and(DB::table('membership_history')->where('change_type', 'daily_evaluation')->orderBy('id')->get()->toJson())->toBe($history);
});

it('refreshes existing Customer membership and Suns reads without Admin evidence', function () {
    a102History($this, array_map(fn ($day) => sprintf('2026-09-%02d', $day), range(1, 10)));
    a102Complete($this);
    $account = a102Insert('auth_accounts', ['customer_id' => $this->customer, 'password' => 'test-only-hash']);
    session()->flush();
    session()->save();
    $this->actingAs(AuthAccount::query()->findOrFail($account));
    $member = $this->get('/member/membership')->assertOk()->viewData('page')['props'];
    $wallet = $this->get('/member/suns')->assertOk()->viewData('page')['props'];
    expect($member['membership']['effective_level'])->toBe('VIP')->and($wallet['suns']['balance'])->toBe('10')
        ->and($wallet['suns']['items'])->toHaveCount(3)
        ->and(json_encode([$member, $wallet]))->not->toContain('Verified factual evidence')->not->toContain('membership_history_id')->not->toContain('source_key');
    $this->get($this->base)->assertForbidden();
    $this->post($this->base.'/participants/'.$this->participant.'/settle', [])->assertForbidden();
});

it('reads pending and historical sources honestly without fabricating daily decisions', function () {
    a102History($this, ['2026-09-01']);
    a102Start($this);
    a102Attend($this, ['2026-10-01']);
    $value = a102View($this)['roster']['items'][0]['facts'][0]['consequence'];
    expect($value['valid_source'])->toBeTrue()->and($value['decision'])->toBeNull()->and($value['own'])->toBeNull();
    $history = $this->get('/admin/customers/'.$this->customer.'/travel')->assertOk()->viewData('page')['props']['history'];
    expect($history['consequences'])->toHaveCount(2);
});

it('batches consequence history and never exposes internal identifiers or evidence', function () {
    a102Complete($this);
    $ids = DB::table('travel_day_facts')->pluck('id')->all();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $result = app(TravelConsequenceRead::class)->forFacts($ids);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBe(2)->and(json_encode($result))->not->toContain('history_id')->not->toContain('own-day:')->not->toContain('performed_by');
    file_put_contents('/tmp/a102-queries.json', json_encode(['consequence_batch' => $count]));
});

it('displays authoritative Manual VIP dates instead of current membership', function (string $authorized, string $start, string $expiry, ?string $revoked, int $amount) {
    $grant = a102Insert('manual_vip_grants', ['customer_id' => $this->customer, 'granted_by' => $this->operator->operator_id,
        'granted_at' => $authorized, 'effective_from' => BusinessDate::parse($start)->midnightUtc(), 'expires_at' => BusinessDate::parse($expiry)->midnightUtc(),
        'reason' => 'Verified grant', 'source_key' => (string) Str::uuid(), 'revoked_at' => $revoked, 'revoked_by' => $revoked ? $this->operator->operator_id : null, 'revocation_reason' => $revoked ? 'Verified withdrawal' : null]);
    if ($revoked !== null) {
        a102Insert('audit_logs', ['entity_type' => 'ManualVipGrant', 'entity_id' => $grant, 'action' => 'manual-vip.withdrawal', 'actor_kind' => 'Operator',
            'performed_by' => $this->operator->operator_id, 'performed_at' => $revoked, 'reason' => 'Withdrawal evidence', 'operation_key' => (string) Str::uuid(),
            'after_values' => json_encode(['revoked_at' => $revoked, 'effective_business_date' => null, 'authorization_reference' => 'approved'])]);
    }
    $value = a102Complete($this, ['2026-10-01'])[0]['consequence'];
    expect($value['own']['amount'])->toBe($amount)->and($value['decision']['manual_vip'])->toBe($amount === 4);
})->with([
    ['2026-09-29T01:00Z', '2026-09-30', '2027-09-30', null, 4],
    ['2026-10-01T01:00Z', '2026-10-01', '2027-10-01', null, 2],
    ['2026-09-29T01:00Z', '2026-09-30', '2027-09-30', '2026-10-01T01:00Z', 4],
    ['2025-09-30T01:00Z', '2025-10-01', '2026-10-01', null, 2],
]);

it('projects service calendar boundaries without recomputing rolling windows', function (string $date, string $excluded, string $included) {
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2022-01-01']);
    DB::table('departures')->where('id', $this->departure)->update(['starts_at' => $date.'T00:00Z', 'ends_at' => $date.'T04:00Z', 'start_date' => $date, 'end_date' => $date]);
    a102History($this, [$excluded, $included]);
    a102Post($this, 'start', ['started_at' => $date.'T01:00:00+00:00', 'source' => 'dated-driver'])->assertSessionHas('application_status', 'completed');
    a102Attend($this, [$date]);
    a102Post($this, 'settle')->assertSessionHas('application_status', 'completed');
    $value = a102View($this)['roster']['items'][0]['facts'][0]['consequence'];
    expect($value['decision']['actual_days'])->toBe(2)->and($value['decision']['date'])->toBe($date)->and($value['own']['date'])->toBe($date);
})->with([
    ['2026-10-01', '2025-10-01', '2025-10-02'],
    ['2024-02-29', '2023-02-28', '2023-03-01'],
    ['2025-02-28', '2024-02-28', '2024-02-29'],
]);

it('reuses scoped in-app Own notifications once per source without inventing VIP events', function () {
    a102History($this, array_map(fn ($day) => sprintf('2026-09-%02d', $day), range(1, 10)));
    a102Complete($this);
    $notifications = DB::table('notifications')->orderBy('id')->get()->toJson();
    $this->post($this->lastPath, $this->lastInput)->assertSessionHas('application_status', 'completed');
    expect(DB::table('notifications')->orderBy('id')->get()->toJson())->toBe($notifications)
        ->and(DB::table('notifications')->where('notification_type', 'suns.changed')->count())->toBe(3)
        ->and(DB::table('notifications')->where('recipient_customer_id', '!=', $this->customer)->count())->toBe(0)
        ->and(DB::table('notifications')->where('payload->channel', '!=', 'in_app')->count())->toBe(0);
});

it('keeps integrated reads bounded and scopes consequence records to the Customer', function () {
    a102Complete($this);
    $fact = DB::table('travel_day_facts')->first();
    $other = ApplicationFoundation::account();
    $this->get('/admin/customers/'.$other->customer_id.'/travel/'.$fact->id)->assertNotFound();
    $measure = function (Closure $read): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $read();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $actor = new ActorContext(AuditActorKind::Operator, $this->operator->operator_id);
    $workspace = $measure(fn () => app(TravelRead::class)->workspace($this->departure, 1));
    $history = $measure(fn () => app(CustomerHistoryRead::class)->page($this->customer, 'travel', 20, 1));
    $detail = $measure(fn () => app(CustomerHistoryRead::class)->detail($this->customer, 'travel', $fact->id, $actor));
    $suns = $measure(fn () => app(MemberPortalRead::class)->suns($this->customer, $actor, 20, 1));
    expect($workspace)->toBe(8)->and($history)->toBe(4)->and($detail)->toBe(3)->and($suns)->toBeLessThanOrEqual(6);
    file_put_contents('/tmp/a102-integrated-queries.json', json_encode(compact('workspace', 'history', 'detail', 'suns')));
});
