<?php

use App\Http\Requests\CustomerRegistrationRequest;
use App\Support\Application\HttpErrors;
use App\Support\Application\Registration\RegistrationValidation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    // These tests must never touch a database or registration service.
    DB::shouldReceive('connection')->never();
});

function registrationUxError(array $data): ValidationException
{
    $request = CustomerRegistrationRequest::create('/register', 'POST', $data);
    $validator = Validator::make($data, $request->rules());
    if ($validator->fails()) {
        return new ValidationException($validator);
    }
    try {
        $request->registrationData();
    } catch (ValidationException $error) {
        return $error;
    }
    throw new RuntimeException('Expected validation failure.');
}

function registrationUxData(array $replace = []): array
{
    return array_replace(['name' => 'Fictional Example', 'phone' => '0211234567', 'date_of_birth' => '1990-12-31', 'email' => null, 'home_address' => null], $replace);
}

it('associates domain failures with fields without leaking input', function (string $field, mixed $value) {
    $error = registrationUxError(registrationUxData([$field => $value]));
    expect(array_keys($error->errors()))->toContain($field)->not->toContain('_form');
    foreach (['zh', 'en'] as $locale) {
        $messages = RegistrationValidation::fields($error, $locale);
        expect($messages[$field][0])->not->toContain((string) $value);
    }
})->with([['phone', '000INVALID'], ['name', '   '], ['home_address', '   ']]);

it('keeps DOB and required rule categories and localizes safe messages', function (array $replace, string $field, string $rule, string $category) {
    $error = registrationUxError(registrationUxData($replace));
    expect($error->validator->failed()[$field])->toHaveKey($rule);
    foreach (['zh', 'en'] as $locale) {
        expect(RegistrationValidation::fields($error, $locale)[$field])->toBe([RegistrationValidation::message($category, $locale)]);
    }
})->with([
    [['date_of_birth' => '2999-01-01'], 'date_of_birth', 'BeforeOrEqual', 'future'],
    [['date_of_birth' => '1990-02-30'], 'date_of_birth', 'DateFormat', 'date'],
    [['date_of_birth' => '31/12/1990'], 'date_of_birth', 'DateFormat', 'date'],
    [['name' => ''], 'name', 'Required', 'required'],
    [['phone' => ''], 'phone', 'Required', 'required'],
    [['date_of_birth' => ''], 'date_of_birth', 'Required', 'required'],
    [['email' => 'invalid'], 'email', 'Email', 'email'],
    [['phone' => str_repeat('2', 65)], 'phone', 'Max', 'phone_length'],
    [['name' => str_repeat('x', 513)], 'name', 'Max', 'name'],
    [['home_address' => str_repeat('x', 1001)], 'home_address', 'Max', 'address'],
    [['email' => str_repeat('x', 256).'@example.invalid'], 'email', 'Max', 'email'],
    [['customer_id' => 'not-accepted'], 'customer_id', 'Prohibited', 'prohibited'],
    [['handoff' => str_repeat('x', 4097)], 'handoff', 'Max', 'handoff'],
]);

it('accepts absent optional values and equivalent supported mobile formats', function () {
    foreach (['0211234567', '+64 21 123 4567'] as $phone) {
        $data = registrationUxData(['phone' => $phone]);
        $request = CustomerRegistrationRequest::create('/register', 'POST', $data);
        expect(Validator::make($data, $request->rules())->passes())->toBeTrue();
        expect($request->registrationData()->phone)->toBe('+64211234567');
    }
});

it('returns localized field errors through the real exception renderer', function (string $locale) {
    $request = Request::create('/register', 'POST');
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('X-Registration-Locale', $locale);
    $request->attributes->set('_application_request_id', 'fictional-reference');
    $response = app(HttpErrors::class)->render(registrationUxError(registrationUxData(['phone' => '000INVALID'])), $request);
    $json = json_decode($response->getContent(), true);
    expect($response->getStatusCode())->toBe(422);
    expect($json['errors'])->toBe(['phone' => [RegistrationValidation::message('phone', $locale)]]);
    expect($response->getContent())->not->toContain('000INVALID');
})->with(['zh', 'en']);

it('preserves localized field errors on the Inertia redirect without submitted data', function () {
    $request = Request::create('/register', 'POST');
    $request->headers->set('X-Inertia', 'true');
    $request->headers->set('X-Registration-Locale', 'en');
    $request->attributes->set('_application_request_id', 'fictional-reference');
    $session = app('session')->driver('array');
    $session->setPreviousUrl('http://localhost/register');
    $request->setLaravelSession($session);
    app('redirect')->setSession($session);
    $response = app(HttpErrors::class)->render(registrationUxError(registrationUxData(['phone' => '000INVALID'])), $request);
    expect($response->getStatusCode())->toBe(303);
    expect($response->getTargetUrl())->toEndWith('/register?locale=en');
    expect($request->session()->get('errors')->first('phone'))->toBe(RegistrationValidation::message('phone', 'en'));
    expect($request->session()->has('_old_input'))->toBeFalse();
});
