<?php

namespace App\Support\Authentication;

use InvalidArgumentException;

/** Codes remain in caller memory for a future SMS adapter; only domain-bound MACs are stored. */
final readonly class ProofSecrets
{
    public function __construct(#[\SensitiveParameter] private string $key)
    {
        if (strlen($key) < 32) {
            throw new InvalidArgumentException('A separately managed authentication-proof key is required.');
        }
    }

    public function code(): string
    {
        return str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    }

    public function mac(#[\SensitiveParameter] string $code, string $challengeId, string $purpose, string $phone, string $context): string
    {
        return hash_hmac('sha256', json_encode([$code, $challengeId, $purpose, $phone, $context], JSON_THROW_ON_ERROR), $this->key);
    }

    public function matches(#[\SensitiveParameter] string $code, string $expected, string $challengeId, string $purpose, string $phone, string $context): bool
    {
        return preg_match('/^[0-9]{8}$/D', $code) === 1 && hash_equals($expected, $this->mac($code, $challengeId, $purpose, $phone, $context));
    }

    public function resetToken(): string
    {
        return bin2hex(random_bytes(32));
    }
}
