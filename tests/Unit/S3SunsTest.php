<?php

use App\Services\LittleSunService;
use App\Support\Services\ExactNumbers;
use App\Support\Suns\Redemption;
use App\Support\Suns\ReturnDecision;
use Illuminate\Support\Str;

uses()->group('services', 's3');

it('rejects nonwhole nonpositive and out-of-range Sun instructions', function ($quantity) {
    $id = (string) Str::uuid();
    expect(fn () => new Redemption($id, $id, 'source', [$id => $quantity], 'evidence'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new ReturnDecision($id, $quantity, $id, 'reason'))->toThrow(InvalidArgumentException::class);
})->with([1.5, '1.5', 'NaN', 'Infinity', 0, -1, '2147483648']);

it('preserves exact integer quantities six-place values and per-allocation rounding', function () {
    $id = (string) Str::uuid();
    $command = new Redemption($id, $id, 'source', [$id => '3'], 'evidence');
    expect($command->quantity)->toBe(3)->and($command->allocations[$id])->toBe(3);
    expect(ExactNumbers::allocationAmount(3, '0.335000'))->toBe('1.01');
    expect(ExactNumbers::allocationAmount(1, '0.000001'))->toBe('0.00');
    expect(fn () => ExactNumbers::sunValue(0.335))->toThrow(InvalidArgumentException::class);
    expect(fn () => new Redemption($id, $id, 'source', [$id => 2147483647, (string) Str::uuid() => 1], 'evidence'))->toThrow(InvalidArgumentException::class);
});

it('exposes the approved S3 operations and S7 daily Own collaborator without adjustments or later workflow APIs', function () {
    $methods = array_map(fn ($m) => $m->name, array_filter((new ReflectionClass(LittleSunService::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($m) => ! $m->isConstructor()));
    sort($methods);
    expect($methods)->toBe(['balance', 'postOwnDayInTransaction', 'postOwnInTransaction', 'postReferralInTransaction', 'redeemInTransaction', 'returnSuns']);
    // S6/S7 and S8 Phase A catalog are approved; unrelated workflow gates stay closed.
    foreach (['WalletService'] as $class) {
        expect(class_exists('App\\Services\\'.$class))->toBeFalse();
    }
});
