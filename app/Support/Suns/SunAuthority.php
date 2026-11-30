<?php

namespace App\Support\Suns;

use App\Support\Services\JsonObject;
use App\Support\Services\TransactionScope;

/** Trusted application boundary. Implementations verify evidence, not request booleans or role alone. */
interface SunAuthority
{
    /** Verify the exact subject and current actor under locks, or throw; never create approval here. */
    public function verify(TransactionScope $scope, string $capability, ?string $evidenceReference, JsonObject $subject): void;
}
