<?php

namespace App\Http\Requests;

use App\Support\Application\Authentication\OperatorLoginInput;

final class OperatorLoginRequest extends ApplicationRequest
{
    public function authorize(): bool
    {
        return true; // OperatorLoginEntry handles existing sessions, not submitted role flags.
    }

    protected function prepareForValidation(): void
    {
        $email = OperatorLoginInput::email($this->input('email'));
        if ($email !== null) {
            $this->merge(['email' => $email]);
        }
    }

    public function rules(): array
    {
        return ['email' => ['required', 'string', 'max:255', 'email:filter'], 'password' => ['required', 'string']];
    }
}
