<?php

namespace App\Support\Notifications;

use App\Jobs\DeliverNotificationJob;
use App\Services\NotificationService;
use App\Support\Services\ApplicationError;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Str;
use Throwable;

final readonly class RecoveryDispatcher
{
    public function __construct(private NotificationService $notifications, private NotificationOperations $operations, private Dispatcher $bus) {}

    /** Claim is durable before enqueue. Missed enqueue recovers through the same bounded expired-lease scan. */
    public function dispatch(?int $limit = null): int
    {
        $queued = 0;
        foreach ($this->notifications->deliveryCandidates($this->operations->context((string) Str::uuid()), $limit) as $candidate) {
            $key = (string) Str::uuid();
            try {
                $this->notifications->claim($this->operations->context($key), $candidate->id);
            } catch (ApplicationError $error) {
                if (in_array($error->reasonCode, ['notification_not_claimable', 'notification_attempts_exhausted', 'notification_policy_disabled', 'notification_not_found'], true)) {
                    continue;
                }
                throw $error;
            }
            try {
                $this->bus->dispatch(new DeliverNotificationJob($candidate->id, $key));
                $queued++;
            } catch (Throwable) {
                // Do not reset budget or retry enqueue against the same claim; scanner recovery is authoritative.
                throw new ApplicationError('notification_enqueue_failed');
            }
        }

        return $queued;
    }
}
