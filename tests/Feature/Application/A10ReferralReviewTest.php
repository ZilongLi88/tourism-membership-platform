<?php

use App\Enums\AuditActorKind;
use App\Enums\ValidityStatus;
use App\Queries\Admin\CustomerHistoryRead;
use App\Queries\Admin\ReferralReviewRead;
use App\Queries\Member\MemberPortalRead;
use App\Services\HistoricalTravelService;
use App\Services\ManualVipGrantService;
use App\Services\ReferralService;
use App\Support\Financial\FinancialContext;
use App\Support\Referrals\FirstEvidence;
use App\Support\Referrals\ReferralActivation;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplicationFoundation;
use Tests\Support\CustomerLoginFoundation;

uses()->group('a10-3');

function a103Insert(string $table, array $values): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $values);

    return $id;
}

function a103Travel(string $customer, string $operator, string $date): array
{
    $tour = a103Insert('tours', ['title' => 'Referral fixture']);
    $departure = a103Insert('departures', ['tour_id' => $tour, 'start_date' => '2026-09-29', 'end_date' => $date, 'starts_at' => BusinessDate::parse('2026-09-29')->midnightUtc(), 'ends_at' => BusinessDate::parse($date)->midnightUtc()->addHours(12), 'status' => 'Published']);
    $booking = a103Insert('bookings', ['departure_id' => $departure, 'booker_customer_id' => $customer, 'status' => 'Pending']);
    $participant = a103Insert('booking_participants', ['booking_id' => $booking, 'customer_id' => $customer,
        'participant_identity_snapshot' => 'Guest', 'travel_status' => 'Booked', 'status_recorded_at' => '2026-09-20',
        'tour_fee_amount' => '100.00', 'ticket_fee_amount' => '0.00', 'cash_amount' => '100.00', 'suns_used_total' => 0,
        'sun_discount_amount_total' => '0.00', 'price_snapshot_at' => '2026-09-20', 'currency' => 'NZD']);
    DB::table('booking_participants')->where('id', $participant)->update(['travel_status' => 'Travelled', 'actual_completed_on' => $date,
        'completion_confirmed_at' => '2026-10-03', 'completion_confirmed_by' => $operator, 'completion_source_key' => 'completion:'.$participant]);
    foreach (array_unique(['2026-09-29', $date]) as $day) {
        a103Insert('travel_day_facts', ['customer_id' => $customer, 'participant_id' => $participant, 'travel_date' => $day,
            'source_type' => 'system_trip', 'source_reference' => 'attendance', 'source_key' => $participant.':'.$day,
            'verified_by' => $operator, 'verified_at' => '2026-10-03', 'validity_status' => 'Valid']);
    }

    return compact('booking', 'participant', 'departure');
}

beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('S4 requires isolated test database.');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    $this->db = DB::connection();
    expect(DB::selectOne('SELECT current_user AS name')->name)->toBe(config('schema-privileges.runtime_role'));
    $this->withoutVite();
    $this->account = ApplicationFoundation::account('operator');
    $this->operator = $this->account->operator_id;
    $this->actingAs($this->account);
    $this->a = a103Insert('customers', ['display_name' => 'A', 'created_at' => '2026-01-01', 'registered_at' => '2026-01-01', 'member_status' => 'Active', 'registration_source' => 'verified']);
    $this->b = a103Insert('customers', ['display_name' => 'Guest B']);
    $this->clock = new class implements Clock
    {
        public CarbonImmutable $at;

        public function __construct()
        {
            $this->at = CarbonImmutable::parse('2026-10-04T00:00Z');
        }

        public function now(): CarbonImmutable
        {
            return $this->at;
        }
    };
    $this->actor = new ActorContext(AuditActorKind::Operator, $this->operator);
    $this->op = fn (?string $key = null) => new OperationContext($key ?? (string) Str::uuid(), $this->actor, 'referral-v1', new JsonObject((object) []), $this->clock);
    config(['referrals.enabled' => true, 'referrals.activation_date' => '2026-10-01', 'referrals.approval_reference' => 'verified-deployment-approval']);
    $this->command = fn (?string $a = null) => new RelationshipEvidence($this->b, $a ?? $this->a, 'explicit:B', 'Verified explicit Guest entry', CarbonImmutable::parse('2026-09-01'));
    $this->root = app(ReferralService::class)->establish(($this->op)(), ($this->command)());
    $this->historyId = DB::table('referral_relationship_history')->value('id');
    $this->settle = function (array $f, ?OperationContext $op = null, bool $first = true) {
        $ids = new OperationIds;

        return (new Transactions($this->db))->run($op ?? ($this->op)(), function ($scope) use ($f, $first, $ids) {
            $locks = app(FinancialContext::class)->lockSet($scope, [$f['booking']], [$this->a, $this->b], [$this->root->id]);
            $service = app(ReferralService::class);
            if ($first) {
                $date = DB::table('booking_participants')->where('id', $f['participant'])->value('actual_completed_on');
                $service->recordFirstEvidenceInTransaction($scope, new FirstEvidence($this->b, 'FirstConfirmed', 'verified-prior-register', 'Prior history checked; first actual completion', BusinessDate::parse($date), $f['participant']), $ids, $locks);
            }

            return $service->settleInTransaction($scope, $locks, $this->historyId, $f['participant'], $ids);
        });
    };
});

function a103Review($t, string $section, string $id): array
{
    return $t->get('/admin/customers/'.$t->b.'/'.$section.'/'.$id)->assertOk()->viewData('page')['props'];
}

it('shows scoped versioned relationships without editing or inventing first travel', function () {
    $before = DB::table('audit_logs')->count();
    $v = a103Review($this, 'referrals', $this->historyId)['referral_review'];
    expect($v['inviter'])->toBe('A')->and($v['invitee'])->toBe('Guest B')->and($v['version'])->toBe(1)->and($v['latest'])->toBeTrue()->and($v['current'])->toBeTrue()->and($v['first_date'])->toBeNull();
    $c = a103Insert('customers', ['display_name' => 'Replacement']);
    app(ReferralService::class)->appendCorrection(($this->op)(), $this->root->id, $this->historyId, ($this->command)($c));
    $old = a103Review($this, 'referrals', $this->historyId)['referral_review'];
    expect($old['latest'])->toBeFalse()->and($old['inviter'])->toBe('A')->and($old['current'])->toBeFalse();
    $foreign = a103Insert('customers', ['display_name' => 'Unrelated']);
    $this->get('/admin/customers/'.$foreign.'/referrals/'.$this->historyId)->assertNotFound();
    expect(DB::table('audit_logs')->count())->toBeGreaterThan($before);
});

it('projects stored final factual dates and inclusive original cutoff without repricing', function (string $date, bool $allowed) {
    $event = ($this->settle)(a103Travel($this->b, $this->operator, $date));
    $v = a103Review($this, 'referral-events', $event->id)['referral_review'];
    expect($v['date'])->toBe($date)->and($v['activation_date'])->toBe('2026-10-01')->and($v['date_eligible'])->toBe($allowed)
        ->and($v['membership'])->toBe('Normal')->and($v['rate'])->toBe($allowed ? 1 : null)->and($v['posted'])->toBe($allowed ? 2 : null)
        ->and($v['snapshot_at']['label'])->not->toBe($date);
    $before = DB::table('sun_transactions')->count();
    config(['referrals.activation_date' => '2026-09-01']);
    a103Review($this, 'referral-events', $event->id);
    expect(DB::table('sun_transactions')->count())->toBe($before);
})->with([['2026-09-30', false], ['2026-10-01', true], ['2026-10-02', true]]);

it('shows saved VIP pre-event rate and posted history despite a missing current gate', function () {
    $this->clock->at = CarbonImmutable::parse('2026-09-01T00:00Z');
    app(ManualVipGrantService::class)->grant(($this->op)(), $this->a, BusinessDate::parse('2026-09-01'), 'Verified', 'Earlier authorized protection');
    $this->clock->at = CarbonImmutable::parse('2026-10-04T00:00Z');
    $event = ($this->settle)(a103Travel($this->b, $this->operator, '2026-10-02'));
    config(['referrals.enabled' => null, 'referrals.activation_date' => null, 'referrals.approval_reference' => null]);
    app()->forgetInstance(ReferralActivation::class);
    $v = a103Review($this, 'referral-events', $event->id);
    expect($v['referral_gate']['state'])->toBe('review')->and($v['referral_review']['rate'])->toBe(2)->and($v['referral_review']['posted'])->toBe(4);
});

it('fails closed with no fabricated event or reward when deployment evidence is missing', function () {
    config(['referrals.enabled' => null, 'referrals.activation_date' => null, 'referrals.approval_reference' => null]);
    app()->forgetInstance(ReferralActivation::class);
    $f = a103Travel($this->b, $this->operator, '2026-10-02');
    expect(fn () => ($this->settle)($f))->toThrow(ApplicationError::class, 'referral_activation_requires_review');
    expect(DB::table('referral_reward_events')->count())->toBe(0)->and(DB::table('sun_transactions')->count())->toBe(0);
    $before = DB::table('audit_logs')->count();
    $v = a103Review($this, 'referrals', $this->historyId);
    expect($v['referral_gate']['state'])->toBe('review')->and(DB::table('audit_logs')->count())->toBe($before);
});

it('keeps Guest attribution history and source replay without duplicate ledger or notifications', function () {
    $f = a103Travel($this->b, $this->operator, '2026-10-02');
    $op = ($this->op)();
    $event = ($this->settle)($f, $op);
    $counts = [DB::table('sun_transactions')->count(), DB::table('notifications')->count(), DB::table('audit_logs')->count()];
    expect(($this->settle)($f, $op)->id)->toBe($event->id);
    expect([DB::table('sun_transactions')->count(), DB::table('notifications')->count(), DB::table('audit_logs')->count()])->toBe($counts);
    expect(DB::table('sun_transactions')->where('customer_id', $this->b)->count())->toBe(0);
    expect(a103Review($this, 'referral-events', $event->id)['referral_review']['first'])->toBeTrue();
});

it('refuses Customer Admin reads and has no new posting activation or relationship mutation route', function () {
    $member = CustomerLoginFoundation::account();
    $this->flushSession();
    $this->actingAs($member)->get('/admin/customers/'.$this->b.'/referrals')->assertForbidden();
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'referral') && array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
    expect($routes)->toHaveCount(0);
});

it('bounds review queries and does not serialize source keys approval references or raw evidence', function () {
    $event = ($this->settle)(a103Travel($this->b, $this->operator, '2026-10-02'));
    DB::enableQueryLog();
    DB::flushQueryLog();
    $v = app(ReferralReviewRead::class)->records('referral-events', [$event->id]);
    expect(count(DB::getQueryLog()))->toBe(3);
    DB::disableQueryLog();
    expect(json_encode($v))->not->toContain('verified-deployment-approval')->not->toContain('source_key')->not->toContain('after_values');
});

it('surfaces correction impact without changing posted rewards or original factual bonus date', function () {
    $f = a103Travel($this->b, $this->operator, '2026-10-02');
    $event = ($this->settle)($f);
    $before = DB::table('sun_transactions')->get()->toJson();
    $fact = DB::table('travel_day_facts')->where('participant_id', $f['participant'])->orderByDesc('travel_date')->first();
    app(HistoricalTravelService::class)->correctCanonicalFact(($this->op)(), $fact->id, BusinessDate::parse($fact->travel_date), $f['participant'], ValidityStatus::Invalid, 'Verified manifest correction', 'Attendance evidence corrected');
    $v = a103Review($this, 'referral-events', $event->id)['referral_review'];
    expect($v['correction_review'])->toBeTrue()->and($v['date'])->toBe('2026-10-02')->and($v['posted'])->toBe(2)
        ->and(DB::table('sun_transactions')->get()->toJson())->toBe($before);
});

it('distinguishes pending first evidence from posted rewards and explicit disabled evidence', function () {
    $event = ($this->settle)(a103Travel($this->b, $this->operator, '2026-10-02'), null, false);
    $v = a103Review($this, 'referral-events', $event->id)['referral_review'];
    expect($v['status'])->toBe('NeedsReview')->and($v['posted'])->toBeNull()->and($v['rate'])->toBeNull();
    config(['referrals.enabled' => false, 'referrals.activation_date' => null, 'referrals.approval_reference' => 'isolated-disabled-test']);
    expect(app(ReferralReviewRead::class)->gate()['state'])->toBe('disabled');
    expect(DB::table('sun_transactions')->count())->toBe(0);
});

it('keeps existing Customer ledger reads scoped and excludes Admin referral evidence', function () {
    ($this->settle)(a103Travel($this->b, $this->operator, '2026-10-02'));
    $account = a103Insert('auth_accounts', ['customer_id' => $this->a, 'password' => 'test-only']);
    $actor = new ActorContext(AuditActorKind::System, initiatingCustomerId: $this->a, initiatingAccountId: $account);
    $read = app(MemberPortalRead::class);
    $v = $read->suns($this->a, $actor, 20, 1);
    expect($v['items'])->toHaveCount(1);
    expect(json_encode($v))->not->toContain('approval_reference')->not->toContain('Guest B')->not->toContain('eligibility_snapshot_at');
    expect(fn () => $read->suns($this->b, $actor, 20, 1))->toThrow(ApplicationError::class, 'forbidden');
});

it('reports bounded list and detail query counts and refuses a foreign event', function () {
    $event = ($this->settle)(a103Travel($this->b, $this->operator, '2026-10-02'));
    $read = app(CustomerHistoryRead::class);
    $counts = [];
    foreach (['referrals', 'referral-events'] as $section) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $read->page($this->b, $section, 20, 1);
        $counts[$section] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }
    expect($counts)->toBe(['referrals' => 4, 'referral-events' => 5]);
    foreach (['referrals' => $this->historyId, 'referral-events' => $event->id] as $section => $id) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $read->detail($this->b, $section, $id, $this->actor);
        $counts[$section.'-detail'] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }
    expect($counts['referrals-detail'])->toBe(3)->and($counts['referral-events-detail'])->toBe(4);
    file_put_contents('/tmp/a103-queries.json', json_encode($counts));
    $foreign = a103Insert('customers', ['display_name' => 'Foreign']);
    $this->get('/admin/customers/'.$foreign.'/referral-events/'.$event->id)->assertNotFound();
});

it('retains the pre-event Normal rate after the referrer later becomes Manual VIP', function () {
    $event = ($this->settle)(a103Travel($this->b, $this->operator, '2026-10-02'));
    $this->clock->at = CarbonImmutable::parse('2026-10-05T00:00Z');
    app(ManualVipGrantService::class)->grant(($this->op)(), $this->a, BusinessDate::parse('2026-10-05'), 'Later VIP', 'Verified later authorization');
    $v = a103Review($this, 'referral-events', $event->id)['referral_review'];
    expect($v['membership'])->toBe('Normal')->and($v['rate'])->toBe(1)->and($v['posted'])->toBe(2);
});

it('does not construct the referral review projection for unrelated Customer history sections', function () {
    app()->bind(ReferralReviewRead::class, fn () => throw new RuntimeException('Unrelated history must not construct referral review'));
    $this->get('/admin/customers/'.$this->b.'/travel')->assertOk();
    $this->get('/admin/customers/'.$this->b.'/membership')->assertOk();
});
