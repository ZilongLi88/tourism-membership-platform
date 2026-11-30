<?php

namespace App\Http\Controllers\Admin;

use App\Policies\AdminCustomerPolicy;
use App\Queries\Admin\CustomerHistoryRead;
use App\Queries\Admin\CustomersRead;
use App\Support\Application\HttpOperationContext;
use App\Support\Authentication\IdentityName;
use App\Support\Authentication\PhoneNumber;
use App\Support\Services\Clock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final readonly class CustomerReadController
{
    public function __construct(private AdminCustomerPolicy $policy, private CustomersRead $customers, private CustomerHistoryRead $history, private HttpOperationContext $context, private Clock $clock) {}

    public function index(Request $request): Response
    {
        $this->policy->viewAny($request)->authorize();
        $input = $request->validate(['customer_id' => ['nullable', 'uuid'], 'missing' => ['nullable', Rule::in(['dob', 'phone'])], 'phone_verification' => ['nullable', Rule::in(['verified', 'unverified'])], 'name' => ['nullable', 'string', 'max:512'], 'phone' => ['nullable', 'string', 'max:40'], 'date_of_birth' => ['nullable', 'date_format:Y-m-d'],
            'registration' => ['nullable', Rule::in(['guest', 'registered'])], 'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
            'account' => ['nullable', Rule::in(['missing', 'enabled', 'disabled'])], 'sort' => ['nullable', Rule::in(['name', 'registered'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']]);
        $input = array_filter($input, fn ($v) => $v !== null && $v !== '');
        foreach (['name', 'phone'] as $field) {
            if (! isset($input[$field])) {
                continue;
            }
            try {
                $input[$field] = $field === 'name' ? IdentityName::normalize($input[$field]) : PhoneNumber::parse($input[$field])->e164;
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([$field => 'Enter a valid exact search value.']);
            }
        }

        return $this->snapshot(fn () => Inertia::render('Admin/Customers/Index', ['customers' => $this->customers->page($input, $this->clock->now()), 'filters' => (object) array_diff_key($input, array_flip(['page', 'per_page']))]));
    }

    public function show(Request $request, string $customer): Response
    {
        $this->policy->view($request)->authorize();

        return $this->snapshot(fn () => Inertia::render('Admin/Customers/Show', $this->customers->detail($customer, $this->context->actor($request), $this->clock->now())));
    }

    public function history(Request $request, string $customer, string $section): Response
    {
        $this->policy->viewHistory($request)->authorize();
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']]);

        return $this->snapshot(fn () => Inertia::render('Admin/Customers/History', ['customer' => $this->customers->identity($customer), 'section' => $section,
            'history' => $this->history->page($customer, $section, (int) ($input['per_page'] ?? 20), (int) ($input['page'] ?? 1))]));
    }

    public function record(Request $request, string $customer, string $record, string $section): Response
    {
        $this->policy->viewHistory($request)->authorize();

        return $this->snapshot(fn () => Inertia::render('Admin/Customers/Record', ['customer' => $this->customers->identity($customer), 'section' => $section,
            ...$this->history->detail($customer, $section, $record, $this->context->actor($request))]));
    }

    private function snapshot(callable $read): Response
    {
        return DB::transaction(function () use ($read): Response {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }
}
