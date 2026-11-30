<?php

namespace App\Support\Services;

use App\Enums\AuditActorKind;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Trusted server-established provenance, not a substitute for Policies or business guards. */
final readonly class ActorContext
{
    public function __construct(
        public AuditActorKind $kind,
        public ?string $operatorId = null,
        public ?string $initiatingCustomerId = null,
        public ?string $initiatingAccountId = null,
    ) {
        if (($kind === AuditActorKind::Operator) !== ($operatorId !== null)) {
            throw new InvalidArgumentException('Actor kind and Operator evidence disagree.');
        }
        foreach ([$operatorId, $initiatingCustomerId, $initiatingAccountId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Actor identities must be UUIDs.');
            }
        }
    }
}
