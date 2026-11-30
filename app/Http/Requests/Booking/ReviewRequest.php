<?php

namespace App\Http\Requests\Booking;

use App\Http\Requests\ApplicationRequest;
use App\Support\Application\CustomerBooking\EntryIntent;

final class ReviewRequest extends ApplicationRequest
{
    protected function prepareForValidation(): void
    {
        $d = app(EntryIntent::class)->get($this, $this->route('intent'), $this->is('member/*') ? 'member' : 'guest');
        $this->session()->setPreviousUrl(app(EntryIntent::class)->path($d['mode'], $d['id']).'/review');
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->routeIs('*.confirm') ? ['operation_key' => ['required', 'uuid'], 'reviewedPricingFingerprint' => ['required', 'string', 'regex:/\Apricing-review-v1:[a-f0-9]{64}\z/D'], 'confirmed' => ['required', 'accepted']] : [];
    }
}
