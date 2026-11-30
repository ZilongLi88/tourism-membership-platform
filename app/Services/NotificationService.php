<?php

namespace App\Services;

use App\Enums\AuditActorKind;
use App\Models\NotificationRecord;
use App\Support\Notifications\ProcessingFailure;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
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
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/** Atomic producer plus internal in-app processing. No renderer, queue or external transport. */
final class NotificationService
{
    public function recordInTransaction(TransactionScope $scope, NotificationMessage $message): NotificationRecord
    {
        $message->source->assertExists($scope);
        $db = $scope->connection;
        if (! $db->table('customers')->where('id', $message->recipientCustomerId)->exists()) {
            throw new ApplicationError('recipient_not_found');
        }
        // PostgreSQL ON CONFLICT waits for a competing producer without aborting this transaction.
        // The database unique key, not a preflight existence query, arbitrates replay.
        $db->table('notifications')->insertOrIgnore([
            'id' => $message->id,
            'source_type' => $message->source->type->value,
            'source_id' => $message->source->id,
            'source_key' => $message->sourceKey,
            'recipient_customer_id' => $message->recipientCustomerId,
            'notification_type' => $message->type,
            'payload' => $message->payload->json,
            'created_at' => $scope->operation->clock->now()->utc()->format('Y-m-d H:i:s.uP'),
            'delivery_status' => 'Pending',
            'attempt_count' => 0,
        ]);
        $record = NotificationRecord::on($db->getName())
            ->where('source_key', $message->sourceKey)
            ->where('recipient_customer_id', $message->recipientCustomerId)
            ->where('notification_type', $message->type)->firstOrFail();
        if ($record->source_type !== $message->source->type->value || $record->source_id !== $message->source->id) {
            throw new ApplicationError('idempotency_conflict');
        }
        $message->payload->assertSame(new JsonObject($record->getAttribute('payload')));

        return $record;
    }

    private const TYPES = [
        'customer.registered', 'customer.guest-registered', 'customer.profile-updated', 'membership_changed', 'manual_vip_granted',
        'booking.created', 'booking.confirmed', 'booking.cancelled', 'participant.cancelled',
        'tour.created', 'catalog.amended', 'departure.created', 'departure.published', 'departure.cancelled',
        'travel.start-captured', 'travel.participant-confirmed', 'travel.participant-settled', 'travel.departure-finalized', 'travel.evidence-corrected',
        'payment.recorded', 'refund.authorized', 'refund.execution-recorded', 'refund.reconciled', 'suns.changed',
        'referral_established', 'referral_corrected', 'referral_review', 'referral_settled',
        'activity.created', 'activity.published', 'activity.amended', 'activity.archived', 'activity.registration-confirmed', 'activity.registration-cancelled',
    ];

    /** @return list<stdClass> Read-only identities, never claim tokens or transport destinations. */
    public function deliveryCandidates(OperationContext $operation, ?int $limit = null): array
    {
        $this->worker($operation);
        $limits = $this->limits();
        $limit ??= $limits['batch_size'];
        if ($limit < 1 || $limit > $limits['batch_size']) {
            throw new InvalidArgumentException('Candidate limit must fit the configured batch.');
        }
        $at = $operation->clock->now()->utc()->format('Y-m-d H:i:s.uP');

        return app(ServiceEvidence::class)->db->table('notifications')->where('payload->channel', 'in_app')
            ->whereIn('notification_type', self::TYPES)->where('created_at', '<=', $at)
            ->where('attempt_count', '<', $limits['max_attempts'])
            ->where(function ($query) use ($at) {
                $query->whereIn('delivery_status', ['Pending', 'Failed'])
                    ->orWhere(fn ($q) => $q->where('delivery_status', 'Processing')->where('lease_expires_at', '<=', $at));
            })->orderBy('created_at')->orderBy('id')->limit($limit)->get(['id', 'delivery_status', 'attempt_count', 'created_at'])->all();
    }

    public function claim(OperationContext $operation, string $notificationId): stdClass
    {
        return $this->process($operation, $notificationId, 'notification.claimed');
    }

    public function acknowledge(OperationContext $operation, string $notificationId, string $claimToken): stdClass
    {
        return $this->process($operation, $notificationId, 'notification.acknowledged', $claimToken);
    }

    public function recordFailure(OperationContext $operation, string $notificationId, string $claimToken, ProcessingFailure $failure): stdClass
    {
        return $this->process($operation, $notificationId, 'notification.failed', $claimToken, $failure);
    }

    public function markRead(OperationContext $operation, string $notificationId): stdClass
    {
        return $this->process($operation, $notificationId, 'notification.read');
    }

    private function process(OperationContext $operation, string $id, string $action, ?string $token = null, ?ProcessingFailure $failure = null): stdClass
    {
        if (! Str::isUuid($id) || ($token !== null && ! Str::isUuid($token))) {
            throw new InvalidArgumentException('Notification and claim identities must be UUIDs.');
        }
        $id = strtolower($id);
        $token = $token === null ? null : strtolower($token);
        $read = $action === 'notification.read';
        if (! $read) {
            $this->worker($operation);
        } elseif ($operation->actor->kind !== AuditActorKind::System || $operation->actor->initiatingCustomerId === null || $operation->actor->initiatingAccountId === null) {
            throw new ApplicationError('forbidden');
        }
        $evidence = app(ServiceEvidence::class);
        $ids = new OperationIds;
        $input = $evidence->input($operation, new JsonObject((object) ['notification_id' => $id,
            'lease_digest' => $token === null ? null : hash('sha256', $token), 'failure_code' => $failure?->value]));

        return (new Transactions($evidence->db))->run($operation, function (TransactionScope $scope) use ($id, $action, $token, $failure, $read, $evidence, $ids, $input): stdClass {
            $db = $scope->connection;
            $locks = new PostgresLocks;
            $locks->operation($scope, $action, ['NotificationRecord:'.$id]);
            $customer = $scope->operation->actor->initiatingCustomerId;
            if ($read) {
                $locks->customers($scope, [$customer]);
                $db->table('auth_accounts')->where('id', $scope->operation->actor->initiatingAccountId)->lockForUpdate()->first();
                (new ServiceAccess)->customer($db, $scope->operation->actor, $customer);
            }
            $scope->enterLockStage(3);
            $row = $db->table('notifications')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || ($read && $row->recipient_customer_id !== $customer)) {
                throw new ApplicationError($read ? 'forbidden' : 'notification_not_found');
            }
            $at = $scope->operation->clock->now()->utc();
            if (! $read) {
                $payload = json_decode($row->payload);
                if (($payload->channel ?? null) !== 'in_app' || ! in_array($row->notification_type, self::TYPES, true)) {
                    throw new ApplicationError('notification_policy_disabled');
                }
            }
            if ($receipt = $evidence->replay($scope, SourceType::NotificationRecord, null, $action, $input, customerScope: $read ? $customer : null)) {
                if ($action === 'notification.claimed') {
                    if ($row->delivery_status !== 'Processing' || $row->claim_token === null
                        || ! hash_equals($receipt->lease_digest, hash('sha256', $row->claim_token))
                        || CarbonImmutable::parse($row->locked_at) > $at || CarbonImmutable::parse($row->lease_expires_at) <= $at) {
                        throw new ApplicationError('notification_claim_expired');
                    }
                    $receipt->claim_token = $row->claim_token;
                }

                return $receipt;
            }
            $before = $this->state($row);
            $values = [];
            if ($read) {
                if ($row->read_at !== null) {
                    return (object) ['id' => $id, 'read_at' => $before->read_at];
                }
                $values = ['read_at' => $at];
            } elseif ($action === 'notification.claimed') {
                $limits = $this->limits();
                if ($row->delivery_status === 'Delivered' || CarbonImmutable::parse($row->created_at) > $at
                    || ($row->delivery_status === 'Processing' && CarbonImmutable::parse($row->lease_expires_at) > $at)) {
                    throw new ApplicationError('notification_not_claimable');
                }
                if ($row->attempt_count >= $limits['max_attempts']) {
                    throw new ApplicationError('notification_attempts_exhausted');
                }
                $values = ['delivery_status' => 'Processing', 'claim_token' => $ids->for('lease'), 'locked_at' => $at,
                    'lease_expires_at' => $at->addSeconds($limits['lease_seconds']), 'attempt_count' => $row->attempt_count + 1];
            } else {
                if ($row->delivery_status !== 'Processing' || $row->claim_token === null || $token === null
                    || ! hash_equals($row->claim_token, $token) || CarbonImmutable::parse($row->locked_at) > $at || CarbonImmutable::parse($row->lease_expires_at) <= $at) {
                    throw new ApplicationError('notification_claim_invalid');
                }
                $values = ['delivery_status' => $failure === null ? 'Delivered' : 'Failed', 'claim_token' => null, 'locked_at' => null, 'lease_expires_at' => null];
                if ($failure === null) {
                    $values['delivered_at'] = $at;
                } else {
                    $values['last_error'] = $failure->value;
                }
            }
            $db->table('notifications')->where('id', $id)->update($values);
            $result = $this->state($db->table('notifications')->where('id', $id)->firstOrFail());
            if ($read) {
                $result = (object) ['id' => $id, 'read_at' => $result->read_at];
            }
            // Transition receipt retains safe failure history, never raw credentials or payloads.
            (new AuditWriter)->recordInTransaction($scope, $ids->for('receipt'), new SourceReference(SourceType::NotificationRecord, $id),
                $action, 'Internal in-app state transition', before: new JsonObject($before),
                after: new JsonObject((object) ['request' => $input->object(), 'result' => $result]));
            if ($action === 'notification.claimed') {
                $result->claim_token = $values['claim_token'];
            }

            return $result;
        });
    }

    private function worker(OperationContext $operation): void
    {
        $actor = $operation->actor;
        if ($actor->kind !== AuditActorKind::System || $actor->operatorId !== null || $actor->initiatingCustomerId !== null || $actor->initiatingAccountId !== null) {
            throw new ApplicationError('forbidden');
        }
    }

    /** @return array{max_attempts: int, lease_seconds: int, batch_size: int} */
    private function limits(): array
    {
        $result = [];
        foreach (['max_attempts' => 100, 'lease_seconds' => 3600, 'batch_size' => 1000] as $key => $maximum) {
            $value = config('notification-processing.'.$key);
            if (! is_int($value) || $value < 1 || $value > $maximum) {
                throw new LogicException('Invalid notification processing limits.');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    private function state(stdClass $row): stdClass
    {
        $result = (object) ['id' => $row->id, 'delivery_status' => $row->delivery_status, 'attempt_count' => $row->attempt_count,
            'lease_digest' => $row->claim_token === null ? null : hash('sha256', $row->claim_token)];
        foreach (['locked_at', 'lease_expires_at', 'delivered_at', 'read_at'] as $field) {
            $result->$field = $row->$field === null ? null : CarbonImmutable::parse($row->$field)->utc()->format('Y-m-d H:i:s.uP');
        }
        // Legacy last_error may contain arbitrary data: do not echo it into results or audit.
        $result->failure_code = ProcessingFailure::tryFrom($row->last_error ?? '')?->value;

        return $result;
    }
}
