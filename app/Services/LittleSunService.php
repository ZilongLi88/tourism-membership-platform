<?php

namespace App\Services;

use App\Enums\AuditActorKind;
use App\Models\SunTransaction;
use App\Support\Financial\FinancialContext;
use App\Support\Financial\FinancialLockSet;
use App\Support\Services\ActorContext;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use App\Support\Suns\Redemption;
use App\Support\Suns\ReturnDecision;
use App\Support\Suns\SunAuthority;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use stdClass;

/** Ledger effects only. Decision creation, policy activation and adjustments are not capabilities here. */
final readonly class LittleSunService
{
    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access,
        private FinancialContext $context, private SettingsService $settings, private SunAuthority $authority,
        private AuditWriter $audit, private NotificationService $notifications) {}

    public function balance(ActorContext $actor, string $customerId): string
    {
        if ($actor->kind !== AuditActorKind::Operator && $actor->initiatingCustomerId === null) {
            throw new ApplicationError('forbidden');
        }
        $this->access->customer($this->evidence->db, $actor, $customerId);
        $this->row('customers', $customerId);

        return $this->sum($customerId);
    }

    public function postOwnInTransaction(TransactionScope $scope, FinancialLockSet $locks, string $participantId, string $completionSource, OperationIds $ids): SunTransaction
    {
        $this->evidence->assertScope($scope);
        $this->access->admin($scope->connection, $scope->operation->actor);
        $p = $this->row('booking_participants', $participantId);
        $locks->assertContains($scope, $p->booking_id, $p->customer_id);
        $intent = new JsonObject((object) ['participant_id' => $p->id, 'completion_source' => $completionSource]);
        $target = new SourceReference(SourceType::BookingParticipant, $p->id);
        $source = 'own:'.$p->id;
        if ($existing = $this->replay($scope, $target, 'suns.own', $source, $intent, $ids)) {
            return $existing;
        }
        throw new ApplicationError('daily_own_source_required');
    }

    /** One immutable output per canonical day; caller owns membership preparation and aggregate finalization. */
    public function postOwnDayInTransaction(TransactionScope $scope, FinancialLockSet $locks, string $factId, string $membershipHistoryId, string $completionSource, OperationIds $ids): SunTransaction
    {
        $this->evidence->assertScope($scope);
        $this->access->admin($scope->connection, $scope->operation->actor);
        $fact = $this->row('travel_day_facts', $factId);
        $h = $this->row('membership_history', $membershipHistoryId);
        $p = $this->row('booking_participants', $fact->participant_id ?? '');
        $locks->assertContains($scope, $p->booking_id, $p->customer_id);
        $source = 'own-day:'.$factId;
        $target = new SourceReference(SourceType::TravelDayFact, $factId);
        $rate = $this->rate($h->new_level, false);
        $intent = new JsonObject((object) ['fact_id' => $factId, 'history_id' => $membershipHistoryId, 'participant_id' => $p->id,
            'booking_id' => $p->booking_id, 'customer_id' => $p->customer_id, 'business_date' => $fact->travel_date,
            'completion_source' => $completionSource, 'rate' => $rate, 'rule_version' => 'own-daily-v1', 'quantity' => $rate]);
        if ($existing = $this->replay($scope, $target, 'suns.own-day', $source, $intent, $ids)) {
            return $existing;
        }
        if ($fact->customer_id !== $p->customer_id || $fact->source_type !== 'system_trip' || $fact->validity_status !== 'Valid'
            || $p->travel_status !== 'Travelled' || $p->completion_confirmed_at === null || $p->completion_confirmed_by === null
            || $p->completion_source_key !== $completionSource || $p->actual_completed_on === null || $fact->travel_date > $p->actual_completed_on
            || $p->own_reward_rule_version !== 'own-daily-v1' || $p->own_eligibility_outcome !== 'Eligible' || $p->own_settled_at !== null
            || $h->customer_id !== $p->customer_id || $h->change_type !== 'daily_evaluation' || $h->evaluated_on !== $fact->travel_date
            || $h->source_reference !== $source || $h->new_member_status !== 'Active' || $h->rule_version !== 'own-daily-v1'
            || CarbonImmutable::parse($p->completion_confirmed_at) > $scope->operation->clock->now()
            || $fact->travel_date > BusinessDate::fromInstant($scope->operation->clock->now())->value) {
            throw new ApplicationError('invalid_daily_reward_evidence');
        }

        // P01 and uncertain same-day registration remain review-only. A dated VIP result is not spending/earning authority.
        $db = $scope->connection;
        $customer = $this->row('customers', $p->customer_id);
        $first = $db->table('travel_day_facts')->where('participant_id', $p->id)->where('validity_status', 'Valid')->min('travel_date');
        if ($customer->registered_at === null || $customer->member_status !== 'Active'
            || BusinessDate::fromInstant(CarbonImmutable::parse($customer->registered_at))->value >= $first
            || $db->table('membership_history')->where('customer_id', $p->customer_id)->where('change_type', 'registration_status')
                ->where('new_member_status', 'Inactive')->where('effective_at', '>=', BusinessDate::parse($fact->travel_date)->midnightUtc())->exists()) {
            throw new ApplicationError('own_eligibility_requires_review');
        }

        return $this->post($scope, $ids, $target, 'suns.own-day', $source, $intent, [
            'customer_id' => $p->customer_id, 'transaction_type' => 'own_travel_reward', 'signed_suns' => ExactNumbers::suns((string) $rate),
            'source_booking_id' => $p->booking_id, 'source_participant_id' => $p->id, 'source_travel_day_fact_id' => $factId,
            'membership_history_id' => $h->id, 'membership_level_snapshot' => $h->new_level, 'reward_rate' => $rate,
            'reward_rule_version' => 'own-daily-v1', 'business_date' => $fact->travel_date,
        ]);
    }

    public function postReferralInTransaction(TransactionScope $scope, FinancialLockSet $locks, string $eventId, ?string $authorityReference, OperationIds $ids): SunTransaction
    {
        $this->evidence->assertScope($scope);
        $this->access->admin($scope->connection, $scope->operation->actor);
        $event = $this->row('referral_reward_events', $eventId);
        $history = $this->row('referral_relationship_history', $event->relationship_history_id);
        $p = $this->row('booking_participants', $event->participant_id);
        $locks->assertContains($scope, $p->booking_id, $event->referrer_customer_id_snapshot, $history->relationship_id);
        $intent = new JsonObject((object) ['event_id' => $event->id, 'source_key' => $event->source_key, 'authority_reference' => $authorityReference]);
        $this->authority->verify($scope, 'referral.post', $authorityReference, $intent);
        $target = new SourceReference(SourceType::ReferralRewardEvent, $event->id);
        $source = 'referral:'.$event->id;
        if ($existing = $this->replay($scope, $target, 'suns.referral', $source, $intent, $ids)) {
            return $existing;
        }
        $this->registeredAtSnapshot($event->referrer_customer_id_snapshot, $event->eligibility_snapshot_at, $scope->operation->clock->now()->toIso8601String());
        $days = $this->travelDays($scope, $p);
        $root = $this->row('referral_relationships', $history->relationship_id);
        $rate = $this->rate($event->membership_level_snapshot, true);
        $quantity = ExactNumbers::suns((string) BigInteger::of($days)->multipliedBy($rate));
        if ($event->eligibility_outcome !== 'Eligible' || $event->registration_state_snapshot !== 'Member' || $event->member_status_snapshot !== 'Active'
            || $event->referred_customer_id_snapshot !== $p->customer_id || $root->referred_customer_id !== $p->customer_id
            || $history->new_referrer_customer_id !== $event->referrer_customer_id_snapshot
            || $event->event_business_date !== $p->actual_completed_on || $event->qualifying_travel_days !== $days
            || $event->reward_rate !== $rate || $event->calculated_suns !== $quantity || $event->bonus_day_outcome === 'PendingDecision') {
            throw new ApplicationError('invalid_referral_evidence');
        }

        return $this->post($scope, $ids, $target, 'suns.referral', $source, $intent, [
            'customer_id' => $event->referrer_customer_id_snapshot, 'transaction_type' => 'referral_travel_reward', 'signed_suns' => $quantity,
            'source_booking_id' => $p->booking_id, 'source_participant_id' => $p->id, 'referral_reward_event_id' => $event->id,
            'membership_level_snapshot' => $event->membership_level_snapshot, 'reward_rate' => $rate,
            'reward_rule_version' => $event->reward_rule_version, 'business_date' => $event->event_business_date,
        ]);
    }

    public function redeemInTransaction(TransactionScope $scope, FinancialLockSet $locks, Redemption $command, OperationIds $ids): SunTransaction
    {
        $this->evidence->assertScope($scope);
        $locks->assertContains($scope, $command->bookingId, $command->ownerId);
        $intent = $command->json();
        $this->authority->verify($scope, 'redemption', $command->authorityReference, $intent);
        $target = new SourceReference(SourceType::Booking, $command->bookingId);
        $action = 'suns.redeemed.'.strtolower($command->ownerId);
        $source = 'redemption:'.hash('sha256', $command->sourceIdentity);
        if ($existing = $this->replay($scope, $target, $action, $source, $intent, $ids)) {
            return $existing;
        }
        if (BigInteger::of($this->sum($command->ownerId))->isLessThan($command->quantity)) {
            throw new ApplicationError('insufficient_suns');
        }
        $now = $scope->operation->clock->now()->utc();
        $setting = $this->settings->effectiveSunValue($now);
        $value = ExactNumbers::sunValue($setting->getAttribute('value'));
        $amounts = [];
        foreach ($command->allocations as $id => $quantity) {
            $p = $this->row('booking_participants', $id);
            if ($p->booking_id !== strtolower($command->bookingId)) {
                throw new ApplicationError('allocation_ownership_conflict');
            }
            $amounts[$id] = ExactNumbers::allocationAmount($quantity, $value);
            if (BigDecimal::of($p->sun_discount_amount_total)->plus($amounts[$id])->isGreaterThan($p->tour_fee_amount)) {
                throw new ApplicationError('tour_fee_exceeded');
            }
            ExactNumbers::suns((string) BigInteger::of($p->suns_used_total)->plus($quantity));
        }
        $entry = $this->post($scope, $ids, $target, $action, $source, $intent, [
            'customer_id' => strtolower($command->ownerId), 'transaction_type' => 'redemption', 'signed_suns' => -$command->quantity,
            'source_booking_id' => strtolower($command->bookingId), 'sun_value_snapshot' => $value,
            'nzd_amount_snapshot' => ExactNumbers::money(ExactNumbers::sumMoney(array_values($amounts))), 'setting_version_id' => $setting->getKey(),
            'business_date' => BusinessDate::fromInstant($now)->value,
        ]);
        foreach ($command->allocations as $id => $quantity) {
            $p = $this->row('booking_participants', $id);
            $scope->connection->table('sun_redemption_allocations')->insert([
                'id' => $ids->for('allocation:'.$source.':'.$id), 'redemption_transaction_id' => $entry->getKey(), 'participant_id' => $id,
                'suns_used' => $quantity, 'sun_value_snapshot' => $value, 'sun_discount_amount' => $amounts[$id],
                'setting_version_id' => $setting->getKey(), 'allocated_at' => $now->format('Y-m-d H:i:s.uP'),
                'allocation_source_key' => $source.':'.$id,
            ]);
            $scope->connection->table('booking_participants')->where('id', $id)->update([
                'suns_used_total' => ExactNumbers::suns((string) BigInteger::of($p->suns_used_total)->plus($quantity)),
                'sun_discount_amount_total' => ExactNumbers::money((string) BigDecimal::of($p->sun_discount_amount_total)->plus($amounts[$id])->toScale(2)),
            ]);
        }

        return $entry;
    }

    public function returnSuns(OperationContext $operation, ReturnDecision $command): SunTransaction
    {
        $ids = new OperationIds;

        return (new Transactions($this->evidence->db))->run($operation, function ($scope) use ($command, $ids) {
            $operator = $this->access->admin($scope->connection, $scope->operation->actor);
            $allocation = $this->row('sun_redemption_allocations', $command->allocationId);
            $debit = $this->row('sun_transactions', $allocation->redemption_transaction_id);
            $this->context->lockSet($scope, [$debit->source_booking_id], [$debit->customer_id]);
            $this->access->admin($scope->connection, $scope->operation->actor);
            $target = new SourceReference(SourceType::SunRedemptionAllocation, $allocation->id);
            $source = 'return:'.hash('sha256', $allocation->id.':'.$scope->operation->operationKey);
            if ($existing = $this->replay($scope, $target, 'suns.returned', $source, $command->json(), $ids)) {
                return $existing;
            }
            $pending = $scope->connection->table('sun_returns')->where('original_allocation_id', $allocation->id)
                ->where('operation_key', $scope->operation->operationKey)->first();
            if ($pending !== null && ($pending->return_suns !== $command->quantity || $pending->cancellation_audit_id !== strtolower($command->cancellationAuditId)
                || $pending->refund_id !== ($command->refundId === null ? null : strtolower($command->refundId)) || $pending->reason !== $command->reason
                || $pending->status === 'Succeeded' || $pending->executed_at !== null)) {
                throw new ApplicationError('idempotency_conflict');
            }
            $p = $this->row('booking_participants', $allocation->participant_id);
            $booking = $this->row('bookings', $p->booking_id);
            $departure = $this->row('departures', $booking->departure_id);
            $audit = $this->row('audit_logs', $command->cancellationAuditId);
            $now = $scope->operation->clock->now()->utc();
            $decisionAt = $pending === null ? $now : CarbonImmutable::parse($pending->confirmed_at);
            $after = json_decode($audit->after_values ?? '{}', false, 512, JSON_THROW_ON_ERROR);
            $cancelled = ($after->travel_status ?? $after->status ?? null) === 'Cancelled';
            if ($debit->transaction_type !== 'redemption' || $debit->source_booking_id !== $p->booking_id || $p->travel_status !== 'Cancelled'
                || ($pending === null && ($booking->status === 'Completed' || in_array($departure->status, ['InProgress', 'Completed'], true)))
                || $departure->starts_at === null || $decisionAt >= CarbonImmutable::parse($departure->starts_at) || $decisionAt > $now
                || $audit->actor_kind !== 'Operator' || $audit->performed_by === null || $audit->operation_key !== $scope->operation->operationKey
                || ! in_array($audit->action, ['cancel', 'booking.cancelled', 'participant.cancelled'], true) || ! $cancelled
                || CarbonImmutable::parse($audit->performed_at) > $decisionAt
                || ! (($audit->entity_type === 'BookingParticipant' && $audit->entity_id === $p->id) || ($audit->entity_type === 'Booking' && $audit->entity_id === $booking->id))) {
                throw new ApplicationError('invalid_cancellation_evidence');
            }
            if ($command->refundId !== null) {
                $refund = $this->row('refunds', $command->refundId);
                if ($refund->participant_id !== $p->id || $refund->booking_id !== $p->booking_id) {
                    throw new ApplicationError('refund_ownership_conflict');
                }
            }
            $reserved = $scope->connection->table('sun_returns')->where('original_allocation_id', $allocation->id)->when($pending !== null, fn ($q) => $q->where('id', '<>', $pending->id))->sum('return_suns');
            if (BigInteger::of((string) $reserved)->plus($command->quantity)->isGreaterThan($allocation->suns_used)) {
                throw new ApplicationError('sun_return_exceeds_allocation');
            }
            $id = $pending->id ?? $ids->for('return');
            if ($pending === null) {
                $scope->connection->table('sun_returns')->insert([
                    'id' => $id, 'original_allocation_id' => $allocation->id, 'refund_id' => $command->refundId, 'cancellation_audit_id' => $audit->id,
                    'operation_key' => $scope->operation->operationKey, 'return_suns' => $command->quantity, 'confirmed_by' => $operator,
                    'confirmed_at' => $now->format('Y-m-d H:i:s.uP'), 'reason' => $command->reason, 'status' => 'Pending',
                ]);
            }
            $scope->connection->table('sun_returns')->where('id', $id)->update([
                'status' => 'Succeeded', 'failure_information' => null,
                'executed_at' => $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP'),
            ]);
            $this->audit->recordInTransaction($scope, $ids->for('return.result'), new SourceReference(SourceType::SunReturn, $id),
                'suns.return-executed', $command->reason,
                new JsonObject((object) ['status' => $pending->status ?? 'Pending', 'executed_at' => null]),
                new JsonObject((object) ['status' => 'Succeeded', 'return_suns' => $command->quantity]));

            return $this->post($scope, $ids, $target, 'suns.returned', $source, $command->json(), [
                'customer_id' => $debit->customer_id, 'transaction_type' => 'redemption_refund', 'signed_suns' => $command->quantity,
                'source_booking_id' => $p->booking_id, 'source_participant_id' => $p->id, 'original_redemption_id' => $debit->id,
                'sun_return_id' => $id, 'sun_value_snapshot' => $allocation->sun_value_snapshot, 'setting_version_id' => $allocation->setting_version_id,
                'business_date' => BusinessDate::fromInstant($now)->value,
            ]);
        });
    }

    private function row(string $table, string $id): stdClass
    {
        return $this->evidence->db->table($table)->where('id', $id)->first() ?? throw new ApplicationError('sun_source_not_found');
    }

    private function sum(string $owner): string
    {
        return $this->evidence->db->table('sun_transactions')->where('customer_id', $owner)->selectRaw('coalesce(sum(signed_suns),0)::text AS amount')->first()->amount;
    }

    private function registeredAtSnapshot(string $owner, string $snapshot, ?string $latest): void
    {
        $customer = $this->row('customers', $owner);
        if ($customer->registered_at === null || $latest === null || CarbonImmutable::parse($customer->registered_at) > CarbonImmutable::parse($snapshot)
            || CarbonImmutable::parse($snapshot) > CarbonImmutable::parse($latest)) {
            throw new ApplicationError('invalid_membership_evidence');
        }
    }

    private function rate(?string $level, bool $referral): int
    {
        return match ($level) {
            'Normal' => $referral ? 1 : 2,
            'VIP' => $referral ? 2 : 4,
            default => throw new ApplicationError('invalid_membership_evidence'),
        };
    }

    private function travelDays(TransactionScope $scope, stdClass $p): int
    {
        if ($p->travel_status !== 'Travelled' || $p->completion_confirmed_at === null || $p->completion_confirmed_by === null
            || $p->actual_completed_on === null || $p->completion_source_key === null
            || CarbonImmutable::parse($p->completion_confirmed_at) > $scope->operation->clock->now()) {
            throw new ApplicationError('invalid_completion_evidence');
        }
        $facts = $scope->connection->table('travel_day_facts')->where('participant_id', $p->id)->where('validity_status', 'Valid')->get();
        if ($facts->isEmpty() || $facts->contains(fn ($fact) => $fact->customer_id !== $p->customer_id || $fact->source_type !== 'system_trip')
            || $facts->max('travel_date') !== $p->actual_completed_on) {
            throw new ApplicationError('invalid_travel_evidence');
        }

        return $facts->pluck('travel_date')->unique()->count();
    }

    private function replay(TransactionScope $scope, SourceReference $target, string $action, string $source, JsonObject $intent, OperationIds $ids): ?SunTransaction
    {
        $action .= ':'.$target->id;
        $input = $this->evidence->input($scope->operation, $intent);
        $receipt = $this->evidence->replay($scope, $target->type, $target->id, $action, $input);
        if ($receipt !== null) {
            return SunTransaction::on($scope->connection->getName())->findOrFail($receipt->id);
        }
        $existing = $scope->connection->table('sun_transactions')->where('source_key', $source)->first();
        if ($existing === null) {
            return null;
        }
        $audit = $scope->connection->table('audit_logs')->where('entity_type', 'SunTransaction')->where('entity_id', $existing->id)->where('action', 'suns.source')->first();
        if ($audit === null) {
            throw new ApplicationError('sun_source_requires_review');
        }
        $intent->assertSame(new JsonObject(json_decode($audit->after_values, false, 512, JSON_THROW_ON_ERROR)->intent));
        $this->evidence->record($scope, $ids, $target, $action, 'Replay original Sun posting', $input, new JsonObject((object) ['id' => $existing->id]));

        return SunTransaction::on($scope->connection->getName())->findOrFail($existing->id);
    }

    /** @param array<string, mixed> $values */
    private function post(TransactionScope $scope, OperationIds $ids, SourceReference $target, string $action, string $source, JsonObject $intent, array $values): SunTransaction
    {
        $action .= ':'.$target->id;
        $id = $ids->for('ledger:'.$source);
        $scope->connection->table('sun_transactions')->insert($values + ['id' => $id, 'operation_key' => $scope->operation->operationKey,
            'source_key' => $source, 'posted_at' => $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP')]);
        $ledger = new SourceReference(SourceType::SunTransaction, $id);
        $this->audit->recordInTransaction($scope, $ids->for('source:'.$source), $ledger, 'suns.source', 'Verified immutable Sun source',
            after: new JsonObject((object) ['intent' => $intent->object()]));
        $this->evidence->record($scope, $ids, $target, $action, 'Recorded explicit Sun effect', $this->evidence->input($scope->operation, $intent), new JsonObject((object) ['id' => $id]));
        $this->notifications->recordInTransaction($scope, new NotificationMessage($ledger, $action, $values['customer_id'], 'suns.changed',
            new JsonObject((object) ['channel' => 'in_app', 'transaction_id' => $id, 'signed_suns' => $values['signed_suns']])));

        return SunTransaction::on($scope->connection->getName())->findOrFail($id);
    }
}
