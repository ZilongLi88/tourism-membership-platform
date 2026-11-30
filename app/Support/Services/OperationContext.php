<?php

namespace App\Support\Services;

use InvalidArgumentException;

final readonly class OperationContext
{
    public function __construct(
        public string $operationKey,
        public ActorContext $actor,
        public string $ruleVersion,
        public JsonObject $command,
        public Clock $clock,
    ) {
        foreach ([$operationKey, $ruleVersion] as $value) {
            if (trim($value) === '' || strlen($value) > 512) {
                throw new InvalidArgumentException('Operation and rule identities must be explicit.');
            }
        }
    }
}
