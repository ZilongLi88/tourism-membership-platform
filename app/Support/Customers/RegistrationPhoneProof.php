<?php

namespace App\Support\Customers;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Server-bound verified challenge reference, not an OTP code or an identity attestation. */
final readonly class RegistrationPhoneProof
{
    public function __construct(public string $challengeId, #[\SensitiveParameter] public string $sessionDigest)
    {
        if (! Str::isUuid($challengeId) || ! preg_match('/^[0-9a-f]{64}$/D', $sessionDigest)) {
            throw new InvalidArgumentException('Invalid registration phone proof.');
        }
    }
}
