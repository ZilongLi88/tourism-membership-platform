<?php

namespace App\Services;

use App\Enums\ValidityStatus;
use App\Models\TravelDayFact;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
use App\Support\Services\Commands\HistoricalFact;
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
use InvalidArgumentException;

final readonly class HistoricalTravelService
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private ServiceAccess $access,
        private MembershipService $membership, private AuditWriter $audit) {}

    /**
     * @param  list<HistoricalFact>  $facts
     * @return list<TravelDayFact>
     */
    public function importVerifiedFacts(OperationContext $operation, string $customerId, array $facts, string $reason): array
    {
        if ($facts === [] || count($facts) > 500 || trim($reason) === '') {
            throw new InvalidArgumentException('Supply a bounded verified Customer batch and reason.');
        }
        usort($facts, fn (HistoricalFact $a, HistoricalFact $b) => strcmp($a->sourceKey, $b->sourceKey));
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['customer_id' => $customerId, 'reason' => $reason,
            'facts' => array_map(fn (HistoricalFact $fact) => $fact->json()->object(), $facts)]));

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customerId, $facts, $reason, $ids, $input) {
            $operator = $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->customers($scope, [$customerId]);
            $replay = $this->evidence->replay($scope, SourceType::Customer, $customerId, 'history.imported', $input);
            if ($replay !== null) {
                return array_map(fn (string $id) => TravelDayFact::on($scope->connection->getName())->findOrFail($id), $replay->ids);
            }
            $now = $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP');
            $factIds = [];
            foreach ($facts as $fact) {
                if ($fact->date->value > BusinessDate::fromInstant($scope->operation->clock->now())->value) {
                    throw new ApplicationError('future_travel_fact');
                }
                $this->participant($scope, $fact->participantId, $customerId, $fact->date);
                $values = [
                    'customer_id' => $customerId, 'travel_date' => $fact->date->value, 'participant_id' => $fact->participantId,
                    'source_type' => $fact->sourceType->value, 'source_reference' => $fact->sourceNamespace.':'.$fact->recordId,
                    'source_key' => $fact->sourceKey, 'evidence_note' => $fact->evidence,
                ];
                $existing = $scope->connection->table('travel_day_facts')->where('source_key', $fact->sourceKey)->first();
                if ($existing !== null) {
                    foreach ($values as $field => $value) {
                        if ($existing->{$field} !== $value) {
                            throw new ApplicationError('historical_source_conflict');
                        }
                    }
                    $factIds[] = $existing->id;

                    continue;
                }
                $id = $ids->for($fact->sourceKey);
                $scope->connection->table('travel_day_facts')->insert($values + [
                    'id' => $id, 'verified_by' => $operator, 'verified_at' => $now, 'created_at' => $now,
                    'imported_at' => $fact->sourceType->value === 'historical_import' ? $now : null, 'validity_status' => 'Valid',
                ]);
                $factIds[] = $id;
            }
            $this->membership->recordChangeInTransaction($scope, $customerId, 'Verified historical facts: '.$reason, $ids);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $customerId), 'history.imported', $reason, $input,
                new JsonObject((object) ['ids' => $factIds]));

            return array_map(fn (string $id) => TravelDayFact::on($scope->connection->getName())->findOrFail($id), $factIds);
        });
    }

    public function correctCanonicalFact(OperationContext $operation, string $factId, BusinessDate $date, ?string $participantId,
        ValidityStatus $validity, string $evidence, string $reason): TravelDayFact
    {
        if (trim($evidence) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('A verified correction and reason are required.');
        }
        $this->access->admin($this->evidence->db, $operation->actor);
        $fact = $this->evidence->db->table('travel_day_facts')->where('id', $factId)->first();
        if ($fact === null) {
            throw new ApplicationError('travel_fact_not_found');
        }
        $ids = new OperationIds;

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($fact, $factId, $date, $participantId, $validity, $evidence, $reason, $ids) {
            $this->access->admin($scope->connection, $scope->operation->actor);
            $this->locks->customers($scope, [$fact->customer_id]);

            return $this->correctCanonicalFactInTransaction($scope, $factId, $date, $participantId, $validity, $evidence, $reason, $ids);
        });
    }

    /** Caller owns the transaction and has locked the complete affected Customer/travel context. */
    public function correctCanonicalFactInTransaction(TransactionScope $scope, string $factId, BusinessDate $date, ?string $participantId,
        ValidityStatus $validity, string $evidence, string $reason, OperationIds $ids): TravelDayFact
    {
        $this->evidence->assertScope($scope);
        if (trim($evidence) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('A verified correction and reason are required.');
        }
        $operator = $this->access->admin($scope->connection, $scope->operation->actor);
        $fact = $scope->connection->table('travel_day_facts')->where('id', $factId)->first()
            ?? throw new ApplicationError('travel_fact_not_found');
        $input = $this->evidence->input($scope->operation, new JsonObject((object) ['fact_id' => $factId, 'travel_date' => $date->value,
            'participant_id' => $participantId, 'validity_status' => $validity->value, 'evidence_note' => $evidence, 'reason' => $reason]));
        $replay = $this->evidence->replay($scope, SourceType::TravelDayFact, $factId, 'history.corrected', $input);
        if ($replay !== null) {
            return TravelDayFact::on($scope->connection->getName())->findOrFail($replay->id);
        }
        if ($date->value > BusinessDate::fromInstant($scope->operation->clock->now())->value) {
            throw new ApplicationError('future_travel_fact');
        }
        $this->participant($scope, $participantId, $fact->customer_id, $date, $factId);
        // PostgreSQL correction guard compares JSON timestamps with its UTC representation.
        $scope->connection->statement("SET LOCAL TIME ZONE 'UTC'");
        $before = json_decode($scope->connection->selectOne('SELECT to_jsonb(f) AS snapshot FROM travel_day_facts f WHERE id=?', [$factId])->snapshot, false, 512, JSON_THROW_ON_ERROR);
        $scope->connection->table('travel_day_facts')->where('id', $factId)->update([
            'travel_date' => $date->value, 'participant_id' => $participantId, 'validity_status' => $validity->value,
            'evidence_note' => $evidence, 'verified_by' => $operator,
            'verified_at' => $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP'),
            'correction_reference' => 'correction:'.hash('sha256', $scope->operation->operationKey),
        ]);
        $after = json_decode($scope->connection->selectOne('SELECT to_jsonb(f) AS snapshot FROM travel_day_facts f WHERE id=?', [$factId])->snapshot, false, 512, JSON_THROW_ON_ERROR);
        $participants = array_values(array_filter([$before->participant_id, $participantId]));
        $completionReview = [];
        foreach ($scope->connection->table('booking_participants')->whereIn('id', $participants)->get() as $participant) {
            $finalDate = $scope->connection->table('travel_day_facts')->where('participant_id', $participant->id)
                ->where('validity_status', 'Valid')->max('travel_date');
            if (($participant->travel_status !== 'Travelled' && $finalDate !== null)
                || ($participant->completion_confirmed_at !== null && $finalDate !== $participant->actual_completed_on)) {
                $completionReview[] = $participant->id;
            }
        }
        $firstEvidence = $scope->connection->table('customers')->where('id', $fact->customer_id)
            ->whereIn('first_qualifying_participant_id', $participants)->pluck('id')->all();
        $events = $scope->connection->table('referral_reward_events')->where(function ($query) use ($participants, $firstEvidence) {
            $query->whereIn('participant_id', $participants)->orWhereIn('referred_customer_id_snapshot', $firstEvidence);
        })->pluck('id')->all();
        $affectedLedger = $scope->connection->table('sun_transactions')->where(function ($query) use ($participants, $factId, $events) {
            $query->whereIn('source_participant_id', $participants)->orWhere('source_travel_day_fact_id', $factId)
                ->orWhereIn('referral_reward_event_id', $events);
        })->get(['id', 'membership_history_id']);
        $ledger = $affectedLedger->pluck('id')->all();
        $dailyHistory = array_values(array_unique([...$affectedLedger->pluck('membership_history_id')->filter()->all(),
            ...$scope->connection->table('membership_history')->where('customer_id', $fact->customer_id)
                ->where('change_type', 'daily_evaluation')->where('evaluated_on', '>=', min($before->travel_date, $date->value))->pluck('id')->all()]));
        $bonuses = $scope->connection->table('referral_bonus_days')->whereIn('referral_reward_event_id', $events)->pluck('id')->all();
        $after->review_impacts = (object) ['referral_event_ids' => $events, 'ledger_ids' => $ledger, 'bonus_ids' => $bonuses,
            'membership_history_ids' => $dailyHistory, 'first_evidence_customer_ids' => $firstEvidence,
            'participant_completion_review_ids' => $completionReview,
            'requires_review' => $events !== [] || $ledger !== [] || $bonuses !== [] || $dailyHistory !== [] || $firstEvidence !== [] || $completionReview !== []];
        $this->audit->recordInTransaction($scope, $ids->for('correction-audit'), new SourceReference(SourceType::TravelDayFact, $factId),
            'history.fact-correction', $reason, new JsonObject($before), new JsonObject($after));
        $this->membership->recordChangeInTransaction($scope, $fact->customer_id, 'Historical correction: '.$reason, $ids);
        $this->evidence->record($scope, $ids, new SourceReference(SourceType::TravelDayFact, $factId), 'history.corrected', $reason, $input,
            new JsonObject((object) ['id' => $factId]));

        return TravelDayFact::on($scope->connection->getName())->findOrFail($factId);
    }

    private function participant(TransactionScope $scope, ?string $participantId, string $customerId, BusinessDate $date, ?string $exceptFact = null): void
    {
        if ($participantId === null) {
            return;
        }
        if (! $scope->connection->table('booking_participants')->where('id', $participantId)->where('customer_id', $customerId)->exists()) {
            throw new ApplicationError('participant_ownership_conflict');
        }
        $query = $scope->connection->table('travel_day_facts')->where('participant_id', $participantId)->where('travel_date', $date->value);
        if ($exceptFact !== null) {
            $query->where('id', '<>', $exceptFact);
        }
        // Source replay is checked by the import path; correction must never collide with another canonical row.
        if ($exceptFact !== null && $query->exists()) {
            throw new ApplicationError('travel_fact_conflict');
        }
    }
}
