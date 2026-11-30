<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminBookingPolicy;
use Illuminate\Auth\Access\Response;

final class BookingLifecycleRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(AdminBookingPolicy::class)->authorize($this, (string) $this->route('booking_action'));
    }

    public function rules(): array
    {
        return ['operation_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:2000']];
    }
}
