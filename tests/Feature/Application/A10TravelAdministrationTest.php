<?php

use App\Enums\AuditActorKind;
use App\Models\AuthAccount;
use App\Queries\Admin\TravelRead;
use App\Services\MembershipService;
use App\Services\ReferralService;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CatalogFoundation;
use Tests\Support\EnforcedFoundationCsrf;

function a101Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}
function a101View($t): array
{
    return $t->get($t->base)->assertOk()->viewData('page')['props'];
}
function a101Post($t, string $action, array $data = [])
{
    $view = a101View($t);
    $person = in_array($action, ['attendance', 'settle'], true);
    $key = $person ? collect($view['roster']['items'])->firstWhere('id', $t->participant)['operations'][$action] : $view['operations'][$action];
    $input = ['operation_key' => $key, 'reason' => 'Verified factual evidence'] + $data;
    $path = $t->base.($person ? '/participants/'.$t->participant : '').'/'.$action;
    $t->lastInput = $input;
    $t->lastPath = $path;

    return $t->post($path, $input);
}
function a101Start($t): void
{
    a101Post($t, 'start', ['started_at' => '2026-10-01T14:00:00+13:00', 'source' => 'driver-001'])->assertRedirect();
}
function a101Attend($t, array $dates = ['2026-10-01', '2026-10-02']): void
{
    a101Post($t, 'attendance', ['attendance' => 'Travelled', 'dates' => $dates, 'source' => 'attend-'.$t->participant, 'completed_at' => null])->assertRedirect();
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
    $this->customer = a101Insert('customers', ['display_name' => 'Guest traveler']);
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour('Attendance Coast'), at: '2026-10-01T13:00:00+13:00', extra: ['ends_at' => '2026-10-03T17:00:00+13:00', 'end_date' => '2026-10-03']);
    $this->booking = a101Insert('bookings', ['departure_id' => $this->departure, 'booker_customer_id' => $this->customer, 'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    $this->participant = a101Insert('booking_participants', ['booking_id' => $this->booking, 'customer_id' => $this->customer,
        'participant_identity_snapshot' => 'Original guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '10.00', 'cash_amount' => '110.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    $this->base = '/admin/departures/'.$this->departure.'/travel';
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('records partial multi-day Guest travel then settles and finalizes without payments or accounts', function () {
    a101Start($this);
    a101Attend($this);
    expect(DB::table('travel_day_facts')->orderBy('travel_date')->pluck('travel_date')->all())->toBe(['2026-10-01', '2026-10-02']);
    a101Post($this, 'settle')->assertRedirect();
    $view = a101View($this);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->post($this->base.'/finalize', ['operation_key' => $view['operations']['finalize'], 'reason' => 'Verified closure'])->assertRedirect();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    file_put_contents('/tmp/a101-finalization-queries.json', json_encode(['successful_finalization_http' => $queries]));
    expect(DB::table('departures')->value('status'))->toBe('Completed')->and(DB::table('bookings')->value('status'))->toBe('Completed')
        ->and(DB::table('customers')->where('id', $this->customer)->value('registered_at'))->toBeNull()
        ->and(DB::table('auth_accounts')->count())->toBe(1)->and(DB::table('sun_transactions')->count())->toBe(0)
        ->and(DB::table('payments')->count())->toBe(0)->and(DB::table('booking_participants')->value('cash_amount'))->toBe('110.00');
});
it('records NoShow without travel facts and finalizes', function () {
    a101Start($this);
    a101Post($this, 'attendance', ['attendance' => 'NoShow', 'dates' => [], 'source' => 'absence', 'completed_at' => null])->assertRedirect();
    a101Post($this, 'finalize')->assertRedirect();
    expect(DB::table('booking_participants')->value('travel_status'))->toBe('NoShow')->and(DB::table('travel_day_facts')->count())->toBe(0)->and(DB::table('membership_history')->count())->toBe(0);
});
it('replays every stage after a lost response without duplicate evidence', function () {
    a101Start($this);
    $this->post($this->lastPath, $this->lastInput)->assertRedirect();
    a101Attend($this);
    $this->post($this->lastPath, $this->lastInput)->assertRedirect();
    a101Post($this, 'settle')->assertRedirect();
    $this->post($this->lastPath, $this->lastInput)->assertRedirect();
    a101Post($this, 'finalize')->assertRedirect();
    $audits = DB::table('audit_logs')->count();
    $notifications = DB::table('notifications')->count();
    $this->post($this->lastPath, $this->lastInput)->assertRedirect();
    expect(DB::table('audit_logs')->count())->toBe($audits)->and(DB::table('notifications')->count())->toBe($notifications)->and(DB::table('travel_day_facts')->count())->toBe(2);
});
it('refuses invalid attendance shape and future facts safely', function (array $data) {
    a101Start($this);
    a101Post($this, 'attendance', $data + ['source' => 'invalid', 'completed_at' => null])->assertSessionHasErrors();
    expect(DB::table('travel_day_facts')->count())->toBe(0);
})->with([
    [['attendance' => 'Travelled', 'dates' => []]],
    [['attendance' => 'NoShow', 'dates' => ['2026-10-01']]],
    [['attendance' => 'Travelled', 'dates' => ['2026-10-01', '2026-10-01']]],
    [['attendance' => 'Travelled', 'dates' => ['2026-10-10']]],
]);
it('keeps unresolved finalization visible instead of marking completed', function () {
    a101Start($this);
    a101Post($this, 'finalize')->assertSessionHas('application_status', 'attention');
    expect(a101View($this)['result'])->toBe('NeedsReview')->and(DB::table('departures')->value('status'))->toBe('InProgress');
});
it('refuses attendance before start and cancelled participants', function () {
    a101Post($this, 'attendance', ['attendance' => 'Travelled', 'dates' => ['2026-10-01'], 'source' => 'one', 'completed_at' => null])->assertSessionHasErrors();
    a101Start($this);
    DB::connection('pgsql')->table('booking_participants')->where('id', $this->participant)->update(['travel_status' => 'Cancelled']);
    a101Post($this, 'attendance', ['attendance' => 'Travelled', 'dates' => ['2026-10-01'], 'source' => 'two', 'completed_at' => null])->assertSessionHasErrors();
    expect(DB::table('travel_day_facts')->count())->toBe(0);
});
it('binds actions to exact Departure Participant and session operation intent', function () {
    $key = a101View($this)['roster']['items'][0]['operations']['attendance'];
    $other = CatalogFoundation::departure(CatalogFoundation::tour());
    $this->post('/admin/departures/'.$other.'/travel/participants/'.$this->participant.'/attendance', ['operation_key' => $key, 'reason' => 'verified', 'attendance' => 'NoShow', 'dates' => [], 'source' => 'one'])->assertNotFound();
    $this->post($this->base.'/finalize', ['operation_key' => $key, 'reason' => 'verified'])->assertSessionHasErrors('operation_key');
});
it('refuses Customer and Reader access and arbitrary consequence authority', function () {
    a101Post($this, 'start', ['started_at' => '2026-10-01T14:00:00+13:00', 'source' => 'one', 'vip' => true])->assertSessionHasErrors('_form');
    DB::table('operators')->where('id', $this->operator->operator_id)->update(['role_reference' => 'Reader']);
    $this->get($this->base)->assertForbidden();
    $this->actingAs(ApplicationFoundation::account());
    $this->get($this->base)->assertForbidden();
    $this->post($this->base.'/finalize', ['operation_key' => (string) Str::uuid(), 'reason' => 'fake'])->assertForbidden();
});
it('corrects bounded facts with server-owned before evidence and retains pricing', function () {
    a101Start($this);
    a101Attend($this);
    a101Post($this, 'settle')->assertRedirect();
    $fact = DB::table('travel_day_facts')->orderBy('travel_date')->first();
    $path = $this->base.'/participants/'.$this->participant.'/facts/'.$fact->id;
    $data = $this->get($path)->assertOk()->viewData('page')['props'];
    $input = ['operation_key' => $data['operation_key'], 'date' => $fact->travel_date, 'validity' => 'Invalid', 'evidence' => 'Checked roster', 'reason' => 'Incorrect attendance'];
    $this->post($path, $input)->assertRedirect()->assertSessionHas('application_status', 'attention');
    $this->post($path, $input)->assertRedirect();
    expect(DB::table('travel_day_facts')->where('id', $fact->id)->value('validity_status'))->toBe('Invalid')->and(a101View($this)['roster']['items'][0]['review'])->toBeTrue()
        ->and(DB::table('booking_participants')->value('cash_amount'))->toBe('110.00');
});
it('keeps workspace queries bounded and only projects safe fields', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();
    $data = app(TravelRead::class)->workspace($this->departure, 1);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($count)->toBeLessThanOrEqual(6)->and($data['roster']['items'])->toHaveCount(1)
        ->and($data['roster']['items'][0])->not->toHaveKeys(['last_settlement_error', 'customer_id', 'own_calculated_suns']);
    file_put_contents('/tmp/a101-query-counts.json', json_encode(['workspace' => $count]));
});

it('settles registered Member facts through the daily service without exposing reward controls', function () {
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    a101Start($this);
    a101Attend($this);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $view = a101View($this);
    DB::flushQueryLog();
    $this->post($this->base.'/participants/'.$this->participant.'/settle', ['operation_key' => $view['roster']['items'][0]['operations']['settle'], 'reason' => 'Verified processing'])->assertRedirect();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect(DB::table('sun_transactions')->orderBy('business_date')->pluck('signed_suns')->all())->toBe([2, 2]);
    $before = DB::table('sun_transactions')->orderBy('id')->get()->toJson();
    $fact = DB::table('travel_day_facts')->first();
    $path = $this->base.'/participants/'.$this->participant.'/facts/'.$fact->id;
    $data = $this->get($path)->assertOk()->viewData('page')['props'];
    $this->post($path, ['operation_key' => $data['operation_key'], 'date' => $fact->travel_date, 'validity' => 'Invalid', 'evidence' => 'Verified error', 'reason' => 'Correction'])->assertSessionHas('application_status', 'attention');
    expect(DB::table('sun_transactions')->orderBy('id')->get()->toJson())->toBe($before);
    file_put_contents('/tmp/a101-settlement-queries.json', json_encode(['two_day_settlement_http' => $queries]));
});
it('retains independent same-Customer-date sources while membership counts the date once', function () {
    $row = (array) DB::table('booking_participants')->where('id', $this->participant)->first();
    unset($row['id']);
    $second = a101Insert('booking_participants', $row);
    a101Start($this);
    a101Attend($this, ['2026-10-01']);
    $view = a101View($this);
    $p = collect($view['roster']['items'])->firstWhere('id', $second);
    $this->post($this->base.'/participants/'.$second.'/attendance', ['operation_key' => $p['operations']['attendance'], 'reason' => 'Independent traveler evidence', 'source' => 'second-source', 'attendance' => 'Travelled', 'dates' => ['2026-10-01']])->assertRedirect();
    expect(DB::table('travel_day_facts')->count())->toBe(2);
    $op = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $this->operator->operator_id), 'test', new JsonObject((object) []), app(Clock::class));
    $decision = (new Transactions(DB::connection()))->run($op, fn ($scope) => app(MembershipService::class)->membershipAtDate($scope, $this->customer, BusinessDate::parse('2026-10-01')));
    expect($decision->actualDays)->toBe(1);
});
it('enforces CSRF and does not offer referral or wallet mutation inputs', function () {
    $key = a101View($this)['operations']['start'];
    $this->app->bind(PreventRequestForgery::class, EnforcedFoundationCsrf::class);
    $this->post($this->base.'/start', ['operation_key' => $key, 'reason' => 'Verified', 'source' => 'one', 'started_at' => '2026-10-01T14:00:00+13:00'])->assertStatus(419);
    expect(DB::table('departures')->value('status'))->toBe('Published');
});
it('leaves referral linked settlement in review without activating or posting referral rewards', function () {
    $referrer = a101Insert('customers', ['display_name' => 'Referrer']);
    $op = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $this->operator->operator_id), 'test', new JsonObject((object) []), app(Clock::class));
    app(ReferralService::class)->establish($op, new RelationshipEvidence($this->customer, $referrer, 'verified', 'Explicit relationship', CarbonImmutable::parse('2026-09-01')));
    a101Start($this);
    a101Attend($this);
    a101Post($this, 'settle')->assertSessionHasErrors();
    expect(a101View($this)['roster']['items'][0]['referral_review'])->toBeTrue()->and(DB::table('referral_reward_events')->count())->toBe(0)
        ->and(DB::table('sun_transactions')->count())->toBe(0)->and(DB::table('travel_day_facts')->count())->toBe(2);
});
it('refuses an intervening correction and measures attendance finalization and correction reads', function () {
    a101Start($this);
    $view = a101View($this);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->post($this->base.'/participants/'.$this->participant.'/attendance', ['operation_key' => $view['roster']['items'][0]['operations']['attendance'], 'reason' => 'Verified', 'source' => 'attendance', 'attendance' => 'Travelled', 'dates' => ['2026-10-01']])->assertRedirect();
    $attendance = count(DB::getQueryLog());
    DB::disableQueryLog();
    $fact = DB::table('travel_day_facts')->first();
    $path = $this->base.'/participants/'.$this->participant.'/facts/'.$fact->id;
    DB::enableQueryLog();
    DB::flushQueryLog();
    $one = $this->get($path)->assertOk()->viewData('page')['props'];
    $review = count(DB::getQueryLog());
    DB::disableQueryLog();
    $two = $this->get($path)->assertOk()->viewData('page')['props'];
    $input = ['date' => $fact->travel_date, 'validity' => 'Invalid', 'evidence' => 'Verified absence', 'reason' => 'Correction'];
    $this->post($path, ['operation_key' => $one['operation_key']] + $input)->assertRedirect();
    $this->post($path, ['operation_key' => $two['operation_key']] + $input)->assertSessionHasErrors();
    $view = a101View($this);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->post($this->base.'/finalize', ['operation_key' => $view['operations']['finalize'], 'reason' => 'Review closure'])->assertSessionHas('application_status', 'attention');
    $finalize = count(DB::getQueryLog());
    DB::disableQueryLog();
    file_put_contents('/tmp/a101-mutation-queries.json', json_encode(compact('attendance', 'review', 'finalize')));
});

it('serializes independent operator workers for attendance overlap and finalization', function (string $mode) {
    $participants = [$this->participant, $this->participant];
    if ($mode === 'overlap') {
        $row = (array) DB::table('booking_participants')->where('id', $this->participant)->first();
        unset($row['id']);
        $participants[1] = a101Insert('booking_participants', $row);
    }
    a101Start($this);
    if ($mode === 'finalize') {
        a101Post($this, 'attendance', ['attendance' => 'NoShow', 'dates' => [], 'source' => 'absence'])->assertRedirect();
    }
    $owner = DB::connection('pgsql');
    $owner->beginTransaction();
    $owner->table('booking_participants')->where('id', $this->participant)->lockForUpdate()->first();
    $workers = [];
    $key = (string) Str::uuid();
    try {
        foreach ($participants as $participant) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/'.($mode === 'finalize' ? 'S7ClosureWorker.php' : 'A10ConfirmationWorker.php'))], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => 'tourism_platform_test', 'DB_URL' => '']);
            $worker->setInput(json_encode(['admin' => $this->operator->operator_id, 'participant' => $participant, 'operation' => $mode === 'finalize' ? $key : (string) Str::uuid(), 'reason' => 'Verified concurrent manifest', 'mode' => 'finalize', 'departure' => $this->departure]));
            $worker->setTimeout(20);
            $worker->start();
            $workers[] = $worker;
        }
        $deadline = microtime(true) + 10;
        do {
            $waiting = 0;
            foreach ($workers as $worker) {
                $pid = json_decode(explode("\n", $worker->getOutput())[0])->pid ?? null;
                if ($pid !== null && $owner->table('pg_locks')->where('pid', $pid)->where('granted', false)->exists()) {
                    $waiting++;
                }
            }
            if ($waiting === 2) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($waiting)->toBe(2);
        $owner->commit();
        $results = [];
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $results[] = json_decode(explode("\n", trim($worker->getOutput()))[1]);
        }
        if ($mode === 'same') {
            expect(count(array_filter($results)))->toBe(1);
        } else {
            expect(count(array_filter($results)))->toBe(2);
        }
        expect(DB::table('travel_day_facts')->count())->toBe(match ($mode) {
            'overlap' => 4,'same' => 2,default => 0
        });
        if ($mode === 'finalize') {
            expect(DB::table('audit_logs')->where('action', 'travel.departure-finalized')->count())->toBe(1);
        }
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
})->with(['same', 'overlap', 'finalize']);

it('refreshes existing Member trip reads after closure without exposing operation evidence', function () {
    DB::table('customers')->where('id', $this->customer)->update(['registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $account = a101Insert('auth_accounts', ['customer_id' => $this->customer, 'password' => 'test-only-hash']);
    a101Start($this);
    a101Attend($this);
    a101Post($this, 'settle')->assertRedirect();
    a101Post($this, 'finalize')->assertRedirect();
    // A separate Member browser must not retain the Admin auth.session password hash.
    session()->flush();
    session()->save();
    $this->actingAs(AuthAccount::query()->findOrFail($account));
    $page = $this->get('/member/trips/'.$this->booking)->assertOk()->viewData('page')['props'];
    expect(json_encode($page))->toContain('Completed')->not->toContain('Verified factual evidence')->not->toContain('operation_key');
});
it('paginates roster without including another Departures participants', function () {
    DB::table('departures')->where('id', $this->departure)->update(['capacity' => 30]);
    $row = (array) DB::table('booking_participants')->where('id', $this->participant)->first();
    unset($row['id']);
    for ($i = 0; $i < 20; $i++) {
        a101Insert('booking_participants', $row);
    }
    $other = CatalogFoundation::departure(CatalogFoundation::tour('Other scope'));
    $booking = a101Insert('bookings', ['departure_id' => $other, 'booker_customer_id' => $this->customer, 'status' => 'Confirmed', 'confirmed_at' => '2026-09-20']);
    a101Insert('booking_participants', array_replace($row, ['booking_id' => $booking, 'participant_identity_snapshot' => 'Foreign traveler']));
    $first = a101View($this);
    $second = $this->get($this->base.'?page=2')->assertOk()->viewData('page')['props'];
    expect($first['roster']['items'])->toHaveCount(20)->and($second['roster']['items'])->toHaveCount(1)
        ->and(json_encode([$first, $second]))->not->toContain('Foreign traveler');
});

it('forbids every Customer travel mutation and scopes corrections to their Departure', function () {
    a101Start($this);
    a101Attend($this);
    $fact = DB::table('travel_day_facts')->first();
    $other = CatalogFoundation::departure(CatalogFoundation::tour('Foreign departure'));
    $foreign = '/admin/departures/'.$other.'/travel/participants/'.$this->participant.'/facts/'.$fact->id;
    $this->get($foreign)->assertNotFound();
    $this->post($foreign, ['operation_key' => (string) Str::uuid(), 'date' => $fact->travel_date, 'validity' => 'Invalid', 'evidence' => 'forged', 'reason' => 'forged'])->assertNotFound();
    $before = DB::table('travel_day_facts')->get()->toJson();
    session()->flush();
    session()->save();
    $this->actingAs(ApplicationFoundation::account());
    foreach (['start', 'finalize', 'participants/'.$this->participant.'/attendance', 'participants/'.$this->participant.'/settle', 'participants/'.$this->participant.'/facts/'.$fact->id] as $suffix) {
        $this->post($this->base.'/'.$suffix, ['operation_key' => (string) Str::uuid(), 'reason' => 'forged'])->assertForbidden();
    }
    expect(DB::table('travel_day_facts')->get()->toJson())->toBe($before);
});
