<?php

namespace App\Support\Authentication;

use App\Models\AuthAccount;
use JsonSerializable;

/** Internal only: adapters must not expose existence, candidate counts or identifiers. */
final readonly class IdentityLookupResult implements JsonSerializable
{
    public function __construct(public ?AuthAccount $account, public bool $ambiguous = false) {}

    /** @return array{message: string} */
    public function jsonSerialize(): array
    {
        return ['message' => 'Continue with the required identity checks.'];
    }
}
