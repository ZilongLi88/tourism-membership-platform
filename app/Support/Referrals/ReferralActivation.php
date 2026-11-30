<?php

namespace App\Support\Referrals;

use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;

/** Trusted deployment configuration, never constructed from a public request. */
final readonly class ReferralActivation
{
    public function __construct(public ?bool $enabled, public ?BusinessDate $date, public ?string $approvalReference) {}

    public function allows(BusinessDate $factualDate): bool
    {
        if ($this->enabled === null || trim($this->approvalReference ?? '') === '' || ($this->enabled && $this->date === null)) {
            throw new ApplicationError('referral_activation_requires_review');
        }

        return $this->enabled && $factualDate->value >= $this->date->value;
    }
}
