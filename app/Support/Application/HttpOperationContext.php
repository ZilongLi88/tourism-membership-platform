<?php

namespace App\Support\Application;

use App\Enums\AuditActorKind;
use App\Support\Services\ActorContext;
use App\Support\Services\Clock;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use Illuminate\Http\Request;

final readonly class HttpOperationContext
{
    public function __construct(
        private PrincipalResolver $principals,
        private OperationKeys $keys,
        private Clock $clock,
    ) {}

    public function actor(Request $request): ActorContext
    {
        $principal = $this->principals->require($request);

        return $principal->type === PrincipalType::Customer
            ? new ActorContext(AuditActorKind::System, initiatingCustomerId: $principal->ownerId, initiatingAccountId: $principal->accountId)
            : new ActorContext(AuditActorKind::Operator, operatorId: $principal->ownerId, initiatingAccountId: $principal->accountId);
    }

    /** Action, target, version and sanitized command must be established by the server. */
    public function make(Request $request, string $action, ?string $target, string $ruleVersion, JsonObject $command): OperationContext
    {
        return new OperationContext($this->keys->validate($request, $action, $target),
            $this->actor($request), $ruleVersion, $command, $this->clock);
    }
}
