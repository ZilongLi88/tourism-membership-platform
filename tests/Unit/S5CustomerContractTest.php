<?php

use App\Services\ActivityService;
use App\Services\CustomerService;
use App\Support\Customers\RegistrationData;
use App\Support\Customers\RegistrationIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses()->group('s5-customer');

it('exposes exactly the three approved CustomerService operations without later workflows', function () {
    $methods = array_map(fn ($m) => $m->name, array_filter((new ReflectionClass(CustomerService::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn ($m) => ! $m->isConstructor()));
    sort($methods);
    expect($methods)->toBe(['registerNew', 'registerVerifiedGuest', 'updateProfile']);
    // S8 Phase C adds bounded staff cancellation; unrelated capabilities remain excluded.
    expect(method_exists(ActivityService::class, 'confirmRegistration'))->toBeTrue();
    expect(method_exists(ActivityService::class, 'cancelRegistration'))->toBeTrue();
});

it('binds registration intent to normalized nonsecret fields while preserving duplicate identity support', function () {
    $data = new RegistrationData("  Jose\u{0301}  ", '021 123 4567', '1958-12-04');
    expect($data->name)->toBe('José')->and($data->phone)->toBe('+64211234567')
        ->and($data->email)->toBeNull()->and($data->homeAddress)->toBeNull();
    $id = (string) Str::uuid();
    $expiry = CarbonImmutable::parse('2026-10-01');
    $one = new RegistrationIdentity($id, $data, 'completed-review', $expiry);
    $two = new RegistrationIdentity($id, new RegistrationData('José', '+64211234567', '1958-12-04'), 'completed-review', $expiry);
    expect($one->contextDigest())->toBe($two->contextDigest());
    expect(fn () => new RegistrationIdentity($id, $data, '', $expiry))->toThrow(InvalidArgumentException::class);
});
