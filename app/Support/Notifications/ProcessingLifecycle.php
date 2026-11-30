<?php

namespace App\Support\Notifications;

use App\Support\Services\OperationContext;
use stdClass;

/** Delivery adapter port; the production implementation delegates all authority to NotificationService. */
interface ProcessingLifecycle
{
    public function claim(OperationContext $operation, string $notificationId): stdClass;

    public function acknowledge(OperationContext $operation, string $notificationId, string $claimToken): stdClass;

    public function recordFailure(OperationContext $operation, string $notificationId, string $claimToken, ProcessingFailure $failure): stdClass;
}
