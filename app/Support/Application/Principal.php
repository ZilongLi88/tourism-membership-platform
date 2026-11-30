<?php

namespace App\Support\Application;

/** Server-resolved identity only; never a model or a domain eligibility snapshot. */
final readonly class Principal
{
    public function __construct(
        public string $accountId,
        public PrincipalType $type,
        public string $ownerId,
        public bool $operatorEmailVerified,
    ) {}

    public function portal(): string
    {
        return $this->type === PrincipalType::Customer ? 'member' : 'admin';
    }
}
