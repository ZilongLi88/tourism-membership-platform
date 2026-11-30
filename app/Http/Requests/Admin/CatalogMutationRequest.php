<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApplicationRequest;
use App\Policies\AdminCatalogPolicy;
use App\Support\Services\ExactNumbers;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\Response;
use InvalidArgumentException;

final class CatalogMutationRequest extends ApplicationRequest
{
    public function action(): string
    {
        return (string) $this->route('catalog_action');
    }

    public function authorize(): Response
    {
        return app(AdminCatalogPolicy::class)->authorize($this, $this->action());
    }

    public function rules(): array
    {
        $money = ['nullable', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
            try {
                if (str_starts_with(ExactNumbers::money($value), '-')) {
                    throw new InvalidArgumentException;
                }
            } catch (InvalidArgumentException) {
                $fail('Enter a non-negative NZD amount with at most two decimal places.');
            }
        }];
        // Local minute transport is explicitly Auckland; reject DST gaps and repeated hours.
        $instant = ['required', 'date_format:Y-m-d\TH:i', static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }
            try {
                $at = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, 'Pacific/Auckland');
                if ($at === null || $at->format('Y-m-d\TH:i') !== $value || $at->subHour()->format('Y-m-d\TH:i') === $value || $at->addHour()->format('Y-m-d\TH:i') === $value) {
                    $fail('Choose an unambiguous Auckland time outside the daylight-saving transition.');
                }
            } catch (\Throwable) {
                $fail('Enter a valid Auckland date and time.');
            }
        }];

        return ['operation_key' => ['required', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->action() === 'departure.amend' && ! $this->hasAny(['capacity', 'tour_fee_amount', 'ticket_fee_amount', 'boat_ferry_amount'])) {
                $fail('Supply at least one approved catalog field.');
            }
        }]] + match ($this->action()) {
            'tour.create', 'tour.amend' => ['title' => ['required', 'string', 'max:500'], 'description' => ['nullable', 'string', 'max:20000']],
            'departure.create', 'departure.amend' => ['capacity' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
                'tour_fee_amount' => $money, 'ticket_fee_amount' => $money, 'boat_ferry_amount' => $money]
                + ($this->action() === 'departure.create' ? ['starts_at' => $instant, 'ends_at' => [...$instant, 'after_or_equal:starts_at']] : []),
            'departure.publish' => [],
            'departure.cancel' => ['reason' => ['required', 'string', 'max:2000']],
            default => [],
        };
    }
}
