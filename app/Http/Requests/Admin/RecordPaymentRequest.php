<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminPaymentPolicy;
use Illuminate\Auth\Access\Response;

final class RecordPaymentRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(AdminPaymentPolicy::class)->authorize($this, 'record');
    }

    public function rules(): array
    {
        return [
            'operation_key' => ['required', 'uuid'],
            'amount' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?$/D', 'not_in:0,0.0,0.00'],
            'payer' => ['required', 'string', 'max:500'],
            'bank_transaction' => ['required', 'string', 'max:100'],
            'bank_reference' => ['nullable', 'string', 'max:500'],
            'evidence' => ['required', 'string', 'max:1500'],
            'received_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
        ];
    }
}
