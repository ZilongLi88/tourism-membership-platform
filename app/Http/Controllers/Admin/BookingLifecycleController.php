<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\BookingLifecycleRequest;
use App\Policies\AdminBookingPolicy;
use App\Queries\Admin\BookingOperationsRead;
use App\Services\BookingService;
use App\Support\Application\HttpOperationContext;
use App\Support\Application\OperationKeys;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final readonly class BookingLifecycleController
{
    public function __construct(private AdminBookingPolicy $policy, private BookingOperationsRead $read, private OperationKeys $keys, private HttpOperationContext $context, private Clock $clock) {}

    public function index(Request $request): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $input = $request->validate(['status' => ['nullable', 'in:Pending,Confirmed,Completed,Cancelled'], 'booking' => ['nullable', 'uuid'], 'booker' => ['nullable', 'uuid'], 'departure' => ['nullable', 'uuid'], 'tour' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $page = (int) ($input['page'] ?? 1);
        unset($input['page']);
        $filters = array_filter($input, fn ($v) => $v !== null && $v !== '');

        return Inertia::render('Admin/Bookings/Index', ['records' => $this->read->page($filters, $page), 'filters' => (object) $filters]);
    }

    public function show(Request $request, string $booking): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $data = DB::transaction(function () use ($request, $booking, $input): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->read->detail($booking, $this->context->actor($request), $this->clock->now(), (int) ($input['page'] ?? 1));
        });
        $data['operations'] = [];
        foreach (['confirm', 'cancel'] as $action) {
            $data['operations'][$action] = $data['booking']['can_'.$action] ? $this->keys->issue($request, 'booking.'.$action, $booking) : null;
        }
        foreach ($data['participants']['items'] as &$p) {
            $p['operation_key'] = $p['can_cancel'] ? $this->keys->issue($request, 'booking.participant.cancel', $booking.'/'.$p['id']) : null;
        }
        unset($p);
        $request->session()->setPreviousUrl('/admin/bookings/'.$booking);

        return Inertia::render('Admin/Bookings/Show', $data);
    }

    public function mutate(BookingLifecycleRequest $request, BookingService $service, string $booking): RedirectResponse
    {
        $participant = $request->route('participant');
        $action = (string) $request->route('booking_action');
        $this->read->target($booking, $participant);
        $request->session()->setPreviousUrl('/admin/bookings/'.$booking);
        $op = $request->operationContext('booking.'.$action, $participant === null ? $booking : $booking.'/'.$participant, 'a7-booking-lifecycle-v1', new JsonObject((object) []));
        $reason = $request->validated('reason');
        match ($action) {
            'confirm' => $service->confirm($op, $booking, $reason),'cancel' => $service->cancelBooking($op, $booking, $reason),'participant.cancel' => $service->cancelParticipant($op, $participant, $reason),default => abort(404)
        };

        return redirect('/admin/bookings/'.$booking, 303)->with('application_status', 'completed');
    }
}
