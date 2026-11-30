<?php

namespace App\Http\Requests;

use App\Support\Authentication\IdentityName;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CustomerRecoveryRequest extends ApplicationRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:512'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Pacific/Auckland')->toDateString()],
            'customer_id' => ['prohibited'], 'auth_account_id' => ['prohibited'], 'phone' => ['prohibited']];
    }

    public function identityName(): string
    {
        try {
            return IdentityName::normalize($this->string('name')->toString());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['name' => 'Please check your name.']);
        }
    }
}
