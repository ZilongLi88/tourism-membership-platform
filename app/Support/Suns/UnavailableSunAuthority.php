<?php

namespace App\Support\Suns;

use App\Support\Services\ApplicationError;
use App\Support\Services\JsonObject;
use App\Support\Services\TransactionScope;

/** No production spending policy or referral activation has been approved. */
final class UnavailableSunAuthority implements SunAuthority
{
    public function verify(TransactionScope $scope, string $capability, ?string $evidenceReference, JsonObject $subject): void
    {
        $scope->assertActive();
        throw new ApplicationError('policy_pending');
    }
}
