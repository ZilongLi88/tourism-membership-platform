<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminRefundPolicy;
use Illuminate\Auth\Access\Response;

final class RefundRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(AdminRefundPolicy::class)->authorize($this, (string) $this->route('refund_action'));
    }

    public function rules(): array
    {
        $money = ['string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?$/D'];
        if ($this->route('refund_action') === 'authorize') {
            return ['operation_key' => ['required', 'uuid'], 'amount' => ['required', ...$money],
                'decision_reference' => ['required', 'string', 'max:100'], 'reason' => ['required', 'string', 'max:2000'],
                'evidence' => ['required', 'string', 'max:2000']];
        }

        return ['operation_key' => ['required', 'uuid'], 'status' => ['required', 'in:Succeeded,Failed,NeedsReview'],
            'amount' => ['required_if:status,Succeeded', 'nullable', ...$money],
            'bank_transaction' => ['required_if:status,Succeeded', 'nullable', 'string', 'max:100'],
            'executed_at' => ['required_if:status,Succeeded', 'nullable', 'string', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{6})?[+-]\d{2}:\d{2}$/D'],
            'evidence' => ['required', 'string', 'max:2000']];
    }
}
