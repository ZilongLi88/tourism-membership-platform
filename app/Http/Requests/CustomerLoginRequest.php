<?php

namespace App\Http\Requests;

use App\Support\Authentication\IdentityName;
use App\Support\Services\BusinessDate;
use Closure;
use InvalidArgumentException;

final class CustomerLoginRequest extends ApplicationRequest
{
    public function authorize(): bool
    {
        return true; // Existing sessions are isolated by CustomerLoginEntry.
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            try {
                $this->merge(['name' => IdentityName::normalize($this->input('name'))]);
            } catch (InvalidArgumentException) {
                // Report a transport error without querying identities.
            }
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:512', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }
                try {
                    IdentityName::normalize($value);
                } catch (InvalidArgumentException) {
                    $fail('Please check the name.');
                }
            }],
            'date_of_birth' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }
                try {
                    BusinessDate::parse($value);
                } catch (InvalidArgumentException) {
                    $fail('Use a valid date in YYYY-MM-DD format.');
                }
            }],
            'password' => ['required', 'string'],
        ];
    }
}
