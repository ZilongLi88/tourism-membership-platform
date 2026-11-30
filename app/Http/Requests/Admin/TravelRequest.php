<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminTravelPolicy;
use Illuminate\Auth\Access\Response;

final class TravelRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(AdminTravelPolicy::class)->authorize($this, (string) $this->route('travel_action'));
    }

    public function rules(): array
    {
        $instant = ['string', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{6})?[+-]\d{2}:\d{2}$/D'];

        return ['operation_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:2000']] + match ($this->route('travel_action')) {
            'start' => ['started_at' => ['required', ...$instant], 'source' => ['required', 'string', 'max:512']],
            'attendance' => ['attendance' => ['required', 'in:Travelled,NoShow'], 'dates' => ['present', 'array', 'max:366'],
                'dates.*' => ['required', 'date_format:Y-m-d', 'distinct'], 'source' => ['required', 'string', 'max:512'],
                'completed_at' => ['nullable', ...$instant]],
            'correct' => ['date' => ['required', 'date_format:Y-m-d'], 'validity' => ['required', 'in:Valid,Invalid'], 'evidence' => ['required', 'string', 'max:2000']],
            default => [],
        };
    }
}
