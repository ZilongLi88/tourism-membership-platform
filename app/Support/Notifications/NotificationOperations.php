<?php

namespace App\Support\Notifications;

use App\Enums\AuditActorKind;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;

final readonly class NotificationOperations
{
    public function __construct(private Clock $clock) {}

    public function context(string $key): OperationContext
    {
        return new OperationContext($key, new ActorContext(AuditActorKind::System), 's9-processing-v1', new JsonObject((object) []), $this->clock);
    }
}
