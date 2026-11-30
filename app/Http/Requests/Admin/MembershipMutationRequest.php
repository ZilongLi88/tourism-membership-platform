<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminMembershipPolicy;
use App\Support\Services\PricingSettingInput;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class MembershipMutationRequest extends ApplicationRequest
{
    public function action(): string
    {
        return (string) $this->route('admin_action');
    }

    public function authorize(): bool|Response
    {
        $policy = app(AdminMembershipPolicy::class);

        return match ($this->action()) {
            'grant','expiry' => $policy->manageManualVip($this),
            'reevaluate' => $policy->reevaluateMembership($this),
            'import' => $policy->importHistory($this),
            'correct' => $policy->correctHistory($this),
            'setting' => $policy->manageSettings($this),
            default => false,
        };
    }

    public function rules(): array
    {
        $base = ['operation_key' => ['required', 'string', 'uuid']];
        $reason = ['reason' => ['required', 'string', 'max:2000']];
        $date = ['required', 'date_format:Y-m-d'];

        return $base + match ($this->action()) {
            'grant' => $reason + ['start_date' => $date, 'historical_evidence' => ['required', 'string', 'max:2000']],
            'reevaluate' => $reason,
            'expiry' => [],
            'setting' => $reason + ['value' => ['required', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    PricingSettingInput::sun($value);
                } catch (InvalidArgumentException) {
                    $fail('请输入 NZ$0.01 至 NZ$10.00 的单位值，最多两位小数。');
                }
            }]],
            'import' => $reason + ['facts' => ['required', 'array', 'min:1', 'max:500'], 'facts.*' => ['required', 'array:source_namespace,record_id,travel_date,source_type,evidence,participant_id'],
                'facts.*.source_namespace' => ['required', 'string', 'max:256'], 'facts.*.record_id' => ['required', 'string', 'max:256'],
                'facts.*.travel_date' => $date, 'facts.*.source_type' => ['required', Rule::in(['historical_import', 'manual_verified_history'])],
                'facts.*.evidence' => ['required', 'string', 'max:2000'], 'facts.*.participant_id' => ['nullable', 'uuid']],
            'correct' => $reason + ['travel_date' => $date, 'participant_id' => ['nullable', 'uuid'], 'validity_status' => ['required', Rule::in(['Valid', 'Invalid'])], 'evidence' => ['required', 'string', 'max:2000']],
            default => [],
        };
    }
}
