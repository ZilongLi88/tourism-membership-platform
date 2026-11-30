<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\ActivityMutationRequest;
use App\Policies\AdminActivityPolicy;
use App\Queries\Admin\ActivityRead;
use App\Services\ActivityService;
use App\Support\Application\OperationKeys;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Ramsey\Uuid\Uuid;

final readonly class ActivityController
{
    public function __construct(private AdminActivityPolicy $policy, private ActivityRead $read, private OperationKeys $keys, private Clock $clock) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $v = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'status' => ['nullable', 'in:Draft,Published,Archived,Cancelled'], 'per_page' => ['sometimes', 'integer', 'in:20']]);

        return Inertia::render('Admin/Activities/Index', ['records' => $this->read->page((int) ($v['page'] ?? 1), $v['status'] ?? ''), 'status' => $v['status'] ?? '']);
    }

    public function show(Request $request): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $data = DB::transaction(function () use ($request): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $a = $this->read->source((string) $request->route('activity'));

            return ['activity' => $this->read->item($a), 'roster' => $this->read->roster($a->id, $this->page($request)), 'history' => $this->read->history($a->id), 'before_start' => CarbonImmutable::parse($a->starts_at) > $this->clock->now()];
        });
        $request->session()->setPreviousUrl($request->url());

        return Inertia::render('Admin/Activities/Show', $data);
    }

    public function customers(Request $request): Response
    {
        $this->policy->authorize($request, 'confirm')->authorize();
        $search = $request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? '';
        $a = $this->read->source((string) $request->route('activity'));

        return Inertia::render('Admin/Activities/Customers', ['activity' => $this->read->item($a), 'search' => $search, 'records' => $this->read->customers($a->id, $search, $this->page($request))]);
    }

    public function form(Request $request): Response
    {
        $action = (string) $request->route('activity_action');
        $this->policy->authorize($request, $action)->authorize();
        $id = $request->route('activity');
        $a = $id === null ? null : $this->read->source($id);
        $registration = $request->route('registration');
        $r = $registration === null ? null : $this->read->registration((string) $id, $registration);
        $customer = $request->route('customer') ?? $r?->customer_id;
        $key = $this->keys->issue($request, 'activity.'.$action, $this->target($request));
        if ($action === 'amend') {
            $request->session()->put('activity_expected.'.$key, (array) $this->read->expected($a));
        }
        $request->session()->setPreviousUrl($request->url());

        return Inertia::render('Admin/Activities/Form', ['action' => $action, 'activity' => $a === null ? null : $this->read->item($a),
            'customer' => $customer === null ? null : $this->read->customer($customer, $this->clock->now()), 'registration_id' => $registration, 'operation_key' => $key]);
    }

    public function mutate(ActivityMutationRequest $request, ActivityService $service): RedirectResponse
    {
        $action = $request->action();
        $id = $request->route('activity');
        if ($id !== null) {
            $this->read->source($id);
        }
        if ($request->route('registration') !== null) {
            $this->read->registration((string) $id, $request->route('registration'));
        }
        $operation = $request->operationContext('activity.'.$action, $this->target($request), 'a11-activity-v1', new JsonObject((object) []));
        $input = $request->validated();
        if ($action === 'create') {
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'activity:'.$operation->operationKey)->toString();
        }
        $expected = $action === 'amend' ? $request->session()->get('activity_expected.'.$input['operation_key']) : null;
        if ($action === 'amend' && ! is_array($expected)) {
            throw ValidationException::withMessages(['operation_key' => '请重新打开修改表单。']);
        }
        $fields = [];
        if (in_array($action, ['create', 'amend'], true)) {
            $fields = ['title' => $input['title'], 'description' => $input['description'] ?? null, 'location' => $input['location'] ?? null, 'capacity' => (int) $input['capacity']];
            foreach (['starts_at', 'ends_at'] as $f) {
                $value = $input[$f] ?? null;
                // Preserve original seconds/microseconds for an unchanged minute-display value.
                $old = $expected[$f] ?? null;
                $fields[$f] = $value === null ? null : ($old !== null && CarbonImmutable::parse($old)->setTimezone('Pacific/Auckland')->format('Y-m-d\TH:i') === $value
                    ? CarbonImmutable::parse($old) : CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, 'Pacific/Auckland'));
            }
        }
        try {
            match ($action) {
                'create' => $service->createActivity($operation, (string) $id, $fields),
                'amend' => $service->amendActivity($operation, (string) $id, $fields, new JsonObject((object) $expected), $input['reason']),
                'publish' => $service->publishActivity($operation, (string) $id),
                'archive' => $service->archiveActivity($operation, (string) $id, $input['reason']),
                'confirm' => $service->confirmRegistration($operation, (string) $id, (string) $request->route('customer')),
                'cancel' => $service->cancelRegistration($operation, (string) $request->route('registration'), $input['reason']),
                default => abort(404),
            };
        } catch (ApplicationError $e) {
            $message = match ($e->reasonCode) {
                'activity_vip_required' => '客户目前不符合 VIP 报名条件。',
                'registered_active_customer_required' => '仅已注册且处于有效状态的客户可以报名。',
                'activity_full' => '确认名额已满，请核对当前名单。',
                'activity_cancellation_cutoff' => '活动已经开始，不能取消报名。',
                'activity_catalog_conflict' => '活动资料已被修改，请重新打开修改表单核对。',
                'activity_not_accepting_registrations' => '活动未发布或已归档，不能接受新报名。',
                'capacity_below_confirmed_places' => '容量不能少于已确认人数。',
                'activity_rescheduling_requires_review' => '已有确认报名或已到开始时间，不能在此更改时间或地点。',
                'late_activity_admission_requires_review' => '已到活动开始时间，不能新增报名。',
                'registration_state_requires_review' => '此报名状态不允许该操作；已取消的报名不能重新确认。',
                'invalid_activity_state','activity_publication_requires_review' => '当前活动状态或开始时间不允许此操作。',
                default => null,
            };
            if ($message === null) {
                throw $e;
            }

            return redirect($request->url(), 303)->withErrors(['_form' => $message]);
        }

        return redirect('/admin/activities/'.$id, 303)->with('application_status', 'completed');
    }

    private function target(Request $request): ?string
    {
        $id = $request->route('activity');

        return $id === null ? null : $id.($request->route('customer') !== null ? ':customer:'.$request->route('customer') : ($request->route('registration') !== null ? ':registration:'.$request->route('registration') : ''));
    }

    private function page(Request $request): int
    {
        return (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);
    }
}
