<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminActivityPolicy;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\Response;

final class ActivityMutationRequest extends ApplicationRequest
{
    public function action(): string
    {
        return (string) $this->route('activity_action');
    }

    public function authorize(): Response
    {
        return app(AdminActivityPolicy::class)->authorize($this, $this->action());
    }

    public function rules(): array
    {
        $instant = ['date_format:Y-m-d\TH:i', static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }
            try {
                $at = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, 'Pacific/Auckland');
                if ($at === null || $at->format('Y-m-d\TH:i') !== $value || $at->subHour()->format('Y-m-d\TH:i') === $value || $at->addHour()->format('Y-m-d\TH:i') === $value) {
                    $fail('请选择无夏令时歧义的奥克兰时间。');
                }
            } catch (\Throwable) {
                $fail('请输入有效的奥克兰日期时间。');
            }
        }];

        return ['operation_key' => ['required', 'uuid']] + match ($this->action()) {
            'create','amend' => ['title' => ['required', 'string', 'max:500'], 'description' => ['nullable', 'string', 'max:20000'],
                'location' => ['nullable', 'string', 'max:1000'], 'capacity' => ['required', 'integer', 'min:0', 'max:2147483647'],
                'starts_at' => ['required', ...$instant], 'ends_at' => ['nullable', ...$instant, 'after_or_equal:starts_at']]
                + ($this->action() === 'amend' ? ['reason' => ['required', 'string', 'max:2000']] : []),
            'archive','cancel' => ['reason' => ['required', 'string', 'max:2000']],
            default => [],
        };
    }
}
