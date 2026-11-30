<?php

namespace App\Services;

use App\Enums\ProcessingStatus;
use App\Support\Bookings\BookingRecords;
use App\Support\Financial\FinancialContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use App\Support\Travel\ParticipantConfirmation;
use App\Support\Travel\ParticipantSettlement;
use App\Support\Travel\TravelEvidenceCorrection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/** Explicit travel orchestration; financial corrections and external delivery remain excluded. */
final readonly class TravelCompletionService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access,
        private PostgresLocks $locks, private BookingRecords $records, private FinancialContext $financial,
        private MembershipService $membership, private LittleSunService $suns, private ReferralService $referrals, private HistoricalTravelService $history) {}

    /** Records an evidenced actual start, not permission for future/unpaid travel. */
    public function captureTripStart(OperationContext $operation, string $departureId, CarbonImmutable $startedAt,
        string $source, string $reason): stdClass
    {
        if (! Str::isUuid($departureId) || trim($source) === '' || strlen($source) > 512 || trim($reason) === '') {
            throw new InvalidArgumentException('Departure, factual start, source and reason are required.');
        }
        $departureId = strtolower($departureId);
        $ids = new OperationIds;
        $action = 'travel.start-captured';
        $input = $this->evidence->input($operation, new JsonObject((object) ['departure_id' => $departureId,
            'started_at' => $startedAt->utc()->format('Y-m-d H:i:s.uP'), 'source' => $source, 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($departureId, $startedAt, $source, $reason, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $this->locks->operation($scope, $action, ['trip-start:'.$departureId]);
            $departure = $this->records->lockDeparture($scope, $departureId);
            $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, SourceType::Departure, $departureId, $action, $input)) {
                return $replay;
            }
            $now = $scope->operation->clock->now()->utc();
            if ($departure->status !== 'Published' || $departure->completed_confirmed_at !== null
                || $startedAt > $now || BusinessDate::fromInstant($startedAt)->value !== $departure->start_date
                || $this->startReceipt($scope, $departureId) !== null) {
                throw new ApplicationError('invalid_trip_start_evidence');
            }
            $bookings = $db->table('bookings')->where('departure_id', $departureId)->get();
            $participants = $db->table('booking_participants')->whereIn('booking_id', $bookings->pluck('id')->all())->get();
            foreach ($bookings as $booking) {
                if (! in_array($booking->status, ['Confirmed', 'Cancelled'], true)) {
                    throw new ApplicationError('unconfirmed_booking');
                }
                foreach ($participants->where('booking_id', $booking->id) as $participant) {
                    if (! in_array($participant->travel_status, ['Booked', 'Cancelled'], true)
                        || $participant->completion_confirmed_at !== null
                        || ($booking->status === 'Cancelled' && $participant->travel_status !== 'Cancelled')) {
                        throw new ApplicationError('contradictory_travel_evidence');
                    }
                }
            }
            $db->table('departures')->where('id', $departureId)->update(['status' => 'InProgress', 'updated_at' => $now]);

            // Original start evidence lives in immutable audit; no fabricated membership/start-rate snapshot.
            return $this->records->finish($scope, $ids, new SourceReference(SourceType::Departure, $departureId), $action, $reason, $input,
                new JsonObject((object) ['departure_id' => $departureId, 'status' => 'InProgress',
                    'started_at' => $startedAt->utc()->format('Y-m-d H:i:s.uP'), 'source' => $source]),
                array_values(array_unique([...$bookings->pluck('booker_customer_id')->all(), ...$participants->pluck('customer_id')->all()])));
        });
    }

    public function confirmParticipant(OperationContext $operation, ParticipantConfirmation $confirmation): stdClass
    {
        $ids = new OperationIds;
        $action = 'travel.participant-confirmed';
        $input = $this->evidence->input($operation, $confirmation->json());

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($confirmation, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $this->locks->operation($scope, $action, ['participant-confirmation:'.$confirmation->participantId, 'travel-source:'.$confirmation->source]);
            $original = $this->records->row($scope, 'booking_participants', $confirmation->participantId);
            $originalBooking = $this->records->row($scope, 'bookings', $original->booking_id);
            $departure = $this->records->lockDeparture($scope, $originalBooking->departure_id, $originalBooking->id);
            $participant = $this->records->row($scope, 'booking_participants', $confirmation->participantId);
            $booking = $this->records->row($scope, 'bookings', $originalBooking->id);
            if ($participant->booking_id !== $original->booking_id || $participant->customer_id !== $original->customer_id
                || $booking->departure_id !== $departure->id) {
                throw new ApplicationError('travel_ownership_requires_review');
            }
            $operator = $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, SourceType::BookingParticipant, $participant->id, $action, $input)) {
                return $replay;
            }
            $now = $scope->operation->clock->now()->utc();
            $start = $this->startReceipt($scope, $departure->id);
            if ($departure->status !== 'InProgress' || $start === null || CarbonImmutable::parse($departure->ends_at) > $now
                || $booking->status !== 'Confirmed' || $booking->confirmed_at === null) {
                throw new ApplicationError('unconfirmed_travel_context');
            }
            if ($participant->travel_status !== 'Booked' || $participant->completion_confirmed_at !== null
                || $participant->actual_completed_on !== null || $participant->actual_completed_at !== null
                || $participant->own_eligibility_outcome !== null || $participant->own_settled_at !== null
                || $participant->settlement_status !== null
                || $db->table('travel_day_facts')->where('participant_id', $participant->id)->exists()
                || $db->table('booking_participants')->where('completion_source_key', $confirmation->source)->exists()) {
                throw new ApplicationError('travel_evidence_requires_review');
            }
            $startedAt = CarbonImmutable::parse($start->started_at);
            foreach ($confirmation->dates as $date) {
                if ($date < BusinessDate::fromInstant($startedAt)->value || $date > BusinessDate::fromInstant($now)->value) {
                    throw new ApplicationError('invalid_travel_chronology');
                }
            }
            if ($confirmation->completedAt !== null && ($confirmation->completedAt < $startedAt || $confirmation->completedAt > $now)) {
                throw new ApplicationError('invalid_travel_chronology');
            }
            // Query Builder formats DateTime bindings to seconds; evidence requires exact microseconds.
            $evidenceAt = $now->format('Y-m-d H:i:s.uP');
            $values = ['travel_status' => $confirmation->attendance, 'status_recorded_at' => $evidenceAt,
                'status_recorded_by' => $operator, 'updated_at' => $evidenceAt];
            $factIds = [];
            if ($confirmation->attendance === 'Travelled') {
                $values += ['actual_completed_on' => $confirmation->dates[array_key_last($confirmation->dates)],
                    'actual_completed_at' => $confirmation->completedAt?->utc()->format('Y-m-d H:i:s.uP'), 'completion_confirmed_at' => $evidenceAt,
                    'completion_confirmed_by' => $operator, 'completion_source_key' => $confirmation->source,
                    'completion_source_note' => $confirmation->reason, 'settlement_status' => 'Pending'];
            }
            $db->table('booking_participants')->where('id', $participant->id)->update($values);
            foreach ($confirmation->dates as $date) {
                $id = $ids->for('travel-day:'.$participant->id.':'.$date);
                $db->table('travel_day_facts')->insert(['id' => $id, 'customer_id' => $participant->customer_id,
                    'participant_id' => $participant->id, 'travel_date' => $date, 'source_type' => 'system_trip',
                    'source_reference' => $confirmation->source, 'source_key' => 'trip-day:'.$participant->id.':'.$date,
                    'verified_by' => $operator, 'verified_at' => $evidenceAt, 'source_note' => $confirmation->reason, 'validity_status' => 'Valid']);
                $factIds[] = $id;
            }

            return $this->records->finish($scope, $ids, new SourceReference(SourceType::BookingParticipant, $participant->id), $action,
                $confirmation->reason, $input, new JsonObject((object) ['participant_id' => $participant->id,
                    'attendance' => $confirmation->attendance, 'travel_day_fact_ids' => $factIds,
                    'settlement_status' => $confirmation->attendance === 'Travelled' ? 'Pending' : null]),
                array_values(array_unique([$participant->customer_id, $booking->booker_customer_id])), performedAt: $now);
        });
    }

    public function settleParticipant(OperationContext $operation, ParticipantSettlement $command): stdClass
    {
        $ids = new OperationIds;
        $action = 'travel.participant-settled';
        $input = $this->evidence->input($operation, $command->json());

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($command, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $original = $this->records->row($scope, 'booking_participants', $command->participantId);
            // Discover every historic beneficiary before acquiring any Customer/travel/root locks.
            $discover = function () use ($db, $original): array {
                $roots = $db->table('referral_relationships')->where('referred_customer_id', $original->customer_id)->orderBy('id')->pluck('id')->all();
                $history = $db->table('referral_relationship_history')->whereIn('relationship_id', $roots)->orderBy('id')->get(['id', 'new_referrer_customer_id']);

                return [$roots, $history->pluck('id')->all(), $history->pluck('new_referrer_customer_id')->all()];
            };
            $before = $discover();
            $bookings = [$original->booking_id];
            if ($command->firstEvidence?->participantId !== null) {
                $first = $this->records->row($scope, 'booking_participants', $command->firstEvidence->participantId);
                $bookings[] = $first->booking_id;
            }
            $locks = $this->financial->lockSet($scope, $bookings, [$original->customer_id, ...$before[2]], $before[0], $action, ['participant-settlement:'.strtolower($command->participantId)]);
            $p = $this->records->row($scope, 'booking_participants', $command->participantId);
            if ($before !== $discover() || $p->customer_id !== $original->customer_id || $p->booking_id !== $original->booking_id) {
                $db->statement("DO $$ BEGIN RAISE EXCEPTION 'Settlement context changed' USING ERRCODE='40001'; END $$");
            }
            $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, SourceType::BookingParticipant, $p->id, $action, $input)) {
                return $replay;
            }
            // A completed source may be retried under a new request key, never repriced or reissued.
            $saved = $db->table('audit_logs')->where('entity_type', 'BookingParticipant')->where('entity_id', $p->id)
                ->where('action', $action)->get();
            foreach ($saved as $row) {
                $receipt = json_decode($row->after_values, false, 512, JSON_THROW_ON_ERROR);
                if ($receipt->result->status === 'Succeeded') {
                    $input->assertSame(new JsonObject($receipt->request));

                    return $receipt->result;
                }
            }
            $booking = $this->records->row($scope, 'bookings', $p->booking_id);
            $departure = $this->records->row($scope, 'departures', $booking->departure_id);
            $now = $scope->operation->clock->now()->utc();
            $confirmation = $db->table('audit_logs')->where('entity_type', 'BookingParticipant')->where('entity_id', $p->id)
                ->where('action', 'travel.participant-confirmed')->get();
            if ($p->travel_status !== 'Travelled' || $p->completion_confirmed_at === null || $p->completion_confirmed_by === null
                || $p->completion_source_key !== $command->completionSource || $p->actual_completed_on === null
                || CarbonImmutable::parse($p->completion_confirmed_at) > $now || $booking->status !== 'Confirmed'
                || $departure->status !== 'InProgress' || CarbonImmutable::parse($departure->ends_at) > $now
                || $confirmation->count() !== 1 || $this->startReceipt($scope, $departure->id) === null) {
                throw new ApplicationError('unconfirmed_settlement_evidence');
            }
            if ($p->own_settled_at !== null || in_array($p->own_eligibility_outcome, ['Eligible', 'Ineligible'], true)
                || $p->own_reward_rate !== null || $p->own_reward_rule_version !== null
                || $db->table('sun_transactions')->where('source_participant_id', $p->id)->where('transaction_type', 'own_travel_reward')->exists()) {
                throw new ApplicationError('existing_settlement_requires_review');
            }
            $facts = $db->table('travel_day_facts')->where('participant_id', $p->id)->orderBy('travel_date')->orderBy('id')->get();
            $confirmed = json_decode($confirmation->first()->after_values, false, 512, JSON_THROW_ON_ERROR);
            $factIds = $facts->pluck('id')->all();
            $expectedIds = $confirmed->result->travel_day_fact_ids;
            sort($factIds);
            sort($expectedIds);
            $actualInstant = $p->actual_completed_at === null ? null : CarbonImmutable::parse($p->actual_completed_at)->utc()->format('Y-m-d H:i:s.uP');
            if ($confirmed->result->attendance !== 'Travelled' || $actualInstant !== $confirmed->request->arguments->completed_at
                || $p->completion_confirmed_by !== $confirmation->first()->performed_by
                || ! CarbonImmutable::parse($p->completion_confirmed_at)->equalTo(CarbonImmutable::parse($confirmation->first()->performed_at))
                || $facts->isEmpty() || $factIds !== $expectedIds || $facts->pluck('travel_date')->all() !== $confirmed->request->arguments->dates
                || $confirmed->request->arguments->source !== $p->completion_source_key
                || $facts->last()->travel_date !== $p->actual_completed_on
                || $p->actual_completed_on > BusinessDate::fromInstant($now)->value
                || $facts->contains(fn ($f) => $f->customer_id !== $p->customer_id || $f->source_type !== 'system_trip'
                    || $f->validity_status !== 'Valid' || $f->source_reference !== $p->completion_source_key
                    || $f->source_key !== 'trip-day:'.$p->id.':'.$f->travel_date || $f->verified_by !== $p->completion_confirmed_by
                    || ! CarbonImmutable::parse($f->verified_at)->equalTo(CarbonImmutable::parse($p->completion_confirmed_at))
                    || $f->correction_reference !== null || CarbonImmutable::parse($f->verified_at) > $now)) {
                throw new ApplicationError('contradictory_settlement_evidence');
            }
            $customer = $this->records->row($scope, 'customers', $p->customer_id);
            $registered = $customer->registered_at === null ? null : BusinessDate::fromInstant(CarbonImmutable::parse($customer->registered_at))->value;
            $guest = $registered === null || $registered > $p->actual_completed_on;
            $hold = null;
            if (! $guest && $registered >= $facts->first()->travel_date) {
                $hold = 'P01_registration_during_travel';
            } elseif (! $guest && ($customer->member_status !== 'Active'
                || $db->table('membership_history')->where('customer_id', $p->customer_id)->where('change_type', 'registration_status')
                    ->where('new_member_status', 'Inactive')->where('effective_at', '>=', BusinessDate::parse($facts->first()->travel_date)->midnightUtc())->exists())) {
                $hold = 'own_eligibility_requires_review';
            }
            if ($hold !== null) {
                $db->table('booking_participants')->where('id', $p->id)->update(['own_eligibility_outcome' => 'PendingDecision',
                    'own_outcome_reason' => $hold, 'settlement_status' => 'NeedsReview', 'last_settlement_error' => $hold]);

                return $this->records->finish($scope, $ids, new SourceReference(SourceType::BookingParticipant, $p->id), $action,
                    $command->reason, $input, new JsonObject((object) ['participant_id' => $p->id, 'status' => 'NeedsReview', 'reason' => $hold]), [$p->customer_id]);
            }
            $root = $this->referrals->validateContinuityInTransaction($scope, $p->customer_id, $before[0][0] ?? null);
            if ($command->firstEvidence !== null) {
                if ($command->firstEvidence->customerId !== $p->customer_id) {
                    throw new ApplicationError('first_evidence_ownership_conflict');
                }
                $this->referrals->recordFirstEvidenceInTransaction($scope, $command->firstEvidence, $ids, $locks);
            }
            $referral = null;
            if ($root !== null) {
                if ($command->referralHistoryId === null || ! in_array($command->referralHistoryId, $before[1], true)) {
                    throw new ApplicationError('referral_history_requires_review');
                }
                $referral = $this->referrals->settleInTransaction($scope, $locks, $command->referralHistoryId, $p->id, $ids);
                // Unknown first evidence may be persisted, but no financial partial settlement is claimed.
                if ($referral->getAttribute('processing_status') !== ProcessingStatus::Succeeded) {
                    throw new ApplicationError('referral_settlement_requires_review');
                }
            } elseif ($command->referralHistoryId !== null) {
                throw new ApplicationError('referral_history_requires_review');
            }
            // The immutable aggregate must be fixed before any posting. Preflight reads do not persist history.
            $rates = [];
            foreach ($facts as $fact) {
                $decision = $this->membership->membershipAtDate($scope, $p->customer_id, BusinessDate::parse($fact->travel_date));
                $rates[] = $guest ? 0 : ($decision->level === 'VIP' ? 4 : 2); // Frozen Own snapshot rates; posting remains LittleSun's responsibility.
            }
            $total = ExactNumbers::suns(ExactNumbers::sumSuns($rates));
            $db->table('booking_participants')->where('id', $p->id)->update(['own_reward_rule_version' => 'own-daily-v1',
                'own_eligibility_outcome' => $guest ? 'Ineligible' : 'Eligible', 'own_outcome_reason' => $guest ? 'Guest travel: no retrospective Own award' : 'Verified daily Own qualification',
                'own_qualifying_travel_days' => $facts->count(), 'own_calculated_suns' => $total]);
            $outputs = [];
            $histories = [];
            foreach ($facts as $fact) {
                $history = $this->membership->recordDailyInTransaction($scope, $locks, $fact->id, $ids);
                $histories[] = $history->id;
                if (! $guest) {
                    $outputs[] = $this->suns->postOwnDayInTransaction($scope, $locks, $fact->id, $history->id, $p->completion_source_key, $ids)->id;
                }
            }
            $actual = $db->table('sun_transactions')->whereIn('id', $outputs)->pluck('signed_suns')->all();
            if (ExactNumbers::suns(ExactNumbers::sumSuns($actual)) !== $total) {
                throw new ApplicationError('daily_settlement_total_conflict');
            }
            $db->table('booking_participants')->where('id', $p->id)->update(['own_settled_at' => $now, 'settlement_status' => 'Succeeded',
                'last_settlement_error' => null, 'updated_at' => $now]);

            return $this->records->finish($scope, $ids, new SourceReference(SourceType::BookingParticipant, $p->id), $action, $command->reason,
                $input, new JsonObject((object) ['participant_id' => $p->id, 'status' => 'Succeeded', 'own_suns' => $total,
                    'membership_history_ids' => $histories, 'own_transaction_ids' => $outputs, 'referral_event_id' => $referral?->id]),
                array_values(array_unique([$p->customer_id, $booking->booker_customer_id])));
        });
    }

    public function finalizeDeparture(OperationContext $operation, string $departureId, string $reason): stdClass
    {
        if (! Str::isUuid($departureId) || trim($reason) === '') {
            throw new InvalidArgumentException('Departure and verified finalization reason are required.');
        }
        $departureId = strtolower($departureId);
        $ids = new OperationIds;
        $action = 'travel.departure-finalized';
        $input = $this->evidence->input($operation, new JsonObject((object) ['departure_id' => $departureId, 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($departureId, $reason, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            $this->locks->operation($scope, $action, ['departure-finalization:'.$departureId]);
            $departure = $this->records->lockDeparture($scope, $departureId);
            $operator = $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, SourceType::Departure, $departureId, $action, $input)) {
                return $replay;
            }
            // A second request key cannot create a second closure or silently change its evidence.
            $saved = $db->table('audit_logs')->where('entity_type', 'Departure')->where('entity_id', $departureId)->where('action', $action)->first();
            if ($saved !== null) {
                $receipt = json_decode($saved->after_values, false, 512, JSON_THROW_ON_ERROR);
                $input->assertSame(new JsonObject($receipt->request));

                return $receipt->result;
            }
            $now = $scope->operation->clock->now()->utc();
            if ($departure->status !== 'InProgress' || $departure->completed_confirmed_at !== null
                || CarbonImmutable::parse($departure->ends_at) > $now || $this->startReceipt($scope, $departureId) === null) {
                throw new ApplicationError('invalid_departure_finalization');
            }
            $bookings = $db->table('bookings')->where('departure_id', $departureId)->orderBy('id')->get();
            $participants = $db->table('booking_participants')->whereIn('booking_id', $bookings->pluck('id')->all())->orderBy('id')->get();
            $unresolved = [];
            $corrections = $db->table('audit_logs')->where('action', 'history.fact-correction')
                ->where(fn ($q) => $q->whereIn('before_values->participant_id', $participants->pluck('id')->all())
                    ->orWhereIn('after_values->participant_id', $participants->pluck('id')->all()))->get(['before_values', 'after_values']);
            foreach ($bookings as $booking) {
                if (! in_array($booking->status, ['Confirmed', 'Cancelled'], true)
                    || $participants->where('booking_id', $booking->id)->isEmpty()) {
                    throw new ApplicationError('contradictory_finalization_evidence');
                }
                foreach ($participants->where('booking_id', $booking->id) as $p) {
                    if ($booking->status === 'Cancelled' && $p->travel_status !== 'Cancelled') {
                        throw new ApplicationError('contradictory_finalization_evidence');
                    }
                    if ($p->travel_status === 'Booked') {
                        $unresolved[] = $p->id;
                    } elseif ($p->travel_status === 'Travelled') {
                        if ($p->completion_confirmed_at === null || $p->actual_completed_on === null
                            || $p->completion_source_key === null || $p->completion_confirmed_by === null
                            || $p->actual_completed_on > BusinessDate::fromInstant($now)->value
                            || CarbonImmutable::parse($p->completion_confirmed_at) > $now) {
                            throw new ApplicationError('contradictory_finalization_evidence');
                        }
                        $events = $db->table('referral_reward_events')->where('participant_id', $p->id)->get();
                        $correctionReview = $corrections->contains(function ($audit) use ($p): bool {
                            $before = json_decode($audit->before_values, false, 512, JSON_THROW_ON_ERROR);
                            $after = json_decode($audit->after_values, false, 512, JSON_THROW_ON_ERROR);

                            return ($after->review_impacts->requires_review ?? false)
                                && ($before->participant_id === $p->id || $after->participant_id === $p->id);
                        });
                        if ($p->settlement_status !== 'Succeeded' || $p->own_settled_at === null
                            || ! in_array($p->own_eligibility_outcome, ['Eligible', 'Ineligible'], true)
                            || $correctionReview || $events->contains(fn ($event) => $event->processing_status !== 'Succeeded')) {
                            $unresolved[] = $p->id;
                        }
                    } elseif (in_array($p->travel_status, ['NoShow', 'Cancelled'], true)) {
                        if ($p->completion_confirmed_at !== null || $p->own_settled_at !== null || $p->settlement_status !== null
                            || $db->table('travel_day_facts')->where('participant_id', $p->id)->where('validity_status', 'Valid')->exists()) {
                            throw new ApplicationError('contradictory_finalization_evidence');
                        }
                    } else {
                        throw new ApplicationError('contradictory_finalization_evidence');
                    }
                }
            }
            if ($unresolved !== []) {
                // No closure receipt: a later retry may observe individually resolved outcomes.
                return (object) ['departure_id' => $departureId, 'status' => 'NeedsReview', 'unresolved_participant_ids' => $unresolved];
            }
            $db->table('bookings')->whereIn('id', $bookings->where('status', 'Confirmed')->pluck('id')->all())
                ->update(['status' => 'Completed', 'completed_at' => $now, 'updated_at' => $now]);
            $db->table('departures')->where('id', $departureId)->update(['status' => 'Completed', 'completed_confirmed_by' => $operator,
                'completed_confirmed_at' => $now, 'completion_operation_key' => 'travel-finalization:'.hash('sha256', $departureId), 'updated_at' => $now]);

            return $this->records->finish($scope, $ids, new SourceReference(SourceType::Departure, $departureId), $action, $reason, $input,
                new JsonObject((object) ['departure_id' => $departureId, 'status' => 'Completed', 'booking_ids' => $bookings->pluck('id')->all(),
                    'participant_ids' => $participants->pluck('id')->all()]),
                array_values(array_unique([...$bookings->pluck('booker_customer_id')->all(), ...$participants->pluck('customer_id')->all()])));
        });
    }

    public function correctTravelEvidence(OperationContext $operation, TravelEvidenceCorrection $command): stdClass
    {
        $ids = new OperationIds;
        $action = 'travel.evidence-corrected';
        $input = $this->evidence->input($operation, $command->json());

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($command, $ids, $action, $input): stdClass {
            $db = $scope->connection;
            $this->access->admin($db, $scope->operation->actor);
            // Discover before ordered locking, then retry if another correction changed ownership/context.
            $discover = function () use ($scope, $db, $command): array {
                $fact = $this->records->row($scope, 'travel_day_facts', $command->factId);
                $participants = array_values(array_unique(array_filter([$fact->participant_id, $command->participantId])));
                $bookings = $db->table('booking_participants')->whereIn('id', $participants)->orderBy('booking_id')->pluck('booking_id')->all();
                $roots = $db->table('referral_relationships')->where('referred_customer_id', $fact->customer_id)->orderBy('id')->pluck('id')->all();
                $beneficiaries = $db->table('referral_relationship_history')->whereIn('relationship_id', $roots)->pluck('new_referrer_customer_id')->all();
                $beneficiaries = array_values(array_unique([$fact->customer_id, ...$beneficiaries]));
                sort($beneficiaries);

                return [$fact->customer_id, $fact->participant_id, $bookings, $roots, $beneficiaries];
            };
            $before = $discover();
            $this->financial->lockSet($scope, $before[2], $before[4], $before[3], $action, ['travel-correction:'.strtolower($command->factId)]);
            if ($before !== $discover()) {
                $db->statement("DO $$ BEGIN RAISE EXCEPTION 'Correction context changed' USING ERRCODE='40001'; END $$");
            }
            $this->access->admin($db, $scope->operation->actor);
            if ($replay = $this->evidence->replay($scope, SourceType::TravelDayFact, $command->factId, $action, $input)) {
                return $replay;
            }
            $db->statement("SET LOCAL TIME ZONE 'UTC'");
            $original = json_decode($db->selectOne('SELECT to_jsonb(f) AS snapshot FROM travel_day_facts f WHERE id=?', [$command->factId])->snapshot, false, 512, JSON_THROW_ON_ERROR);
            if ($command->expected->json !== (new JsonObject($original))->json) {
                throw new ApplicationError('travel_evidence_changed_requires_review');
            }
            $fact = $this->history->correctCanonicalFactInTransaction($scope, $command->factId, $command->date, $command->participantId,
                $command->validity, $command->evidence, $command->reason, $ids);
            $audit = $db->table('audit_logs')->where('id', $ids->for('correction-audit'))->first();
            $impacts = json_decode($audit->after_values, false, 512, JSON_THROW_ON_ERROR)->review_impacts;

            return $this->records->finish($scope, $ids, new SourceReference(SourceType::TravelDayFact, $fact->id), $action, $command->reason, $input,
                new JsonObject((object) ['fact_id' => $fact->id, 'status' => $impacts->requires_review ? 'NeedsReview' : 'Corrected',
                    'review_impacts' => $impacts]), $before[4]);
        });
    }

    private function startReceipt(TransactionScope $scope, string $departure): ?stdClass
    {
        $rows = $scope->connection->table('audit_logs')->where('entity_type', 'Departure')->where('entity_id', $departure)
            ->where('action', 'travel.start-captured')->get();
        if ($rows->count() > 1) {
            throw new ApplicationError('trip_start_requires_review');
        }

        return $rows->isEmpty() ? null : json_decode($rows->first()->after_values, false, 512, JSON_THROW_ON_ERROR)->result;
    }
}
