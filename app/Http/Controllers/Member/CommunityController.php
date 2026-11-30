<?php

namespace App\Http\Controllers\Member;

use App\Http\Requests\Member\ActivityConfirmationRequest;
use App\Queries\Member\ActivitiesRead;
use App\Queries\Member\ActivityEligibilityRead;
use App\Queries\Member\InboxRead;
use App\Services\ActivityService;
use App\Services\NotificationService;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Application\PrincipalResolver;
use App\Support\Application\PrincipalType;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final readonly class CommunityController
{
    public function __construct(private PrincipalResolver $principals, private ActivitiesRead $activities, private InboxRead $inbox,
        private ActivityEligibilityRead $eligibility, private Clock $clock, private OperationKeys $keys, private HttpOperationContext $context) {}

    private function customer(Request $request): string
    {
        $p = $this->principals->require($request);
        abort_unless($p->type === PrincipalType::Customer, 403);

        return $p->ownerId;
    }

    public function activities(Request $request): Response
    {
        $customer = $this->customer($request);
        $input = $request->validate(['group' => ['sometimes', Rule::in(['upcoming', 'history'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $group = $input['group'] ?? 'upcoming';
        $at = $this->clock->now();
        $data = DB::transaction(function () use ($customer, $input, $group, $at) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return ['activities' => $this->activities->page($customer, $group, $at, (int) ($input['per_page'] ?? 20), (int) ($input['page'] ?? 1)),
                ...$this->eligibility->forCustomer($customer, $at)];
        });

        return Inertia::render('Member/Activities/Index', [...$data, 'group' => $group]);
    }

    public function activity(Request $request, string $activity): Response
    {
        $customer = $this->customer($request);
        $at = $this->clock->now();
        $data = DB::transaction(function () use ($customer, $activity, $at): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return ['activity' => $this->activities->detail($customer, $activity, $at)->toArray(), ...$this->eligibility->forCustomer($customer, $at)];
        });
        $request->session()->setPreviousUrl($request->url());

        return Inertia::render('Member/Activities/Show', [...$data, 'operation_key' => $this->keys->issue($request, 'member.activity.confirm', $activity)]);
    }

    public function confirmActivity(ActivityConfirmationRequest $request, string $activity, ActivityService $service): RedirectResponse
    {
        $customer = $this->customer($request);
        // Existing visibility hides private Activities and other Customers' history.
        $this->activities->detail($customer, $activity, $this->clock->now());
        $operation = $request->operationContext('member.activity.confirm', $activity, 'a11-activity-v1', new JsonObject((object) []));
        try {
            $service->confirmRegistration($operation, $activity, $customer);
        } catch (ApplicationError $error) {
            $message = match ($error->reasonCode) {
                'activity_vip_required' => '此活动仅限当前符合资格的 VIP 会员报名。',
                'registered_active_customer_required' => '当前账户状态无法报名，请联系工作人员。',
                'activity_full' => '活动名额已满，请查看其他活动。',
                'activity_not_accepting_registrations' => '活动未开放或已归档，不能新增报名。',
                'late_activity_admission_requires_review' => '活动已经开始，不能新增报名。',
                'registration_state_requires_review' => '您的报名已取消，不能重新确认。如需帮助，请联系工作人员。',
                'registration_evidence_requires_review' => '报名记录需要工作人员核对，请联系工作人员。',
                default => null,
            };
            if ($message === null) {
                throw $error;
            }

            return redirect('/member/activities/'.$activity, 303)->withErrors(['_form' => $message]);
        }

        return redirect('/member/activities/'.$activity, 303)->with('application_status', 'completed');
    }

    public function inbox(Request $request): Response
    {
        $customer = $this->customer($request);
        $input = $request->validate(['filter' => ['sometimes', Rule::in(['all', 'unread'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $filter = $input['filter'] ?? 'all';

        return Inertia::render('Member/Notifications/Index', ['inbox' => $this->inbox->page($customer, $filter, (int) ($input['per_page'] ?? 20), (int) ($input['page'] ?? 1)), 'filter' => $filter]);
    }

    public function notification(Request $request, string $notification): Response
    {
        $item = $this->inbox->detail($this->customer($request), $notification)->toArray();

        return Inertia::render('Member/Notifications/Show', ['notification' => $item,
            'operation_key' => $item['read_at'] === null ? $this->keys->issue($request, 'notification.read', $notification) : null]);
    }

    public function markRead(Request $request, string $notification, NotificationService $service): RedirectResponse
    {
        // Hide other recipients before validating transport; S9 independently rechecks ownership under its locks.
        $this->inbox->detail($this->customer($request), $notification);
        $operation = $this->context->make($request, 'notification.read', $notification, 's9-in-app-v1', new JsonObject((object) []));
        $service->markRead($operation, $notification);

        return redirect('/member/notifications/'.$notification, 303)->with('application_status', 'completed');
    }
}
