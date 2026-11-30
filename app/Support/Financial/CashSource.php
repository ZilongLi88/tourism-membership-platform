<?php

namespace App\Support\Financial;

use App\Support\Services\JsonObject;
use InvalidArgumentException;

/** Verified bank/source namespace and occurrence, not a newly randomized submission key. */
final readonly class CashSource
{
    public string $reference;

    public function __construct(public string $namespace, public string $identity)
    {
        $this->reference = json_encode([$namespace, $identity], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (trim($namespace) === '' || trim($identity) === '' || strlen($this->reference) > 512) {
            throw new InvalidArgumentException('Explicit bounded cash source identity is required.');
        }
    }

    public function key(string $purpose): string
    {
        return $purpose.':'.hash('sha256', $this->reference);
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['namespace' => $this->namespace, 'identity' => $this->identity]);
    }
}
