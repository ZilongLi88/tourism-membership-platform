<?php

use App\Enums\AuditActorKind;
use App\Services\BookingService;
use App\Services\MembershipService;
use App\Services\SettingsService;
use App\Support\Application\CustomerBooking\PricePreview;
use App\Support\Bookings\BookingIdentity;
use App\Support\Bookings\BookingMembershipContext;
use App\Support\Bookings\BookingRequest;
use App\Support\Bookings\BookingTraveler;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CatalogFoundation;
use Tests\Support\CustomerLoginFoundation;
use Tests\Support\MemberPortalFoundation;

function mpOp($account = null, ?string $operator = null): OperationContext
{
    return new OperationContext((string) Str::uuid(), new ActorContext($operator ? AuditActorKind::Operator : AuditActorKind::System, $operator, $account?->customer_id, $account?->id), 'membership-pricing-test', new JsonObject((object) []), app(Clock::class));
}
function mpIdentity($account): BookingIdentity
{
    $row = DB::table('customers')->find($account->customer_id);

    return new BookingIdentity($row->id, $row->display_name, $row->phone, 'trusted-exact-test-resolution');
}
function mpRequest($test, array $travelers): BookingRequest
{
    return new BookingRequest((string) Str::uuid(), $test->departure, mpIdentity($test->account), array_map(fn ($i) => new BookingTraveler((string) Str::uuid(), $i), $travelers), recheckDeclaredGuests: true);
}
beforeEach(function () {
    DB::setDefaultConnection('pgsql');
    if (! app()->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
        throw new RuntimeException('Isolated database required');
    }
    $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
    DB::purge('pgsql_runtime');
    DB::setDefaultConnection('pgsql_runtime');
    CarbonImmutable::setTestNow('2026-10-01T00:00:00Z');
    $operator = (string) Str::uuid();
    DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Staff', 'role_reference' => 'Admin']);
    $this->account = CustomerLoginFoundation::account();
    $this->departure = CatalogFoundation::departure(CatalogFoundation::tour(), extra: ['tour_fee_amount' => '300', 'ticket_fee_amount' => '50', 'boat_ferry_amount' => '30', 'capacity' => 10]);
    app(SettingsService::class)->appendVipDiscountVersion(mpOp(operator: $operator), '20', 'Approved setting');
});
afterEach(fn () => CarbonImmutable::setTestNow());

it('retains ordinary self-only membership access with the original Member actor', function () {
    $other = CustomerLoginFoundation::account(['display_name' => 'Other person']);
    (new Transactions(DB::connection()))->run(mpOp($this->account), function ($scope) use ($other) {
        $service = app(MembershipService::class);
        expect($service->membershipAtDate($scope, $this->account->customer_id, BusinessDate::parse('2026-10-01'))->level)->toBe('Normal');
        expect(fn () => $service->membershipAtDate($scope, $other->customer_id, BusinessDate::parse('2026-10-01')))->toThrow(ApplicationError::class, 'forbidden');
    });
});

it('prices each exact traveler without inheriting Booker membership and preserves preview commit parity', function (bool $bookerVip, string $companion) {
    if ($bookerVip) {
        MemberPortalFoundation::grant($this->account->customer_id);
    }
    if ($companion === 'guest') {
        $other = new BookingIdentity((string) Str::uuid(), 'Declared companion', null, 'server-declaration', true);
    } else {
        $a = CustomerLoginFoundation::account(['display_name' => 'Resolved companion']);
        if ($companion === 'vip') {
            MemberPortalFoundation::grant($a->customer_id);
        }
        $other = mpIdentity($a);
    }
    // Existing companion is already resolved by trusted backend evidence here, not typed A8 identity.
    $command = mpRequest($this, [mpIdentity($this->account), $other]);
    $before = DB::table('customers')->count();
    $preview = app(PricePreview::class)->calculate(mpOp($this->account), $command);
    expect(DB::table('customers')->count())->toBe($before)
        ->and(array_column($preview['participants'], 'membership'))->toBe([$bookerVip ? 'VIP' : 'Normal', $companion === 'vip' ? 'VIP' : 'Normal']);
    $reviewed = new BookingRequest($command->id, $command->departureId, $command->booker, $command->participants, reviewedPricingFingerprint: $preview['reviewedPricingFingerprint'], recheckDeclaredGuests: true);
    $op = mpOp($this->account);
    $result = app(BookingService::class)->create($op, $reviewed);
    foreach ($command->participants as $index => $p) {
        $row = DB::table('booking_participants')->find($p->id);
        expect($row->pricing_membership_status)->toBe($preview['participants'][$index]['membership'])
            ->and($row->cash_amount)->toBe($preview['participants'][$index]['final'])
            ->and($row->ticket_fee_amount)->toBe('50.00')->and($row->boat_ferry_amount)->toBe('30.00');
    }
    expect(app(BookingService::class)->create($op, $reviewed))->toEqual($result);
    expect(DB::table('membership_history')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0);
})->with([[true, 'guest'], [true, 'normal'], [false, 'vip']]);

it('uses empty evidence for declared Guests without reading membership facts', function () {
    $guest = new BookingIdentity((string) Str::uuid(), 'Brand new', null, 'declaration', true);
    $command = mpRequest($this, [$guest]);
    (new Transactions(DB::connection()))->run(mpOp($this->account), function ($scope) use ($guest, $command) {
        $context = BookingMembershipContext::forBooking($scope, $command);
        DB::enableQueryLog();
        $decision = app(MembershipService::class)->membershipForBooking($scope, $context, $guest->id, BusinessDate::parse('2026-10-01'));
        $queries = json_encode(DB::getQueryLog());
        DB::disableQueryLog();
        expect($decision->level)->toBe('Normal')->and($queries)->not->toContain('travel_day_facts', 'manual_vip_grants', 'referral_bonus_days');
    });
});

it('rejects nonparticipant targets foreign scopes expired proofs and unauthorized Bookers', function () {
    $command = mpRequest($this, [mpIdentity($this->account)]);
    $operation = mpOp($this->account);
    $context = (new Transactions(DB::connection()))->run($operation, function ($scope) use ($command) {
        $context = BookingMembershipContext::forBooking($scope, $command);
        expect(fn () => app(MembershipService::class)->membershipForBooking($scope, $context, (string) Str::uuid(), BusinessDate::parse('2026-10-01')))->toThrow(ApplicationError::class, 'forbidden');
        $foreign = new TransactionScope($scope->connection, $scope->operation);
        expect(fn () => app(MembershipService::class)->membershipForBooking($foreign, $context, $this->account->customer_id, BusinessDate::parse('2026-10-01')))->toThrow(ApplicationError::class, 'forbidden');

        return $context;
    });
    (new Transactions(DB::connection()))->run($operation, function ($scope) use ($context) {
        expect(fn () => app(MembershipService::class)->membershipForBooking($scope, $context, $this->account->customer_id, BusinessDate::parse('2026-10-01')))->toThrow(LogicException::class);
    });
    $other = CustomerLoginFoundation::account(['display_name' => 'Another Booker']);
    (new Transactions(DB::connection()))->run(mpOp($other), function ($scope) use ($command) {
        expect(fn () => BookingMembershipContext::forBooking($scope, $command))->toThrow(ApplicationError::class, 'forbidden');
    });
});

it('leaves uncertain declarations review-required before any membership evaluation or insertion', function () {
    CustomerLoginFoundation::account(['display_name' => 'Existing uncertain']);
    $guest = new BookingIdentity((string) Str::uuid(), 'Existing uncertain', null, 'declaration', true);
    $command = mpRequest($this, [$guest]);
    expect(fn () => app(PricePreview::class)->calculate(mpOp($this->account), $command))->toThrow(ApplicationError::class, 'identity_requires_review');
    expect(fn () => app(BookingService::class)->create(mpOp($this->account), $command))->toThrow(ApplicationError::class, 'identity_requires_review');
    expect(DB::table('customers')->where('id', $guest->id)->exists())->toBeFalse()->and(DB::table('bookings')->count())->toBe(0);
});

it('confines trusted membership calls and context issuance to the approved backend collaborators', function () {
    $issuers = $evaluators = [];
    foreach (File::allFiles(app_path()) as $file) {
        $s = File::get($file->getPathname());
        if (str_contains($s, 'BookingMembershipContext::forBooking(')) {
            $issuers[] = str_replace(app_path().'/', '', $file->getPathname());
        }
        if (str_contains($s, '->membershipForBooking(')) {
            $evaluators[] = str_replace(app_path().'/', '', $file->getPathname());
        }
    }
    sort($issuers);
    expect($issuers)->toBe(['Services/BookingService.php', 'Support/Application/Bookings/AdminBookingPreview.php', 'Support/Application/CustomerBooking/PricePreview.php'])
        ->and($evaluators)->toBe(['Support/Bookings/BookingPricing.php']);
});
