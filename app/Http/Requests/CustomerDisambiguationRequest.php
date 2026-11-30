<?php

namespace App\Http\Requests;

final class CustomerDisambiguationRequest extends ApplicationRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Missing/tampered handles receive the same generic credential refusal in the flow adapter.
        return ['continuation' => ['nullable', 'string', 'max:128'],
            'phone' => ['nullable', 'string', 'max:64'], 'password' => ['required', 'string']];
    }
}
