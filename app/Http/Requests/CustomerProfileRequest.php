<?php

namespace App\Http\Requests;

final class CustomerProfileRequest extends ApplicationRequest
{
    public function authorize(): bool
    {
        return $this->principal()->portal() === 'member';
    }

    public function rules(): array
    {
        return ['name' => ['sometimes', 'required', 'string', 'max:512'],
            'phone' => ['sometimes', 'required', 'string', 'max:64'],
            'date_of_birth' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:'.now('Pacific/Auckland')->toDateString()],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'home_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'current_password' => ['nullable', 'string', 'max:1024'], 'operation_key' => ['required', 'string']];
    }
}
