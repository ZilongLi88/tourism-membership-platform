<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ValidityStatus;
use App\Http\Requests\Admin\TravelRequest;
use App\Policies\AdminTravelPolicy;
use App\Queries\Admin\TravelRead;
use App\Services\TravelCompletionService;
use App\Support\Application\OperationKeys;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use App\Support\Travel\ParticipantConfirmation;
use App\Support\Travel\ParticipantSettlement;
use App\Support\Travel\TravelEvidenceCorrection;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final readonly class TravelController
{
    public function __construct(private AdminTravelPolicy $policy, private TravelRead $read, private OperationKeys $keys) {}

    public function show(Request $request, string $departure): Response
    {
        $this->policy->authorize($request, 'view')->authorize();
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $data = DB::transaction(function () use ($departure, $input): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->read->workspace($departure, (int) ($input['page'] ?? 1));
        });
        $data['operations'] = [];
        foreach (['start', 'finalize'] as $action) {
            $data['operations'][$action] = $this->keys->issue($request, 'travel.'.$action, $departure);
        }
        foreach ($data['roster']['items'] as &$p) {
            foreach (['attendance', 'settle'] as $action) {
                $p['operations'][$action] = $this->keys->issue($request, 'travel.'.$action, $departure.'/'.$p['id']);
            }
        }
        unset($p);
        $saved = $request->session()->get('travel_result');
        $data['result'] = is_array($saved) && ($saved['departure'] ?? null) === $departure ? $saved['status'] : null;
        $request->session()->setPreviousUrl('/admin/departures/'.$departure.'/travel');

        return Inertia::render('Admin/Travel/Show', $data);
    }

    public function mutate(TravelRequest $request, TravelCompletionService $service, string $departure): RedirectResponse
    {
        $participant = $request->route('participant');
        abort_unless(DB::table('departures')->where('id', $departure)->exists(), 404);
        $p = is_string($participant) ? $this->read->participant($departure, $participant) : null;
        $action = (string) $request->route('travel_action');
        $request->session()->setPreviousUrl('/admin/departures/'.$departure.'/travel');
        $op = $request->operationContext('travel.'.$action, $p === null ? $departure : $departure.'/'.$p->id, 'a10-travel-v1', new JsonObject((object) []));
        $reason = $request->validated('reason');
        if ($action === 'attendance') {
            $at = $request->validated('completed_at');
            $dates = $request->validated('dates');
            if (($request->validated('attendance') === 'Travelled' && $dates === [])
                || ($request->validated('attendance') === 'NoShow' && ($dates !== [] || $at !== null))
                || ($at !== null && BusinessDate::fromInstant(CarbonImmutable::parse($at))->value !== max($dates))) {
                throw ValidationException::withMessages(['dates' => '请核对实际出行日期；未出席不填写日期，完成时间须对应最后一天。']);
            }
        }
        $result = match ($action) {
            'start' => $service->captureTripStart($op, $departure, CarbonImmutable::parse($request->validated('started_at')), $request->validated('source'), $reason),
            'attendance' => $service->confirmParticipant($op, new ParticipantConfirmation($p->id, $request->validated('attendance'), $request->validated('dates'), $request->validated('source'), $reason,
                $request->validated('completed_at') === null ? null : CarbonImmutable::parse($request->validated('completed_at')))),
            // No referral history/evidence is supplied by A10-1. Linked cases stay service-owned review holds; no referral posting path.
            'settle' => $service->settleParticipant($op, new ParticipantSettlement($p->id, $p->completion_source_key ?? 'unconfirmed', $reason)),
            'finalize' => $service->finalizeDeparture($op, $departure, $reason),
            default => abort(404),
        };

        return redirect('/admin/departures/'.$departure.'/travel', 303)->with('application_status', ($result->status ?? null) === 'NeedsReview' ? 'attention' : 'completed')
            ->with('travel_result', ['departure' => $departure, 'status' => ($result->status ?? null) === 'NeedsReview' ? 'NeedsReview' : 'Recorded']);
    }

    public function correction(Request $request, string $departure, string $participant, string $fact): Response
    {
        $this->policy->authorize($request, 'correct')->authorize();
        $f = $this->read->fact($departure, $participant, $fact);
        $snapshot = DB::transaction(function () use ($fact) {
            DB::statement("SET LOCAL TIME ZONE 'UTC'");

            return DB::selectOne('SELECT to_jsonb(f) AS snapshot FROM travel_day_facts f WHERE id=?', [$fact])->snapshot;
        });
        $key = $this->keys->issue($request, 'travel.correct', $departure.'/'.$participant.'/'.$fact);
        $request->session()->put('travel_corrections.'.$key, $snapshot);

        return Inertia::render('Admin/Travel/Correct', ['departure' => $departure, 'participant' => $participant,
            'fact' => ['id' => $fact, 'date' => $f->travel_date, 'validity' => $f->validity_status], 'operation_key' => $key]);
    }

    public function correct(TravelRequest $request, TravelCompletionService $service, string $departure, string $participant, string $fact): RedirectResponse
    {
        $this->read->fact($departure, $participant, $fact);
        $request->session()->setPreviousUrl('/admin/departures/'.$departure.'/travel/participants/'.$participant.'/facts/'.$fact);
        $op = $request->operationContext('travel.correct', $departure.'/'.$participant.'/'.$fact, 'a10-travel-v1', new JsonObject((object) []));
        $snapshot = $request->session()->get('travel_corrections.'.$request->validated('operation_key'));
        if (! is_string($snapshot)) {
            throw ValidationException::withMessages(['operation_key' => '请重新打开更正页面。']);
        }
        $result = $service->correctTravelEvidence($op, new TravelEvidenceCorrection($fact, BusinessDate::parse($request->validated('date')), $participant,
            ValidityStatus::from($request->validated('validity')), $request->validated('evidence'), $request->validated('reason'), new JsonObject(json_decode($snapshot, false, 512, JSON_THROW_ON_ERROR))));

        return redirect('/admin/departures/'.$departure.'/travel', 303)->with('application_status', $result->status === 'NeedsReview' ? 'attention' : 'completed')
            ->with('travel_result', ['departure' => $departure, 'status' => $result->status]);
    }
}
