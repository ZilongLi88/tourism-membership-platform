<?php

namespace App\Http\Requests\Booking;

use App\Http\Requests\ApplicationRequest;
use App\Support\Application\CustomerBooking\EntryIntent;
use Illuminate\Validation\ValidationException;

final class EntryRequest extends ApplicationRequest
{
    protected function prepareForValidation(): void
    {
        if ($id = $this->route('intent')) {
            $intents = app(EntryIntent::class);
            $draft = $intents->get($this, $id, $this->is('member/*') ? 'member' : 'guest');
            if ($intents->committed($draft)) {
                throw ValidationException::withMessages(['booking' => '预订已提交，不能修改旅客资料。']);
            }
            unset($draft['command'], $draft['preview'], $draft['operation_key'], $draft['notice'], $draft['departure_view']);
            $this->session()->setPreviousUrl($intents->path($draft['mode'], $id));
            // An edited declaration must be checked again, including when shape validation fails.
            $draft['state'] = 'editing';
            $draft['people'] = [];
            $intents->save($this, $draft);
        }
    }

    public function authorize(): bool
    {
        // Route middleware enforces Guest/Member ownership; controller checks exact intent binding.
        return true;
    }

    public function rules(): array
    {
        if (! $this->route('intent')) {
            return [];
        }

        return ($this->is('member/*') ? [] : ['name' => ['required', 'string', 'max:512'], 'phone' => ['nullable', 'string', 'max:40']])
            + ['booker_travels' => ['required', 'boolean'], 'travelers' => ['present', 'array', 'max:9'],
                'travelers.*' => ['array:name,phone'], 'travelers.*.name' => ['required', 'string', 'max:512'], 'travelers.*.phone' => ['nullable', 'string', 'max:40']];
    }
}
