<?php

namespace App\Http\Requests\Member;

use App\Http\Requests\ApplicationRequest;
use App\Policies\MemberActivityPolicy;
use Illuminate\Auth\Access\Response;

final class ActivityConfirmationRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(MemberActivityPolicy::class)->confirm($this);
    }

    public function rules(): array
    {
        return ['operation_key' => ['required', 'uuid']];
    }
}
