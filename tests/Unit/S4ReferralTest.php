<?php

use App\Services\ReferralService;
use App\Support\Referrals\ReferralActivation;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;

uses()->group('services', 's4');

it('applies a date-only inclusive activation cutoff', function (string $date, bool $expected) {
    $activation = new ReferralActivation(true, BusinessDate::parse('2026-10-01'), 'approval');
    expect($activation->allows(BusinessDate::parse($date)))->toBe($expected);
})->with([['2026-09-30', false], ['2026-10-01', true], ['2026-10-02', true]]);

it('fails closed without trusted approval or an activation boundary', function () {
    foreach ([new ReferralActivation(null, null, null), new ReferralActivation(true, null, 'approval'), new ReferralActivation(true, BusinessDate::parse('2026-10-01'), null)] as $activation) {
        expect(fn () => $activation->allows(BusinessDate::parse('2026-10-02')))->toThrow(ApplicationError::class);
    }
});

it('preserves the five referral operations plus the approved S6 transaction join without adding referral operations', function () {
    $methods = array_map(fn ($m) => $m->name, array_filter((new ReflectionClass(ReferralService::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($m) => ! $m->isConstructor()));
    sort($methods);
    // S6 readiness review §7/C03 approves joining establishment to the Booking-owned transaction.
    expect($methods)->toBe(['appendCorrection', 'establish', 'establishInTransaction', 'recordFirstEvidenceInTransaction', 'settleInTransaction', 'validateContinuityInTransaction']);
    // S6/S7 and S8 Phase A catalog are approved; unrelated workflow gates stay closed.
    foreach (['CustomerRegistrationService'] as $class) {
        expect(class_exists('App\\Services\\'.$class))->toBeFalse();
    }
});
