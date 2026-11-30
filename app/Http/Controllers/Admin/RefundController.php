<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProcessingStatus;
use App\Http\Requests\Admin\RefundRequest;
use App\Policies\AdminRefundPolicy;
use App\Queries\Admin\RefundRead;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Financial\CashSource;
use App\Support\Financial\RefundAuthorization;
use App\Support\Financial\RefundExecution;
use App\Support\Presentation\BookingReference;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final readonly class RefundController
{
    public function __construct(private AdminRefundPolicy $policy, private RefundRead $read, private OperationKeys $keys,
        private HttpOperationContext $context, private Clock $clock) {}

    public function index(Request $request, string $booking, PaymentService $payments): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $page = $this->page($request);
        $data = DB::transaction(function () use ($request, $booking, $payments, $page): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $facts = $payments->paymentSummary($this->context->actor($request), $booking);

            return ['history' => $this->read->page($booking, $page), 'facts' => ['received' => $facts->received,
                'actual_refunded' => $facts->actual_refunded, 'reserved' => $facts->reserved]];
        });

        return Inertia::render('Admin/Refunds/Index', $this->base($booking) + $data);
    }

    public function sources(Request $request, string $booking, string $payment): Response
    {
        $this->policy->authorize($request, 'view')->authorize();

        return Inertia::render('Admin/Refunds/Sources', $this->base($booking) + ['payment' => $this->read->payment($booking, $payment),
            'participants' => $this->read->participants($booking, $payment, $this->page($request))]);
    }

    public function form(Request $request, string $booking, string $payment, string $participant): Response
    {
        $this->policy->authorize($request, 'authorize')->authorize();
        $source = $this->read->payment($booking, $payment);
        $person = $this->read->participant($booking, $participant);
        $audit = $this->read->cancellation($booking, $participant);
        $key = null;
        if ($audit !== null && $person->travel_status === 'Cancelled') {
            $key = $this->keys->issue($request, 'refund.authorize', $booking.'/'.$payment.'/'.$participant);
            $request->session()->put('refund_authorizations.'.$key, $audit);
        }
        $request->session()->setPreviousUrl($this->formPath($booking, $payment, $participant));

        return Inertia::render('Admin/Refunds/Authorize', $this->base($booking) + ['payment' => $source,
            'participant' => ['id' => $person->id, 'name' => $person->participant_identity_snapshot, 'price' => $person->cash_amount],
            'operation_key' => $key]);
    }

    public function authorize(RefundRequest $request, RefundService $service, string $booking, string $payment, string $participant): RedirectResponse
    {
        $this->read->payment($booking, $payment);
        $this->read->participant($booking, $participant);
        $request->session()->setPreviousUrl($this->formPath($booking, $payment, $participant));
        $op = $request->operationContext('refund.authorize', $booking.'/'.$payment.'/'.$participant, 'a9-refund-v1', new JsonObject((object) []));
        $audit = $request->session()->get('refund_authorizations.'.$request->validated('operation_key'));
        if (! is_string($audit)) {
            throw ValidationException::withMessages(['operation_key' => 'Reload the refund authorization form.']);
        }
        $result = $service->authorizeRefund($op, new RefundAuthorization($payment, $participant,
            new CashSource('manual-refund-decision-v1', $request->validated('decision_reference')), $request->validated('amount'),
            $audit, $request->validated('reason'), $request->validated('evidence')));

        return redirect('/admin/bookings/'.$booking.'/refunds/'.$result->id, 303)->with('application_status', 'completed');
    }

    public function show(Request $request, string $booking, string $refund): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $page = $this->page($request);
        $data = DB::transaction(function () use ($booking, $refund, $page): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->read->detail($booking, $refund, $page);
        });
        $action = in_array($data['refund']['status'], ['Pending', 'Processing'], true) ? 'execution' : 'reconcile';
        $data['action'] = $action;
        $data['operation_key'] = $this->keys->issue($request, 'refund.'.$action, $booking.'/'.$refund);
        $data['now'] = $this->clock->now()->setTimezone('Pacific/Auckland')->format('Y-m-d\TH:i:s.uP');
        $result = $request->session()->get('refund_result');
        $data['result'] = is_array($result) && ($result['refund'] ?? null) === $refund ? ['outcome' => $result['outcome'], 'status' => $result['status']] : null;
        $request->session()->setPreviousUrl('/admin/bookings/'.$booking.'/refunds/'.$refund);

        return Inertia::render('Admin/Refunds/Show', $this->base($booking) + $data);
    }

    public function execute(RefundRequest $request, RefundService $service, string $booking, string $refund): RedirectResponse
    {
        $this->read->target($booking, $refund);
        $action = (string) $request->route('refund_action');
        $request->session()->setPreviousUrl('/admin/bookings/'.$booking.'/refunds/'.$refund);
        $op = $request->operationContext('refund.'.$action, $booking.'/'.$refund, 'a9-refund-v1', new JsonObject((object) []));
        $source = $request->validated('bank_transaction');
        $at = $request->validated('executed_at');
        $command = new RefundExecution(ProcessingStatus::from($request->validated('status')), $request->validated('evidence'),
            $request->validated('amount'), $source === null ? null : new CashSource('manual-bank-refund-v1', $source),
            $at === null ? null : CarbonImmutable::parse($at));
        $result = $action === 'execution' ? $service->recordExecution($op, $refund, $command) : $service->reconcileExecution($op, $refund, $command);

        return redirect('/admin/bookings/'.$booking.'/refunds/'.$refund, 303)
            ->with('application_status', $result->outcome === 'NeedsReview' ? 'attention' : 'completed')
            ->with('refund_result', ['refund' => $refund, 'outcome' => $result->outcome, 'status' => $result->status]);
    }

    /** @return array{booking: string, reference: string} */
    private function base(string $booking): array
    {
        return ['booking' => $booking, 'reference' => BookingReference::display($booking)];
    }

    private function page(Request $request): int
    {
        return (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1);
    }

    private function formPath(string $booking, string $payment, string $participant): string
    {
        return '/admin/bookings/'.$booking.'/payments/'.$payment.'/participants/'.$participant.'/refund';
    }
}
