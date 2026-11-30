<?php

namespace App\Services;

use App\Models\ReferralRelationship;
use App\Models\ReferralRelationshipHistory;
use App\Models\ReferralRewardEvent;
use App\Support\Financial\FinancialContext;
use App\Support\Financial\FinancialLockSet;
use App\Support\Membership\GrantEvidence;
use App\Support\Membership\MembershipDecision;
use App\Support\Membership\MembershipEvidence;
use App\Support\Referrals\FirstEvidence;
use App\Support\Referrals\ReferralActivation;
use App\Support\Referrals\RelationshipEvidence;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use stdClass;

final readonly class ReferralService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access, private PostgresLocks $locks,
        private FinancialContext $financial, private AuditWriter $audit, private NotificationService $notifications,
        private MembershipService $membership, private LittleSunService $suns, private ReferralActivation $activation) {}

    public function establish(OperationContext $operation, RelationshipEvidence $command): ReferralRelationship
    {
        $ids = new OperationIds;

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($command, $ids) {
            $this->access->customer($scope->connection, $scope->operation->actor, $command->customerId);
            $this->relationshipLocks($scope, $command);

            return $this->establishLocked($scope, $command, $ids);
        });
    }

    /** Joined Booking path: caller holds all Customer locks before travel/root locks. */
    public function establishInTransaction(TransactionScope $scope, FinancialLockSet $locks, RelationshipEvidence $command, OperationIds $ids): ReferralRelationship
    {
        if ($command->bookingId === null) {
            throw new ApplicationError('referral_booking_ownership_conflict');
        }
        $locks->assertContains($scope, $command->bookingId, $command->customerId);
        $locks->assertContains($scope, $command->bookingId, $command->referrerId);

        return $this->establishLocked($scope, $command, $ids);
    }

    private function establishLocked(TransactionScope $scope, RelationshipEvidence $command, OperationIds $ids): ReferralRelationship
    {
        $this->evidence->assertScope($scope);
        $this->access->customer($scope->connection, $scope->operation->actor, $command->customerId);
        $input = $this->evidence->input($scope->operation, $command->json());
        $replay = $this->evidence->replay($scope, SourceType::Customer, $command->customerId, 'referral.established', $input);
        if ($replay !== null) {
            return ReferralRelationship::on($scope->connection->getName())->findOrFail($replay->id);
        }
        $this->validateEntry($scope, $command);
        if ($scope->connection->table('referral_relationships')->where('referred_customer_id', $command->customerId)->exists()) {
            throw new ApplicationError('existing_referral_requires_continuity');
        }
        $root = $ids->for('referral-root');
        $scope->connection->table('referral_relationships')->insert(['id' => $root, 'referred_customer_id' => $command->customerId]);
        $this->insertHistory($scope, $ids, $root, $command, 1, null);
        $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $command->customerId), 'referral.established', $command->note, $input,
            new JsonObject((object) ['id' => $root]));
        $this->notify($scope, new SourceReference(SourceType::ReferralRelationship, $root), $command->customerId, 'referral_established');

        return ReferralRelationship::on($scope->connection->getName())->findOrFail($root);
    }

    public function appendCorrection(OperationContext $operation, string $rootId, string $expectedHistoryId, RelationshipEvidence $command): ReferralRelationshipHistory
    {
        $ids = new OperationIds;

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($rootId, $expectedHistoryId, $command, $ids) {
            $this->access->admin($scope->connection, $scope->operation->actor);
            $old = $this->row('referral_relationship_history', $expectedHistoryId);
            $root = $this->row('referral_relationships', $rootId);
            if ($old->relationship_id !== $rootId || $root->referred_customer_id !== $command->customerId) {
                throw new ApplicationError('referral_ownership_conflict');
            }
            $this->relationshipLocks($scope, $command, [$old->new_referrer_customer_id], [$rootId]);
            $input = $this->evidence->input($scope->operation, new JsonObject((object) ['root_id' => $rootId, 'expected_history_id' => $expectedHistoryId, 'evidence' => $command->json()->object()]));
            $replay = $this->evidence->replay($scope, SourceType::ReferralRelationship, $rootId, 'referral.corrected', $input);
            if ($replay !== null) {
                return ReferralRelationshipHistory::on($scope->connection->getName())->findOrFail($replay->id);
            }
            $this->validateEntry($scope, $command);
            $applicable = $this->applicable($scope, $command->customerId, $command->effectiveAt);
            if ($applicable->id !== $expectedHistoryId) {
                throw new ApplicationError('referral_history_requires_review');
            }
            $version = (int) $scope->connection->table('referral_relationship_history')->where('relationship_id', $rootId)->max('version') + 1;
            $id = $this->insertHistory($scope, $ids, $rootId, $command, $version, $old->new_referrer_customer_id);
            $impacts = $this->impacts($scope, $command->customerId);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::ReferralRelationship, $rootId), 'referral.corrected', $command->note, $input,
                new JsonObject((object) ['id' => $id, 'old_history_id' => $expectedHistoryId, 'review_impacts' => $impacts]));
            $this->notify($scope, new SourceReference(SourceType::ReferralRelationshipHistory, $id), $command->customerId, 'referral_corrected');

            return ReferralRelationshipHistory::on($scope->connection->getName())->findOrFail($id);
        });
    }

    /** Caller holds B's Customer lock; this validator creates no registration or attribution. */
    public function validateContinuityInTransaction(TransactionScope $scope, string $customerId, ?string $expectedRootId): ?ReferralRelationship
    {
        $this->evidence->assertScope($scope);
        $this->access->customer($scope->connection, $scope->operation->actor, $customerId);
        $this->row('customers', $customerId);
        $roots = $scope->connection->table('referral_relationships')->where('referred_customer_id', $customerId)->get();
        if ($roots->isEmpty() && $expectedRootId === null) {
            return null;
        }
        if ($roots->count() !== 1 || $roots->first()->id !== $expectedRootId) {
            throw new ApplicationError('referral_continuity_requires_review');
        }
        $this->applicable($scope, $customerId, $scope->operation->clock->now());

        return ReferralRelationship::on($scope->connection->getName())->findOrFail($expectedRootId);
    }

    /** Caller owns the transaction and the complete financial lock set, including A and B. */
    public function settleInTransaction(TransactionScope $scope, FinancialLockSet $locks, string $historyId, string $participantId, OperationIds $ids): ReferralRewardEvent
    {
        $this->evidence->assertScope($scope);
        $this->access->admin($scope->connection, $scope->operation->actor);
        $h = $this->row('referral_relationship_history', $historyId);
        $p = $this->row('booking_participants', $participantId);
        $root = $this->row('referral_relationships', $h->relationship_id);
        $locks->assertContains($scope, $p->booking_id, $h->new_referrer_customer_id, $root->id);
        if ($root->referred_customer_id !== $p->customer_id) {
            throw new ApplicationError('referral_ownership_conflict');
        }
        $input = $this->evidence->input($scope->operation, new JsonObject((object) ['history_id' => $historyId, 'participant_id' => $participantId]));
        $action = 'referral.settled:'.$participantId.':'.$h->new_referrer_customer_id;
        $replay = $this->evidence->replay($scope, SourceType::BookingParticipant, $participantId, $action, $input);
        if ($replay !== null) {
            return ReferralRewardEvent::on($scope->connection->getName())->findOrFail($replay->id);
        }
        // A correction is never a new entitlement for the same B/trip, even if A changed.
        $existing = $scope->connection->table('referral_reward_events')->where('participant_id', $participantId)->get();
        if ($existing->isNotEmpty()) {
            if ($existing->count() !== 1 || $existing->first()->relationship_history_id !== $historyId) {
                throw new ApplicationError('referral_source_conflict');
            }

            return $this->resolveFirstReview($scope, $locks, $existing->first(), $ids);
        }
        $at = $scope->operation->clock->now()->utc();
        if ($this->applicable($scope, $p->customer_id, $at)->id !== $historyId) {
            throw new ApplicationError('referral_history_requires_review');
        }
        $dates = $this->travel($scope, $p);
        $date = BusinessDate::parse(max($dates));
        $effective = CarbonImmutable::parse($h->effective_from);
        if ($effective > $date->midnightUtc() && ($p->actual_completed_at === null || $effective > CarbonImmutable::parse($p->actual_completed_at))) {
            throw new ApplicationError('late_referral_attribution_requires_review');
        }
        $priorEvents = $scope->connection->table('referral_reward_events')->where('referrer_customer_id_snapshot', $h->new_referrer_customer_id)
            ->where('event_business_date', '>=', $date->value)->get();
        foreach ($priorEvents as $priorEvent) {
            $priorParticipant = $this->row('booking_participants', $priorEvent->participant_id);
            if ($priorEvent->event_business_date > $date->value || $p->actual_completed_at === null
                || $priorParticipant->actual_completed_at === null
                || CarbonImmutable::parse($priorParticipant->actual_completed_at) >= CarbonImmutable::parse($p->actual_completed_at)) {
                throw new ApplicationError('referral_event_order_requires_review');
            }
        }
        $enabled = $this->activation->allows($date); // No trip-start or confirmation cutoff.
        $a = $this->row('customers', $h->new_referrer_customer_id);
        $b = $this->row('customers', $p->customer_id);
        $registered = $a->registered_at !== null;
        if ($registered && CarbonImmutable::parse($a->registered_at) > $at) {
            throw new ApplicationError('referral_eligibility_requires_review');
        }
        $decision = $this->membershipDecision($scope, $a->id, $at);
        $first = null;
        if ($b->first_qualifying_state === 'FirstConfirmed') {
            if ($b->first_qualifying_participant_id === $p->id && $b->first_qualifying_completed_on === $date->value) {
                $first = true;
            } elseif ($b->first_qualifying_completed_on < $date->value
                || ($b->first_qualifying_completed_on === $date->value && $b->first_qualifying_completed_at !== null
                    && $p->actual_completed_at !== null && CarbonImmutable::parse($b->first_qualifying_completed_at) < CarbonImmutable::parse($p->actual_completed_at))) {
                $first = false;
            }
        }
        $eligible = $enabled && $registered && $a->member_status === 'Active';
        $review = $eligible && $first === null;
        $prior = $scope->connection->table('referral_reward_events')->where('referred_customer_id_snapshot', $b->id)
            ->where(function ($q) use ($date) {
                $q->where('is_first_qualifying_completion', true)->orWhere(function ($q) use ($date) {
                    $q->where('eligibility_outcome', 'Ineligible')->where('event_business_date', '<=', $date->value);
                });
            })->exists() || $scope->connection->table('referral_bonus_days')->where('referred_customer_id_snapshot', $b->id)->exists();
        if ($first === true && $prior) {
            throw new ApplicationError('referral_first_requires_review');
        }
        $rate = $eligible && ! $review ? ($decision->level === 'VIP' ? 2 : 1) : null;
        $quantity = $rate === null ? ($review ? null : 0) : ExactNumbers::suns((string) BigInteger::of(count($dates))->multipliedBy($rate));
        $id = $ids->for('referral:'.$p->id.':'.$a->id);
        $reason = $review ? 'first_evidence_requires_review' : (! $enabled ? 'activation_cutoff_or_disabled' : (! $eligible ? 'referrer_ineligible' : 'verified_referral'));
        $scope->connection->table('referral_reward_events')->insert([
            'id' => $id, 'relationship_history_id' => $historyId, 'participant_id' => $p->id,
            'referrer_customer_id_snapshot' => $a->id, 'referred_customer_id_snapshot' => $b->id,
            'first_qualifying_state_snapshot' => $b->first_qualifying_state ?? 'Unknown', 'is_first_qualifying_completion' => $first,
            'first_completion_source_snapshot' => $b->first_qualifying_source_reference,
            'source_key' => 'referral:'.$a->id.':'.$p->id, 'event_business_date' => $date->value, 'eligibility_snapshot_at' => $at,
            'registration_state_snapshot' => $registered ? 'Member' : 'Guest', 'member_status_snapshot' => $a->member_status,
            'membership_level_snapshot' => $registered ? $decision->level : null,
            'pre_event_qualifying_days' => $registered ? $decision->actualDays + $decision->bonusDays : null,
            'qualification_source_snapshot' => $registered ? ($decision->grantId === null ? 'rolling' : 'manual_grant') : null,
            'manual_grant_id_snapshot' => $registered ? $decision->grantId : null, 'qualifying_travel_days' => count($dates),
            'reward_rate' => $rate, 'calculated_suns' => $quantity,
            'eligibility_outcome' => $review ? 'PendingDecision' : ($eligible ? 'Eligible' : 'Ineligible'),
            'bonus_day_outcome' => $review ? 'PendingDecision' : ($eligible ? ($first ? 'Awarded' : 'NotFirst') : 'Ineligible'),
            'outcome_reason' => $reason, 'reward_rule_version' => $scope->operation->ruleVersion,
            'processing_status' => $review ? 'NeedsReview' : 'Pending',
        ]);
        if ($eligible && ! $review) {
            $this->suns->postReferralInTransaction($scope, $locks, $id, $this->activation->approvalReference, $ids);
            if ($first) {
                $scope->connection->table('referral_bonus_days')->insert([
                    'id' => $ids->for('bonus:'.$id), 'beneficiary_customer_id' => $a->id, 'referred_customer_id_snapshot' => $b->id,
                    'relationship_history_id' => $historyId, 'referral_reward_event_id' => $id,
                    'effective_date' => $date->value, 'validity_status' => 'Valid', 'source_key' => 'bonus:'.$id,
                ]);
            }
            $this->membership->recordChangeInTransaction($scope, $a->id, 'Referral settlement '.$id, $ids, $id);
        }
        if (! $review) {
            $scope->connection->table('referral_reward_events')->where('id', $id)->update(['processing_status' => 'Succeeded', 'settled_at' => $at]);
        }
        $this->evidence->record($scope, $ids, new SourceReference(SourceType::BookingParticipant, $p->id), $action, $reason, $input,
            new JsonObject((object) ['id' => $id, 'activation_date' => $this->activation->date?->value,
                'approval_reference' => $this->activation->approvalReference, 'enabled' => $this->activation->enabled]));
        $this->notify($scope, new SourceReference(SourceType::ReferralRewardEvent, $id), $a->id, $review ? 'referral_review' : 'referral_settled');

        return ReferralRewardEvent::on($scope->connection->getName())->findOrFail($id);
    }

    /** B must already be locked by the owner; linked evidence additionally requires its financial lock set. */
    public function recordFirstEvidenceInTransaction(TransactionScope $scope, FirstEvidence $command, OperationIds $ids, ?FinancialLockSet $locks = null): stdClass
    {
        $this->evidence->assertScope($scope);
        $operator = $this->access->admin($scope->connection, $scope->operation->actor);
        $b = $this->row('customers', $command->customerId);
        $input = $this->evidence->input($scope->operation, $command->json());
        $action = 'referral.first:'.$b->id;
        $replay = $this->evidence->replay($scope, SourceType::Customer, $b->id, $action, $input);
        if ($replay !== null) {
            return $replay;
        }
        if ($command->date !== null && $command->date->value > BusinessDate::fromInstant($scope->operation->clock->now())->value) {
            throw new ApplicationError('future_completion_evidence');
        }
        if ($command->participantId !== null) {
            $p = $this->row('booking_participants', $command->participantId);
            if ($locks === null || $p->customer_id !== $b->id) {
                throw new ApplicationError('participant_ownership_conflict');
            }
            $locks->assertContains($scope, $p->booking_id, $b->id);
            if (max($this->travel($scope, $p)) !== $command->date->value
                || ($command->actualAt !== null && ($p->actual_completed_at === null || ! $command->actualAt->equalTo(CarbonImmutable::parse($p->actual_completed_at))))) {
                throw new ApplicationError('factual_completion_date_conflict');
            }
        }
        // Earlier verified history may correct the current pointer, never reset a known first to a later trip.
        if ($b->first_qualifying_state === 'FirstConfirmed'
            && ($command->state !== 'FirstConfirmed' || $command->date->value > $b->first_qualifying_completed_on
                || ($command->date->value === $b->first_qualifying_completed_on && $command->participantId !== $b->first_qualifying_participant_id
                    && ($command->actualAt === null || $b->first_qualifying_completed_at === null
                        || $command->actualAt >= CarbonImmutable::parse($b->first_qualifying_completed_at))))) {
            throw new ApplicationError('first_chronology_requires_review');
        }
        $other = $scope->connection->table('booking_participants')->where('customer_id', $b->id)->where('travel_status', 'Travelled')
            ->whereNotNull('completion_confirmed_at')->whereNotNull('actual_completed_on');
        if ($command->participantId !== null) {
            $other->where('id', '<>', $command->participantId);
        }
        if ($command->state === 'NoneConfirmed' && $other->exists()) {
            throw new ApplicationError('prior_completion_evidence_conflict');
        }
        if ($command->state === 'FirstConfirmed') {
            foreach ($other->where('actual_completed_on', '<=', $command->date->value)->get() as $candidate) {
                if ($candidate->actual_completed_on < $command->date->value || $command->actualAt === null
                    || $candidate->actual_completed_at === null || CarbonImmutable::parse($candidate->actual_completed_at) <= $command->actualAt) {
                    throw new ApplicationError('prior_completion_requires_review');
                }
            }
        }
        $scope->connection->statement("SET LOCAL TIME ZONE 'UTC'");
        $before = new JsonObject(json_decode($scope->connection->selectOne('SELECT to_jsonb(c) AS snapshot FROM customers c WHERE id=?', [$b->id])->snapshot, false, 512, JSON_THROW_ON_ERROR));
        $values = ['first_qualifying_state' => $command->state, 'first_qualifying_participant_id' => $command->participantId,
            'first_qualifying_completed_on' => $command->date?->value, 'first_qualifying_completed_at' => $command->actualAt,
            'first_qualifying_source_reference' => $command->sourceReference, 'first_qualifying_evidence_note' => $command->note,
            'first_qualifying_verified_by' => $operator, 'first_qualifying_verified_at' => $scope->operation->clock->now()->utc()];
        $scope->connection->table('customers')->where('id', $b->id)->update($values);
        $after = json_decode($scope->connection->selectOne('SELECT to_jsonb(c) AS snapshot FROM customers c WHERE id=?', [$b->id])->snapshot, false, 512, JSON_THROW_ON_ERROR);
        $after->review_impacts = $this->impacts($scope, $b->id);
        $this->audit->recordInTransaction($scope, $ids->for('first-audit:'.$b->id), new SourceReference(SourceType::Customer, $b->id),
            'referral.first-evidence', $command->note, $before, new JsonObject($after));
        $result = new JsonObject((object) ['customer_id' => $b->id, 'state' => $command->state, 'date' => $command->date?->value]);
        $this->evidence->record($scope, $ids, new SourceReference(SourceType::Customer, $b->id), $action, $command->note, $input, $result);

        return $result->object();
    }

    /** Resolve only previously unknown first evidence; never reconstruct saved eligibility or rates. */
    private function resolveFirstReview(TransactionScope $scope, FinancialLockSet $locks, stdClass $event, OperationIds $ids): ReferralRewardEvent
    {
        $model = fn () => ReferralRewardEvent::on($scope->connection->getName())->findOrFail($event->id);
        if ($event->eligibility_outcome !== 'PendingDecision' || $event->outcome_reason !== 'first_evidence_requires_review'
            || $event->first_qualifying_state_snapshot !== 'Unknown') {
            return $model();
        }
        $b = $this->row('customers', $event->referred_customer_id_snapshot);
        if ($b->first_qualifying_state !== 'FirstConfirmed') {
            return $model();
        }
        $first = $b->first_qualifying_participant_id === $event->participant_id && $b->first_qualifying_completed_on === $event->event_business_date;
        if (! $first && $b->first_qualifying_completed_on >= $event->event_business_date) {
            throw new ApplicationError('first_chronology_requires_review');
        }
        $p = $this->row('booking_participants', $event->participant_id);
        if (max($this->travel($scope, $p)) !== $event->event_business_date
            || $event->registration_state_snapshot !== 'Member' || $event->member_status_snapshot !== 'Active'
            || ! $this->activation->allows(BusinessDate::parse($event->event_business_date))) {
            throw new ApplicationError('referral_eligibility_requires_review');
        }
        $receipt = $scope->connection->table('audit_logs')->where('entity_type', 'BookingParticipant')->where('entity_id', $event->participant_id)
            ->where('action', 'referral.settled:'.$event->participant_id.':'.$event->referrer_customer_id_snapshot)->first();
        $proof = $receipt === null ? null : json_decode($receipt->after_values, false, 512, JSON_THROW_ON_ERROR)->result;
        if ($proof === null || $proof->id !== $event->id || $proof->enabled !== true || $proof->approval_reference !== $this->activation->approvalReference
            || $proof->activation_date === null || $event->event_business_date < $proof->activation_date) {
            throw new ApplicationError('referral_activation_requires_review');
        }
        if ($first && ($scope->connection->table('referral_bonus_days')->where('referred_customer_id_snapshot', $b->id)->exists()
            || $scope->connection->table('referral_reward_events')->where('referred_customer_id_snapshot', $b->id)->where('id', '<>', $event->id)
                ->where(function ($q) use ($event) {
                    $q->where('is_first_qualifying_completion', true)->orWhere(function ($q) use ($event) {
                        $q->where('eligibility_outcome', 'Ineligible')->where('event_business_date', '<=', $event->event_business_date);
                    });
                })->exists())) {
            throw new ApplicationError('referral_first_requires_review');
        }
        $rate = $event->membership_level_snapshot === 'VIP' ? 2 : 1;
        $quantity = ExactNumbers::suns((string) BigInteger::of($event->qualifying_travel_days)->multipliedBy($rate));
        $scope->connection->table('referral_reward_events')->where('id', $event->id)->update([
            'first_qualifying_state_snapshot' => 'FirstConfirmed', 'is_first_qualifying_completion' => $first,
            'first_completion_source_snapshot' => $b->first_qualifying_source_reference,
            'reward_rate' => $rate, 'calculated_suns' => $quantity, 'eligibility_outcome' => 'Eligible',
            'bonus_day_outcome' => $first ? 'Awarded' : 'NotFirst', 'outcome_reason' => 'verified_first_evidence_resolved',
        ]);
        $this->suns->postReferralInTransaction($scope, $locks, $event->id, $this->activation->approvalReference, $ids);
        if ($first) {
            $scope->connection->table('referral_bonus_days')->insert([
                'id' => $ids->for('bonus:'.$event->id), 'beneficiary_customer_id' => $event->referrer_customer_id_snapshot,
                'referred_customer_id_snapshot' => $b->id, 'relationship_history_id' => $event->relationship_history_id,
                'referral_reward_event_id' => $event->id, 'effective_date' => $event->event_business_date,
                'validity_status' => 'Valid', 'source_key' => 'bonus:'.$event->id,
            ]);
        }
        $this->membership->recordChangeInTransaction($scope, $event->referrer_customer_id_snapshot, 'Referral settlement '.$event->id, $ids, $event->id);
        $scope->connection->table('referral_reward_events')->where('id', $event->id)->update(['processing_status' => 'Succeeded', 'settled_at' => $scope->operation->clock->now()->utc()]);
        $this->audit->recordInTransaction($scope, $ids->for('resolved:'.$event->id), new SourceReference(SourceType::ReferralRewardEvent, $event->id),
            'referral.first-resolved', 'Verified first evidence; original eligibility snapshot retained',
            new JsonObject((object) ['eligibility_outcome' => $event->eligibility_outcome]),
            new JsonObject((object) ['eligibility_outcome' => 'Eligible', 'source_reference' => $b->first_qualifying_source_reference]));
        $this->notify($scope, new SourceReference(SourceType::ReferralRewardEvent, $event->id), $event->referrer_customer_id_snapshot, 'referral_settled');

        return $model();
    }

    /**
     * @param  list<string>  $additional
     * @param  list<string>  $roots
     */
    private function relationshipLocks(TransactionScope $scope, RelationshipEvidence $command, array $additional = [], array $roots = []): void
    {
        $owners = array_values(array_unique([$command->customerId, $command->referrerId, ...$additional]));
        if ($command->bookingId !== null || $roots !== []) {
            $this->financial->lockSet($scope, $command->bookingId === null ? [] : [$command->bookingId], $owners, $roots);
        } else {
            $this->locks->customers($scope, $owners);
        }
    }

    private function validateEntry(TransactionScope $scope, RelationshipEvidence $command): void
    {
        if ($command->effectiveAt > $scope->operation->clock->now()) {
            throw new ApplicationError('referral_effective_evidence_requires_review');
        }
        if ($command->sourceType !== 'explicit_entry') {
            $this->access->admin($scope->connection, $scope->operation->actor);
        }
        if ($command->bookingId !== null && ! $scope->connection->table('booking_participants')->where('booking_id', $command->bookingId)->where('customer_id', $command->customerId)->exists()) {
            throw new ApplicationError('referral_booking_ownership_conflict');
        }
    }

    private function insertHistory(TransactionScope $scope, OperationIds $ids, string $root, RelationshipEvidence $command, int $version, ?string $old): string
    {
        $id = $ids->for('referral-history');
        $scope->connection->table('referral_relationship_history')->insert([
            'id' => $id, 'relationship_id' => $root, 'version' => $version, 'old_referrer_customer_id' => $old,
            'new_referrer_customer_id' => $command->referrerId, 'relationship_status' => 'Confirmed', 'source_type' => $command->sourceType,
            'source_booking_id' => $command->bookingId, 'source_reference' => $command->sourceReference, 'source_note' => $command->note,
            'submitted_at' => $scope->operation->clock->now()->utc(), 'submitted_by_customer_id' => $scope->operation->actor->initiatingCustomerId,
            'confirmed_at' => $scope->operation->clock->now()->utc(), 'confirmed_by' => $scope->operation->actor->operatorId,
            'effective_from' => $command->effectiveAt->utc(), 'changed_by' => $old === null ? null : $scope->operation->actor->operatorId,
            'changed_at' => $scope->operation->clock->now()->utc(), 'reason' => $command->note,
        ]);

        return $id;
    }

    private function applicable(TransactionScope $scope, string $customer, CarbonImmutable $at): stdClass
    {
        $roots = $scope->connection->table('referral_relationships')->where('referred_customer_id', $customer)->pluck('id');
        if ($roots->count() !== 1) {
            throw new ApplicationError('referral_attribution_requires_review');
        }
        $history = $scope->connection->table('referral_relationship_history')->where('relationship_id', $roots->first())
            ->where('relationship_status', 'Confirmed')->where('effective_from', '<=', $at)->orderByDesc('effective_from')->orderByDesc('version')->first();
        if ($history === null) {
            throw new ApplicationError('referral_history_requires_review');
        }

        return $history;
    }

    /** @return list<string> */
    private function travel(TransactionScope $scope, stdClass $p): array
    {
        $facts = $scope->connection->table('travel_day_facts')->where('participant_id', $p->id)->where('validity_status', 'Valid')->get();
        $dates = $facts->pluck('travel_date')->unique()->sort()->values()->all();
        if ($p->travel_status !== 'Travelled' || $p->completion_confirmed_at === null || $p->completion_confirmed_by === null
            || $facts->isEmpty() || $facts->contains(fn ($f) => $f->customer_id !== $p->customer_id || $f->source_type !== 'system_trip' || $f->verified_at === null || $f->verified_by === null)
            || max($dates) !== $p->actual_completed_on || max($dates) > BusinessDate::fromInstant($scope->operation->clock->now())->value
            || CarbonImmutable::parse($p->completion_confirmed_at) > $scope->operation->clock->now()) {
            throw new ApplicationError('referral_travel_requires_review');
        }

        return $dates;
    }

    private function membershipDecision(TransactionScope $scope, string $customer, CarbonImmutable $at): MembershipDecision
    {
        $db = $scope->connection;
        $dates = $db->table('travel_day_facts')->where('customer_id', $customer)->where('validity_status', 'Valid')->pluck('travel_date')->all();
        $bonus = $db->table('referral_bonus_days')->where('beneficiary_customer_id', $customer)->where('validity_status', 'Valid')->pluck('effective_date')->all();
        $grants = $db->table('manual_vip_grants')->where('customer_id', $customer)->get()->map(fn ($g) => new GrantEvidence($g->id,
            CarbonImmutable::parse($g->granted_at), CarbonImmutable::parse($g->effective_from), CarbonImmutable::parse($g->expires_at),
            $g->revoked_at === null ? null : CarbonImmutable::parse($g->revoked_at),
            $g->revoked_at === null ? null : BusinessDate::parse($db->selectOne('SELECT daily_membership.manual_vip_withdrawal_date(?) AS day', [$g->id])->day)))->all();

        return $this->membership->evaluateAt(new MembershipEvidence($dates, $bonus, $grants), $at);
    }

    private function impacts(TransactionScope $scope, string $customer): stdClass
    {
        $events = $scope->connection->table('referral_reward_events')->where('referred_customer_id_snapshot', $customer)->pluck('id')->all();

        return (object) ['event_ids' => $events,
            'ledger_ids' => $scope->connection->table('sun_transactions')->whereIn('referral_reward_event_id', $events)->pluck('id')->all(),
            'bonus_ids' => $scope->connection->table('referral_bonus_days')->where('referred_customer_id_snapshot', $customer)->pluck('id')->all(),
            'requires_review' => $events !== []];
    }

    private function notify(TransactionScope $scope, SourceReference $source, string $customer, string $type): void
    {
        $this->notifications->recordInTransaction($scope, new NotificationMessage($source, 'referral:'.$source->id.':'.$type, $customer, $type,
            new JsonObject((object) ['channel' => 'in_app', 'source_id' => $source->id])));
    }

    private function row(string $table, string $id): stdClass
    {
        return $this->evidence->db->table($table)->where('id', $id)->first() ?? throw new ApplicationError('referral_source_not_found');
    }
}
