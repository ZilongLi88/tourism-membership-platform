<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminBookingCreatePolicy;
use Illuminate\Auth\Access\Response;

final class BookingCreateRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(AdminBookingCreatePolicy::class)->create($this);
    }

    public function rules(): array
    {
        return ['intent' => ['required', 'uuid'], 'operation_key' => ['required', 'uuid']] + ($this->routeIs('admin.bookings.preview') ? [
            'departure' => ['required', 'uuid'], 'people' => ['required', 'array', 'min:1', 'max:10'],
            'people.*' => ['required', 'array:selection,name,phone,evidence,traveler'],
            'people.*.selection' => ['nullable', 'uuid'], 'people.*.name' => ['nullable', 'string', 'max:512'],
            'people.*.phone' => ['nullable', 'string', 'max:40'], 'people.*.evidence' => ['nullable', 'string', 'max:2000'],
            'people.*.traveler' => ['required', 'boolean'],
        ] : ['reviewed_pricing_fingerprint' => ['required', 'string', 'regex:/\Apricing-review-v1:[a-f0-9]{64}\z/D']]);
    }
}
