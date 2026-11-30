<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TravelSourceType;
use App\Enums\ValidityStatus;
use App\Http\Requests\Admin\MembershipMutationRequest;
use App\Http\Requests\Admin\VipDiscountRequest;
use App\Policies\AdminMembershipPolicy;
use App\Queries\Admin\CustomersRead;
use App\Queries\Admin\MembershipAdminRead;
use App\Services\HistoricalTravelService;
use App\Services\ManualVipGrantService;
use App\Services\MembershipService;
use App\Services\SettingsService;
use App\Support\Application\OperationKeys;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\Commands\HistoricalFact;
use App\Support\Services\JsonObject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final readonly class MembershipAdminController
{
    public function __construct(private AdminMembershipPolicy $policy, private MembershipAdminRead $read, private CustomersRead $customers, private OperationKeys $keys, private Clock $clock) {}

    private function page(Request $request): int
    {
        return (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);
    }

    public function membership(Request $request, string $customer): Response
    {
        $this->policy->viewMembership($request)->authorize();
        $data = $this->snapshot(fn () => $this->read->membership($customer, $this->clock->now(), $this->page($request)));
        $data['operations'] = ['reevaluate' => $this->keys->issue($request, 'admin.reevaluate', $customer), 'grant' => $data['can_first_grant'] ? $this->keys->issue($request, 'admin.grant', $customer) : null];
        foreach ($data['grants']['items'] as &$grant) {
            $grant['operation_key'] = $grant['expired'] ? $this->keys->issue($request, 'admin.expiry', $customer.':'.$grant['id']) : null;
        }

        return Inertia::render('Admin/Membership/Manage', $data);
    }

    public function settings(Request $request): Response
    {
        $this->policy->manageSettings($request)->authorize();
        $vipPage = (int) ($request->validate(['vip_page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['vip_page'] ?? 1);
        $data = $this->snapshot(fn () => [...$this->read->settings($this->clock->now(), $this->page($request)),
            'vip' => $this->read->vipSettings($this->clock->now(), $vipPage)]);
        $data['vip']['operation_key'] = $this->keys->issue($request, 'admin.vip-discount', SettingsService::VIP_KEY);

        return Inertia::render('Admin/Settings/Index', [...$data, 'operation_key' => $this->keys->issue($request, 'admin.setting', 'sun_nzd_value')]);
    }

    public function vipDiscount(VipDiscountRequest $request, SettingsService $settings): RedirectResponse
    {
        $input = $request->validated();
        $operation = $request->operationContext('admin.vip-discount', SettingsService::VIP_KEY, 'admin-vip-discount-v1', new JsonObject((object) ['mode' => $input['mode']]));
        // Initialization is explicitly 10%; the service remains the sole transaction
        // owner and serializes all appends. Completed submissions replay there.
        if ($input['mode'] === 'update' && ! DB::table('system_settings')->where('setting_key', SettingsService::VIP_KEY)->exists()) {
            throw ValidationException::withMessages(['value' => '请先明确初始化 10% 折扣。']);
        }
        $settings->appendVipDiscountVersion($operation, $input['value'], $input['reason']);

        return redirect('/admin/settings', 303)->with('application_status', 'completed');
    }

    public function import(Request $request, string $customer): Response
    {
        $this->policy->importHistory($request)->authorize();

        return Inertia::render('Admin/Membership/Import', ['customer' => $this->customers->identity($customer), 'operation_key' => $this->keys->issue($request, 'admin.import', $customer)]);
    }

    public function correction(Request $request, string $customer, string $fact): Response
    {
        $this->policy->correctHistory($request)->authorize();
        $data = $this->snapshot(fn () => ['customer' => $this->customers->identity($customer), 'fact' => $this->read->fact($customer, $fact)]);

        return Inertia::render('Admin/Membership/Correction', [...$data, 'operation_key' => $this->keys->issue($request, 'admin.correct', $customer.':'.$fact)]);
    }

    public function mutate(MembershipMutationRequest $request, MembershipService $membership, ManualVipGrantService $vip, HistoricalTravelService $history, SettingsService $settings): RedirectResponse
    {
        $action = $request->action();
        $customer = (string) $request->route('customer');
        $fact = (string) $request->route('fact');
        $grant = (string) $request->route('grant');
        if ($action !== 'setting') {
            $this->customers->identity($customer);
        }
        if ($action === 'correct') {
            $this->read->fact($customer, $fact);
        }
        if ($action === 'expiry') {
            abort_unless(DB::table('manual_vip_grants')->where('customer_id', $customer)->where('id', $grant)->exists(), 404);
        }
        $target = match ($action) {
            'setting' => 'sun_nzd_value','correct' => $customer.':'.$fact,'expiry' => $customer.':'.$grant,default => $customer
        };
        $operation = $request->operationContext('admin.'.$action, $target, 'a6-admin-v1', new JsonObject((object) []));
        $input = $request->validated();
        match ($action) {
            'grant' => $vip->grant($operation, $customer, BusinessDate::parse($input['start_date']), $input['reason'], $input['historical_evidence']),
            'reevaluate' => $membership->reevaluateCustomer($operation, $customer, $input['reason']),
            'expiry' => $vip->evaluateExpiry($operation, $grant),
            'setting' => $settings->appendSunValueVersion($operation, $input['value'], $input['reason']),
            'import' => $history->importVerifiedFacts($operation, $customer, array_map(fn (array $f) => new HistoricalFact($f['source_namespace'], $f['record_id'], BusinessDate::parse($f['travel_date']), TravelSourceType::from($f['source_type']), $f['evidence'], $f['participant_id'] ?? null), $input['facts']), $input['reason']),
            'correct' => $history->correctCanonicalFact($operation, $fact, BusinessDate::parse($input['travel_date']), $input['participant_id'] ?? null, ValidityStatus::from($input['validity_status']), $input['evidence'], $input['reason']),
            default => abort(404),
        };
        $destination = match ($action) {
            'setting' => '/admin/settings','correct' => '/admin/customers/'.$customer.'/history/'.$fact.'/edit','import' => '/admin/customers/'.$customer.'/travel',default => '/admin/customers/'.$customer.'/membership/manage'
        };

        return redirect($destination, 303)->with('application_status', 'completed');
    }

    /** @return array<string,mixed> */
    private function snapshot(callable $read): array
    {
        return DB::transaction(function () use ($read): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read();
        });
    }
}
