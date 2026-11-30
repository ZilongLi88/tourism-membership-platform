<?php

namespace App\Services;

use App\Models\MembershipHistory;
use App\Support\Bookings\BookingMembershipContext;
use App\Support\Financial\FinancialLockSet;
use App\Support\Membership\GrantEvidence;
use App\Support\Membership\MembershipDecision;
use App\Support\Membership\MembershipEvidence;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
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
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use stdClass;

final readonly class MembershipService
{
    public function __construct(private ServiceEvidence $evidence, private PostgresLocks $locks, private ServiceAccess $access, private NotificationService $notifications) {}

    /** Pure qualification calculation. Supplied facts are already verified/valid, not benefit authorization. */
    public function evaluateAt(MembershipEvidence $evidence, CarbonImmutable $at): MembershipDecision
    {
        return $this->evaluateOnDate($evidence, BusinessDate::fromInstant($at), $at);
    }

    private function evaluateOnDate(MembershipEvidence $evidence, BusinessDate $date, CarbonImmutable $processedAt): MembershipDecision
    {
        $lower = $date->rollingLowerBoundary();
        $inside = static function (string $value) use ($date, $lower): bool {
            $day = BusinessDate::parse($value)->value;

            return $day > $lower->value && $day <= $date->value;
        };
        $actual = count(array_unique(array_filter($evidence->travelDates, $inside)));
        $bonus = count(array_filter($evidence->bonusDates, $inside));
        $grants = array_values(array_filter($evidence->grants, static fn (GrantEvidence $grant): bool => $grant->coversDate($date)));
        if (count($grants) > 1) {
            throw new ApplicationError('membership_evidence_requires_review');
        }
        $rolling = $actual + $bonus >= 12 ? 'VIP' : 'Normal';

        return new MembershipDecision($processedAt->utc(), $date, $lower, $actual, $bonus, $rolling, $grants === [] ? $rolling : 'VIP', $grants[0]->id ?? null);
    }

    /** Caller holds the Customer lock; factual date and real processing instant are separate. */
    public function membershipAtDate(TransactionScope $scope, string $customerId, BusinessDate $date): MembershipDecision
    {
        $this->evidence->assertScope($scope);
        $this->access->customer($scope->connection, $scope->operation->actor, $customerId);

        return $this->evaluateCustomerAtDate($scope, $customerId, $date);
    }

    /** Internal booking-pricing collaborator; not a general Customer membership read. */
    public function membershipForBooking(TransactionScope $scope, BookingMembershipContext $booking, string $customerId, BusinessDate $date): MembershipDecision
    {
        $this->evidence->assertScope($scope);
        $traveler = $booking->traveler($scope, $customerId);
        $at = $scope->operation->clock->now()->utc();
        if ($traveler->newGuest) {
            if ($date->value > BusinessDate::fromInstant($at)->value) {
                throw new ApplicationError('future_membership_evidence');
            }

            return $this->evaluateOnDate(new MembershipEvidence([], []), $date, $at);
        }

        return $this->evaluateCustomerAtDate($scope, $traveler->id, $date);
    }

    private function evaluateCustomerAtDate(TransactionScope $scope, string $customerId, BusinessDate $date): MembershipDecision
    {
        $db = $scope->connection;
        $at = $scope->operation->clock->now()->utc();
        if ($date->value > BusinessDate::fromInstant($at)->value) {
            throw new ApplicationError('future_membership_evidence');
        }
        $dates = $db->table('travel_day_facts')->where('customer_id', $customerId)->where('validity_status', 'Valid')
            ->where('travel_date', '>', $date->rollingLowerBoundary()->value)->where('travel_date', '<=', $date->value)->pluck('travel_date')->all();
        $bonus = $db->table('referral_bonus_days')->where('beneficiary_customer_id', $customerId)->where('validity_status', 'Valid')
            ->where('effective_date', '>', $date->rollingLowerBoundary()->value)->where('effective_date', '<=', $date->value)->pluck('effective_date')->all();
        $grants = $db->table('manual_vip_grants')->where('customer_id', $customerId)->get()->map(fn ($g) => new GrantEvidence(
            $g->id, CarbonImmutable::parse($g->granted_at), CarbonImmutable::parse($g->effective_from), CarbonImmutable::parse($g->expires_at),
            $g->revoked_at === null ? null : CarbonImmutable::parse($g->revoked_at),
            $g->revoked_at === null ? null : BusinessDate::parse($db->selectOne('SELECT daily_membership.manual_vip_withdrawal_date(?) AS day', [$g->id])->day),
        ))->all();

        return $this->evaluateOnDate(new MembershipEvidence($dates, $bonus, $grants), $date, $at);
    }

    /** Persists a daily source decision, not a workflow or a grant of benefit authority. */
    public function recordDailyInTransaction(TransactionScope $scope, FinancialLockSet $locks, string $factId, OperationIds $ids): MembershipHistory
    {
        $this->evidence->assertScope($scope);
        $operator = $this->access->admin($scope->connection, $scope->operation->actor);
        $db = $scope->connection;
        $fact = $db->table('travel_day_facts')->where('id', $factId)->first();
        $p = $fact === null ? null : $db->table('booking_participants')->where('id', $fact->participant_id)->first();
        if ($fact === null || $p === null || $fact->customer_id !== $p->customer_id) {
            throw new ApplicationError('invalid_travel_evidence');
        }
        $locks->assertContains($scope, $p->booking_id, $p->customer_id);
        $source = 'own-day:'.$factId;
        $action = 'membership.daily:'.$factId;
        $intent = new JsonObject((object) ['fact_id' => $factId, 'customer_id' => $fact->customer_id, 'participant_id' => $p->id,
            'business_date' => $fact->travel_date, 'completion_source' => $p->completion_source_key]);
        $input = $this->evidence->input($scope->operation, $intent);
        $replay = $this->evidence->replay($scope, SourceType::TravelDayFact, $factId, $action, $input);
        if ($replay !== null) {
            return MembershipHistory::on($db->getName())->findOrFail($replay->id);
        }
        $existing = $db->table('membership_history')->where('customer_id', $p->customer_id)->where('operation_key', $source)->where('change_type', 'daily_evaluation')->first();
        if ($existing !== null) {
            $audit = $db->table('audit_logs')->where('entity_type', 'MembershipHistory')->where('entity_id', $existing->id)->where('action', 'membership.daily-intent')->first();
            if ($audit === null) {
                throw new ApplicationError('membership_evidence_requires_review');
            }
            $intent->assertSame(new JsonObject(json_decode($audit->after_values, false, 512, JSON_THROW_ON_ERROR)->intent));
            $history = MembershipHistory::on($db->getName())->findOrFail($existing->id);
        } else {
            if ($fact->source_type !== 'system_trip' || $fact->validity_status !== 'Valid' || $p->travel_status !== 'Travelled'
                || $p->completion_confirmed_at === null || $p->completion_confirmed_by === null || $p->completion_source_key === null
                || $p->actual_completed_on === null || $fact->travel_date > $p->actual_completed_on
                || CarbonImmutable::parse($p->completion_confirmed_at) > $scope->operation->clock->now()) {
                throw new ApplicationError('invalid_completion_evidence');
            }
            $date = BusinessDate::parse($fact->travel_date);
            $decision = $this->membershipAtDate($scope, $p->customer_id, $date);
            $customer = $db->table('customers')->where('id', $p->customer_id)->first();
            if ($customer === null) {
                throw new ApplicationError('customer_not_found');
            }
            // Qualification is independent of registration/benefit entitlement. Unknown historical status stays NULL.
            $end = $date->midnightUtc()->setTimezone('Pacific/Auckland')->addDay()->utc();
            $status = $db->table('membership_history')->where('customer_id', $p->customer_id)->where('change_type', 'registration_status')
                ->where('effective_at', '<', $end)->orderByDesc('effective_at')->first();
            $memberStatus = $status?->new_member_status;
            if ($status === null && $customer->registered_at !== null
                && BusinessDate::fromInstant(CarbonImmutable::parse($customer->registered_at))->value < $date->value
                && ! $db->table('membership_history')->where('customer_id', $p->customer_id)->where('change_type', 'registration_status')->where('effective_at', '>=', $end)->exists()) {
                $memberStatus = $customer->member_status;
            }
            $id = $ids->for('membership:'.$source);
            $db->table('membership_history')->insert(get_object_vars($decision->json()->object()) + [
                'id' => $id, 'customer_id' => $p->customer_id, 'change_type' => 'daily_evaluation', 'new_member_status' => $memberStatus,
                'effective_at' => $date->midnightUtc(), 'recorded_at' => $scope->operation->clock->now()->utc(),
                'changed_by' => $operator, 'rule_version' => 'own-daily-v1', 'boundary_rule_version' => 'auckland-calendar-v1',
                'source_reference' => $source, 'operation_key' => $source, 'reason' => 'Verified daily Own qualification',
            ]);
            $this->evidence->record($scope, $ids, new SourceReference(SourceType::MembershipHistory, $id), 'membership.daily-source:'.$factId,
                'Original daily decision evidence', $input, new JsonObject((object) ['id' => $id]));
            // Dedicated immutable provenance contains the exact source intent independently of request identity.
            (new AuditWriter)->recordInTransaction($scope, $ids->for('daily-intent:'.$source),
                new SourceReference(SourceType::MembershipHistory, $id), 'membership.daily-intent', 'Canonical daily source',
                after: new JsonObject((object) ['intent' => $intent->object(), 'evidence' => (object) [
                    'travel_facts' => $db->table('travel_day_facts')->where('customer_id', $p->customer_id)->where('validity_status', 'Valid')
                        ->where('travel_date', '>', $decision->lower->value)->where('travel_date', '<=', $date->value)->orderBy('id')->get(['id', 'travel_date'])->all(),
                    'bonus_facts' => $db->table('referral_bonus_days')->where('beneficiary_customer_id', $p->customer_id)->where('validity_status', 'Valid')
                        ->where('effective_date', '>', $decision->lower->value)->where('effective_date', '<=', $date->value)->orderBy('id')->get(['id', 'effective_date'])->all(),
                    'manual_grant' => $decision->grantId === null ? null : $db->table('manual_vip_grants')->where('id', $decision->grantId)
                        ->first(['id', 'granted_at', 'effective_from', 'expires_at', 'revoked_at']),
                ]]));
            $history = MembershipHistory::on($db->getName())->findOrFail($id);
        }
        $this->evidence->record($scope, $ids, new SourceReference(SourceType::TravelDayFact, $factId), $action,
            'Dated membership recorded', $input, new JsonObject((object) ['id' => $history->id]));

        return $history;
    }

    public function recordChangeInTransaction(TransactionScope $scope, string $customerId, string $reason, OperationIds $ids, ?string $occurrence = null): stdClass
    {
        $this->evidence->assertScope($scope);
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Evaluation reason is required.');
        }
        $db = $scope->connection;
        $this->access->customer($db, $scope->operation->actor, $customerId);
        // The owning service acquired this Customer lock before entering this collaborator.
        $action = 'membership.evaluated'.($occurrence === null ? '' : ':'.$occurrence);
        $input = $this->evidence->input($scope->operation, new JsonObject((object) ['customer_id' => $customerId, 'reason' => $reason]));
        $replay = $this->evidence->replay($scope, SourceType::Customer, $customerId, $action, $input);
        if ($replay !== null) {
            return $replay;
        }
        $customer = $db->table('customers')->where('id', $customerId)->first();
        if ($customer === null) {
            throw new ApplicationError('customer_not_found');
        }
        $at = $scope->operation->clock->now()->utc();
        $day = BusinessDate::fromInstant($at);
        $lower = $day->rollingLowerBoundary();
        $dates = $db->table('travel_day_facts')->where('customer_id', $customerId)->where('validity_status', 'Valid')
            ->where('travel_date', '>', $lower->value)->where('travel_date', '<=', $day->value)->distinct()->pluck('travel_date')->all();
        $bonus = $db->table('referral_bonus_days')->where('beneficiary_customer_id', $customerId)->where('validity_status', 'Valid')
            ->where('effective_date', '>', $lower->value)->where('effective_date', '<=', $day->value)->pluck('effective_date')->all();
        $grants = $db->table('manual_vip_grants')->where('customer_id', $customerId)->get()->map(fn ($row) => new GrantEvidence(
            $row->id, CarbonImmutable::parse($row->granted_at), CarbonImmutable::parse($row->effective_from), CarbonImmutable::parse($row->expires_at),
            $row->revoked_at === null ? null : CarbonImmutable::parse($row->revoked_at),
            $row->revoked_at === null ? null : BusinessDate::parse($db->selectOne('SELECT daily_membership.manual_vip_withdrawal_date(?) AS day', [$row->id])->day),
        ))->all();
        $decision = $this->evaluateAt(new MembershipEvidence($dates, $bonus, $grants), $at);
        $previous = $db->table('membership_history')->where('customer_id', $customerId)->where('change_type', '<>', 'daily_evaluation')->whereNotNull('evaluated_at')
            ->orderByDesc('evaluated_at')->orderByDesc('recorded_at')->orderByDesc('id')->first();
        if ($previous !== null && CarbonImmutable::parse($previous->evaluated_at) > $at) {
            throw new ApplicationError('historical_evaluation_requires_review');
        }
        $values = get_object_vars($decision->json()->object());
        $changes = [];
        if ($previous === null || $previous->new_level !== $decision->level) {
            $changes[] = 'level';
        }
        if ($previous !== null && ($previous->qualification_source !== $values['qualification_source'] || $previous->manual_grant_id !== $decision->grantId)) {
            $changes[] = 'qualification_source';
        }
        if ($previous !== null && $customer->member_status !== null && $previous->new_member_status !== $customer->member_status) {
            $changes[] = 'registration_status';
        }
        $historyIds = [];
        foreach ($changes as $change) {
            $id = $ids->for('membership:'.$customerId.':'.$change.($occurrence === null ? '' : ':'.$occurrence));
            $db->table('membership_history')->insert($values + [
                'id' => $id, 'customer_id' => $customerId, 'change_type' => $change,
                'old_member_status' => $previous?->new_member_status, 'new_member_status' => $customer->member_status,
                'old_level' => $previous?->new_level, 'effective_at' => $at->format('Y-m-d H:i:s.uP'),
                'recorded_at' => $db->raw('clock_timestamp()'), 'changed_by' => $scope->operation->actor->operatorId,
                'rule_version' => $scope->operation->ruleVersion, 'boundary_rule_version' => 'auckland-calendar-v1',
                'source_reference' => 'membership:'.hash('sha256', $scope->operation->operationKey.($occurrence === null ? '' : ':'.$occurrence)),
                'reason' => $reason, 'operation_key' => $scope->operation->operationKey,
            ]);
            $historyIds[] = $id;
        }
        $result = new JsonObject((object) ['decision' => $decision->json()->object(), 'history_ids' => $historyIds]);
        $target = new SourceReference(SourceType::Customer, $customerId);
        // Also records no-change decisions, so later retries cannot reinterpret them using new facts/time.
        $this->evidence->record($scope, $ids, $target, $action, $reason, $input, $result);
        if ($changes !== [] && ($previous !== null || $decision->level === 'VIP')) {
            $this->notifications->recordInTransaction($scope, new NotificationMessage($target,
                'membership:'.hash('sha256', $scope->operation->operationKey.($occurrence === null ? '' : ':'.$occurrence)), $customerId, 'membership_changed',
                new JsonObject((object) ['channel' => 'in_app', 'level' => $decision->level, 'source' => $values['qualification_source'], 'business_date' => $day->value])));
        }

        return $result->object();
    }

    public function reevaluateCustomer(OperationContext $operation, string $customerId, string $reason): stdClass
    {
        $ids = new OperationIds;

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($customerId, $reason, $ids) {
            $this->access->customer($scope->connection, $scope->operation->actor, $customerId);
            $this->locks->customers($scope, [$customerId]);

            return $this->recordChangeInTransaction($scope, $customerId, $reason, $ids);
        });
    }
}
