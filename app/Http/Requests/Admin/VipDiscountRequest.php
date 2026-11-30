<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminMembershipPolicy;
use App\Support\Services\PricingSettingInput;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class VipDiscountRequest extends ApplicationRequest
{
    public function authorize(): Response
    {
        return app(AdminMembershipPolicy::class)->manageSettings($this);
    }

    public function rules(): array
    {
        return [
            'operation_key' => ['required', 'uuid'],
            'mode' => ['required', Rule::in(['initialize', 'update'])],
            'confirmed' => ['required', 'accepted'],
            'reason' => ['required', 'string', 'max:2000'],
            'value' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    $percentage = PricingSettingInput::vip($value);
                    if ($this->input('mode') === 'initialize' && $percentage !== '10.000000') {
                        $fail('初始 VIP 团费折扣必须为 10.0%。');
                    }
                } catch (InvalidArgumentException) {
                    $fail('请输入 0 至 100 的折扣百分比，最多一位小数。');
                }
            }],
        ];
    }
}
