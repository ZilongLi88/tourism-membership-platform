<?php

namespace App\Http\Requests;

use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Customers\RegistrationData;
use App\Support\Services\BusinessDate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CustomerRegistrationRequest extends ApplicationRequest
{
    public function authorize(): bool
    {
        return true; // RegistrationEntry owns the session/portal boundary.
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:512'],
            'phone' => ['required', 'string', 'max:64'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Pacific/Auckland')->toDateString()],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'home_address' => ['nullable', 'string', 'max:1000'],
            'handoff' => ['nullable', 'string', 'max:4096'],
            'customer_id' => ['prohibited'], 'auth_account_id' => ['prohibited'],
        ];
    }

    public function registrationData(): RegistrationData
    {
        // Reuse domain validators, preserving their exact acceptance rules and field association.
        $checks = [
            'name' => fn () => IdentityName::normalize($this->string('name')->toString()),
            'phone' => function (): void {
                if (! PhoneNumber::parse($this->string('phone')->toString())->supportsPhaseOneOtp) {
                    throw new InvalidArgumentException;
                }
            },
            'date_of_birth' => fn () => BusinessDate::parse($this->string('date_of_birth')->toString()),
            'email' => fn () => RegistrationData::email($this->input('email')),
            'home_address' => fn () => RegistrationData::address($this->input('home_address')),
        ];
        $errors = [];
        foreach ($checks as $field => $check) {
            try {
                $check();
            } catch (InvalidArgumentException) {
                $errors[$field] = 'Invalid registration field.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        try {
            return new RegistrationData($this->string('name')->toString(), $this->string('phone')->toString(),
                $this->string('date_of_birth')->toString(), $this->input('email'), $this->input('home_address'));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['_form' => 'Please check the registration details and use a New Zealand mobile number.']);
        }
    }
}
