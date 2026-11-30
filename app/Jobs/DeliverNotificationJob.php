<?php

namespace App\Jobs;

use App\Support\Notifications\ExternalEmailAuthority;
use App\Support\Notifications\NotificationOperations;
use App\Support\Notifications\NotificationRenderer;
use App\Support\Notifications\ProcessingFailure;
use App\Support\Notifications\ProcessingLifecycle;
use App\Support\Notifications\ResendNotificationTransport;
use App\Support\Services\ApplicationError;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DeliverNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public bool $failOnTimeout = true;

    // No token, recipient, payload or credential in the queue. This key identifies a committed claim receipt.
    public function __construct(public readonly string $notificationId, public readonly string $claimOperationKey) {}

    public function handle(ProcessingLifecycle $notifications, NotificationOperations $operations, ExternalEmailAuthority $authority, NotificationRenderer $renderer): void
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new \LogicException('Notification jobs cannot run inside a database transaction.');
        }
        $lease = config('notification-processing.lease_seconds');
        $retryAfter = config('queue.connections.database.retry_after');
        if (! is_int($lease) || $lease <= $this->timeout || ! is_int($retryAfter) || $retryAfter <= $this->timeout) {
            throw new \LogicException('Notification worker timeout must be shorter than lease and queue retry_after.');
        }
        // An execution mutex, not a second claim mechanism. Phase A still arbitrates every lease transition.
        $store = Cache::store('database')->getStore();
        if (! $store instanceof LockProvider) {
            throw new \LogicException('Notification execution requires a shared lock provider.');
        }
        $lock = $store->lock('notification-execution:'.$this->notificationId, 60);
        if (! $lock->get()) {
            return;
        }
        try {
            $db = DB::connection();
            if (! $db->table('audit_logs')->where('entity_type', 'NotificationRecord')->where('entity_id', $this->notificationId)
                ->where('action', 'notification.claimed')->where('actor_kind', 'System')->whereNull('performed_by')
                ->where('operation_key', $this->claimOperationKey)->exists()) {
                return; // A queued ID or foreign key is not permission to create a new claim.
            }
            try {
                $claim = $notifications->claim($operations->context($this->claimOperationKey), $this->notificationId);
            } catch (ApplicationError $error) {
                if (in_array($error->reasonCode, ['notification_claim_expired', 'notification_not_found', 'notification_policy_disabled', 'idempotency_conflict'], true)) {
                    return;
                }
                throw $error;
            }
            $row = $db->table('notifications')->where('id', $this->notificationId)->firstOrFail();
            $payload = json_decode($row->payload);
            $failure = null;
            if (($payload->channel ?? null) !== 'in_app') {
                // Unreachable with current Phase A; independently testable for a future explicitly approved contract.
                // A delayed job must leave enough lease runway for the bounded worker before entering transport.
                $now = $operations->context($this->claimOperationKey)->clock->now();
                if ($row->delivery_status !== 'Processing' || $row->claim_token !== $claim->claim_token
                    || CarbonImmutable::parse($row->lease_expires_at) <= $now->addSeconds($this->timeout)) {
                    return;
                }
                try {
                    $input = $authority->authorize($this->notificationId);
                    if ($input->notificationId !== $this->notificationId) {
                        throw new ApplicationError('notification_policy_disabled');
                    }
                    $message = $renderer->render($input);
                    $failure = app(ResendNotificationTransport::class)->send($message);
                } catch (ApplicationError) {
                    $failure = ProcessingFailure::InvalidPayload;
                } catch (Throwable) {
                    $failure = ProcessingFailure::ProcessingFailed;
                }
            }
            try {
                if ($failure === null) {
                    $notifications->acknowledge($operations->context('ack:'.$this->claimOperationKey), $this->notificationId, $claim->claim_token);
                } else {
                    $notifications->recordFailure($operations->context('failure:'.$this->claimOperationKey), $this->notificationId, $claim->claim_token, $failure);
                }
            } catch (ApplicationError $error) {
                if ($error->reasonCode !== 'notification_claim_invalid') {
                    throw $error;
                }
                // Expiry/recovery won; this worker cannot overwrite that authority.
            }
        } finally {
            $lock->release();
        }
    }
}
