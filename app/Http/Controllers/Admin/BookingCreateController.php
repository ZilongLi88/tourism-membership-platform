<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\BookingCreateRequest;
use App\Policies\AdminBookingCreatePolicy;
use App\Queries\Admin\BookingCreateRead;
use App\Services\BookingService;
use App\Support\Application\Bookings\AdminBookingDrafts;
use App\Support\Application\Bookings\AdminBookingPreview;
use App\Support\Bookings\BookingIdentity;
use App\Support\Services\ApplicationError;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class BookingCreateController
{
    public function __construct(private AdminBookingCreatePolicy $policy, private AdminBookingDrafts $drafts, private BookingCreateRead $read, private Clock $clock) {}

    public function form(Request $request): Response|RedirectResponse
    {
        $this->policy->create($request)->authorize();
        $input = $request->validate(['intent' => ['sometimes', 'uuid']]);
        if ($request->route('intent') !== null) {
            $input['intent'] = $request->route('intent');
        }
        if (! isset($input['intent'])) {
            return redirect('/admin/bookings/create/'.$this->drafts->begin($request));
        }
        $id = $input['intent'];
        $draft = $this->drafts->get($request, $id);
        $request->session()->setPreviousUrl('/admin/bookings/create/'.$id);

        return Inertia::render('Admin/Bookings/Create', ['intent' => $id, 'operation_key' => $draft['operation_key'],
            'preview' => $draft['preview'], 'completed' => $draft['completed'], 'input' => $draft['input'] ?? null]);
    }

    public function options(Request $request): JsonResponse
    {
        $this->policy->create($request)->authorize();
        $input = $request->validate(['intent' => ['required', 'uuid'], 'kind' => ['required', 'in:customers,departures'],
            'name' => ['nullable', 'string', 'max:512'], 'phone' => ['nullable', 'string', 'max:40'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d'], 'page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        $draft = $this->drafts->get($request, $input['intent']);
        $kind = $input['kind'];
        try {
            $data = $kind === 'customers' ? $this->read->customers($input, (int) ($input['page'] ?? 1)) : $this->read->departures((int) ($input['page'] ?? 1), $this->clock->now());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['search' => 'Check the exact name or phone.']);
        }
        foreach ($data['items'] as &$row) {
            $token = (string) Str::uuid();
            $draft[$kind][$token] = $row;
            unset($row['id']);
            $row['selection'] = $token;
        }
        unset($row);
        // Bound session transport independently of database pagination.
        $draft[$kind] = array_slice($draft[$kind], -200, null, true);
        $this->drafts->save($request, $input['intent'], $draft);

        return response()->json($data);
    }

    public function preview(BookingCreateRequest $request, AdminBookingPreview $preview): RedirectResponse
    {
        $input = $request->validated();
        $id = $input['intent'];
        $draft = $this->drafts->get($request, $id);
        $request->session()->setPreviousUrl('/admin/bookings/create/'.$id);
        $op = $request->operationContext('admin.booking.create', $id, 'a7-booking-v1', new JsonObject((object) []));
        if ($draft['completed']) {
            throw new ApplicationError('idempotency_conflict');
        }
        // Revoke previous review before validating a replacement; a failed preview cannot leave an old review usable.
        $draft['preview'] = null;
        $this->drafts->save($request, $id, $draft);
        $departure = $draft['departures'][$input['departure']] ?? null;
        if ($departure === null) {
            throw ValidationException::withMessages(['departure' => 'Select a departure from this form.']);
        }
        $people = [];
        $participants = [];
        foreach ($input['people'] as $index => $person) {
            try {
                if (! empty($person['selection'])) {
                    $selected = $draft['customers'][$person['selection']] ?? null;
                    if ($selected === null || ! empty($person['name']) || ! empty($person['phone']) || ! empty($person['evidence'])) {
                        throw new InvalidArgumentException;
                    }
                    $identity = new BookingIdentity($selected['id'], $selected['name'], $selected['phone'], 'admin-exact-selection:'.$id.':'.$selected['id']);
                } else {
                    $identity = new BookingIdentity(Uuid::uuid5(Uuid::NAMESPACE_URL, $id.':guest:'.$index)->toString(), $person['name'] ?? '', $person['phone'] ?? null, $person['evidence'] ?? '', true);
                }
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['people.'.$index => 'Select the exact Customer, or supply a valid Guest name, optional phone and reviewed identity evidence.']);
            }
            $people[] = (array) $identity->json()->object();
            if ($person['traveler']) {
                $participants[] = ['id' => Uuid::uuid5(Uuid::NAMESPACE_URL, $id.':participant:'.$index)->toString(), 'traveler' => end($people)];
            }
        }
        if ($participants === []) {
            throw ValidationException::withMessages(['people' => 'Select at least one traveler.']);
        }
        $draft['command'] = ['id' => Uuid::uuid5(Uuid::NAMESPACE_URL, $id.':booking')->toString(), 'departure_id' => $departure['id'], 'booker' => $people[0], 'participants' => $participants];
        $draft['preview'] = $preview->calculate($op, $this->drafts->command($draft));
        $draft['preview']['booker'] = ['name' => $people[0]['name'], 'phone' => $people[0]['phone']];
        $draft['preview']['departure'] = array_diff_key($departure, ['id' => true]);
        $draft['input'] = $input;
        $this->drafts->save($request, $id, $draft);

        return redirect('/admin/bookings/create/'.$id, 303);
    }

    public function store(BookingCreateRequest $request, BookingService $service): RedirectResponse
    {
        $input = $request->validated();
        $id = $input['intent'];
        $draft = $this->drafts->get($request, $id);
        $request->session()->setPreviousUrl('/admin/bookings/create/'.$id);
        $op = $request->operationContext('admin.booking.create', $id, 'a7-booking-v1', new JsonObject((object) []));
        if ($draft['preview'] === null || ! hash_equals($draft['preview']['fingerprint'], $input['reviewed_pricing_fingerprint'])) {
            throw new ApplicationError('pricing_review_changed');
        }
        try {
            $result = $service->create($op, $this->drafts->command($draft, $input['reviewed_pricing_fingerprint']));
        } catch (ApplicationError $error) {
            if ($error->reasonCode === 'pricing_review_changed') {
                $draft['preview'] = null;
                $this->drafts->save($request, $id, $draft);
            }
            throw $error;
        }
        $draft['completed'] = ['booking_id' => $result->booking_id, 'status' => $result->status, 'payment' => 'Unpaid'];
        $this->drafts->save($request, $id, $draft);

        return redirect('/admin/bookings/create/'.$id, 303)->with('application_status', 'completed');
    }
}
