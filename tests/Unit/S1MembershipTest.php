<?php

use App\Services\GuestMatchingService;
use App\Services\HistoricalTravelService;
use App\Services\ManualVipGrantService;
use App\Services\MembershipService;
use App\Services\NotificationService;
use App\Services\SettingsService;
use App\Support\Membership\GrantEvidence;
use App\Support\Membership\MembershipEvidence;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Database\PostgresConnection;

uses()->group('services', 's1');

beforeEach(function () {
    $connection = new PostgresConnection(fn () => throw new LogicException('Pure evaluation must not query PostgreSQL.'));
    $this->membership = new MembershipService(new ServiceEvidence($connection, new AuditWriter), new PostgresLocks, new ServiceAccess, new NotificationService);
});

it('uses Auckland calendar boundaries with month-end and leap-year clamping', function (string $instant, string $day, string $lower) {
    $result = $this->membership->evaluateAt(new MembershipEvidence([$lower, $day, $day], [$day, $day]), CarbonImmutable::parse($instant));
    expect($result->date->value)->toBe($day)->and($result->lower->value)->toBe($lower)
        ->and($result->actualDays)->toBe(1)->and($result->bonusDays)->toBe(2)->and($result->level)->toBe('Normal');
})->with([
    ['2024-02-28T11:00:00Z', '2024-02-29', '2023-02-28'],
    ['2025-02-27T11:00:00Z', '2025-02-28', '2024-02-28'],
    ['2026-03-30T11:00:00Z', '2026-03-31', '2025-03-31'],
    ['2026-09-26T12:00:00Z', '2026-09-27', '2025-09-27'],
    ['2026-09-26T11:59:59Z', '2026-09-26', '2025-09-26'],
]);

it('qualifies at exactly twelve using distinct actual dates plus additive bonus facts', function () {
    $dates = array_map(fn ($day) => sprintf('2026-09-%02d', $day), range(1, 11));
    $at = CarbonImmutable::parse('2026-09-15T00:00Z');
    expect($this->membership->evaluateAt(new MembershipEvidence([...$dates, $dates[0]], []), $at)->level)->toBe('Normal');
    $qualified = $this->membership->evaluateAt(new MembershipEvidence($dates, [$dates[0]]), $at);
    expect($qualified->level)->toBe('VIP')->and($qualified->actualDays)->toBe(11)->and($qualified->bonusDays)->toBe(1);
});

it('checks next-day authorization and withdrawal with exclusive scheduled expiry', function () {
    $authorized = CarbonImmutable::parse('2026-09-15T01:00Z');
    $start = CarbonImmutable::parse('2026-09-14T12:00Z');
    $expiry = CarbonImmutable::parse('2027-09-14T12:00Z');
    $grant = new GrantEvidence('grant', $authorized, $start, $expiry, null);
    foreach ([[$authorized->subSecond(), 'Normal'], [$authorized, 'Normal'], [$authorized->addDay(), 'VIP'], [$expiry->subSecond(), 'VIP'], [$expiry, 'Normal']] as [$at, $level]) {
        expect($this->membership->evaluateAt(new MembershipEvidence([], [], [$grant]), $at)->level)->toBe($level);
    }
    $future = new GrantEvidence('future', $authorized, $authorized->addDay(), $expiry, null);
    expect($this->membership->evaluateAt(new MembershipEvidence([], [], [$future]), $authorized)->level)->toBe('Normal');
    $revoked = new GrantEvidence('revoked', $authorized, $start, $expiry, $authorized->addDay());
    expect($this->membership->evaluateAt(new MembershipEvidence([], [], [$revoked]), $authorized->addDay())->level)->toBe('VIP');
    expect(fn () => $this->membership->evaluateAt(new MembershipEvidence([], [], [$grant, $grant]), $authorized->addDay()))->toThrow(ApplicationError::class, 'membership_evidence_requires_review');
});

it('preserves the twelve S1 operations plus approved proof dated evaluation joined correction and A7/A8 pricing integration', function () {
    $inventory = [
        MembershipService::class => ['evaluateAt', 'recordChangeInTransaction', 'reevaluateCustomer', 'membershipAtDate', 'membershipForBooking', 'recordDailyInTransaction'],
        SettingsService::class => ['effectiveSunValue', 'appendSunValueVersion', 'appendVipDiscountVersion', 'effectiveVipDiscount', 'lockVipDiscount', 'vipPercentage'],
        GuestMatchingService::class => ['reviewCandidates', 'approveLink', 'validateApprovalInTransaction', 'approveRegistration', 'validateRegistrationInTransaction'],
        ManualVipGrantService::class => ['grant', 'evaluateExpiry'],
        HistoricalTravelService::class => ['importVerifiedFacts', 'correctCanonicalFact', 'correctCanonicalFactInTransaction'],
    ];
    $total = 0;
    foreach ($inventory as $class => $expected) {
        $actual = array_map(fn ($method) => $method->name, array_filter((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($method) => ! $method->isConstructor()));
        sort($actual);
        sort($expected);
        expect($actual)->toBe($expected);
        $total += count($actual);
    }
    // Original operations plus approved S5 identity proof and S7 dated evaluation/joined correction and A7 VIP pricing / A8 scoped membership collaborators.
    expect($total)->toBe(22);
    // S6/S7 and S8 Phase A catalog are approved; unrelated workflow gates stay closed.
    foreach (['WalletService'] as $later) {
        expect(class_exists('App\\Services\\'.$later))->toBeFalse();
    }
});
