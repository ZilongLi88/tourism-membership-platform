<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminReviewPolicy;
use App\Support\Customers\RegistrationData;
use Illuminate\Auth\Access\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class IdentityReviewRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return $this->route('review_kind') === 'enrollment' ? app(AdminReviewPolicy::class)->issueEnrollment($this) : app(AdminReviewPolicy::class)->authorizeRecovery($this);
    }

    public function rules(): array
    {
        $rules = ['operation_key' => ['required', 'uuid'], 'method' => ['required', 'string', 'max:500'], 'evidence_reference' => ['required', 'string', 'max:1000'], 'reason' => ['required', 'string', 'max:1000'], 'confirmed' => ['accepted']];

        return $rules + ($this->route('review_kind') === 'enrollment' ? [
            'name' => ['required', 'string', 'max:512'], 'phone' => ['required', 'string', 'max:64'], 'date_of_birth' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Pacific/Auckland')->toDateString()],
            'email' => ['nullable', 'string', 'email', 'max:255'], 'home_address' => ['nullable', 'string', 'max:1000'],
        ] : ['pairing_reference' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D']]);
    }

    public function registrationData(): RegistrationData
    {
        try {
            return new RegistrationData($this->string('name')->toString(), $this->string('phone')->toString(), $this->string('date_of_birth')->toString(), $this->input('email'), $this->input('home_address'));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['_form' => 'Please check the reviewed profile and use a supported NZ mobile number.']);
        }
    }
}
