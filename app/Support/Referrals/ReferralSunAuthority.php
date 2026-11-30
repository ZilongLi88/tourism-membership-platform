<?php

namespace App\Support\Referrals;

use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use App\Support\Services\ServiceAccess;
use App\Support\Services\TransactionScope;
use App\Support\Suns\SunAuthority;

/** Verifies the exact persisted referral source; grants no spending capability. */
final readonly class ReferralSunAuthority implements SunAuthority
{
    public function __construct(private ReferralActivation $activation, private ServiceAccess $access) {}

    public function verify(TransactionScope $scope, string $capability, ?string $evidenceReference, JsonObject $subject): void
    {
        $scope->assertActive();
        if ($capability !== 'referral.post') {
            throw new ApplicationError('policy_pending');
        }
        $this->access->admin($scope->connection, $scope->operation->actor);
        $input = $subject->object();
        $event = $scope->connection->table('referral_reward_events')->where('id', $input->event_id ?? null)->first();
        if ($event === null || $evidenceReference !== $this->activation->approvalReference
            || ($input->authority_reference ?? null) !== $evidenceReference || ($input->source_key ?? null) !== $event->source_key
            || $event->eligibility_outcome !== 'Eligible'
            || ! $this->activation->allows(BusinessDate::parse($event->event_business_date))) {
            throw new ApplicationError('referral_authority_requires_review');
        }
        // LittleSun additionally validates ownership, immutable history, actual travel and frozen rate/quantity.
    }
}
