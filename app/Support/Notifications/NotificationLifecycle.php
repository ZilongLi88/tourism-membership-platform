<?php

namespace App\Support\Notifications;

use App\Services\NotificationService;
use App\Support\Services\OperationContext;
use stdClass;

/** No alternative state machine: preserve the Phase A public contract unchanged. */
final readonly class NotificationLifecycle implements ProcessingLifecycle
{
    public function __construct(private NotificationService $notifications) {}

    public function claim(OperationContext $operation, string $notificationId): stdClass
    {
        return $this->notifications->claim($operation, $notificationId);
    }

    public function acknowledge(OperationContext $operation, string $notificationId, string $claimToken): stdClass
    {
        return $this->notifications->acknowledge($operation, $notificationId, $claimToken);
    }

    public function recordFailure(OperationContext $operation, string $notificationId, string $claimToken, ProcessingFailure $failure): stdClass
    {
        return $this->notifications->recordFailure($operation, $notificationId, $claimToken, $failure);
    }
}
