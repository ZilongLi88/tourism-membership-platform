<?php

namespace App\Support\Customers;

use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Trusted server-established enrollment eligibility, never hydrated from public input.
 * A3 new self-registration records deterministic conflict checks, not an assertion
 * that NoMatch/OTP proves no historical Guest exists; no Admin activation is needed.
 * Existing Guest claims still require the persisted, versioned GuestMatching approval.
 * The adapter owns this distinction; proof, digest and service replay contracts remain unchanged.
 */
final readonly class RegistrationIdentity
{
    public function __construct(
        public string $intentId,
        public RegistrationData $data,
        public string $evidenceReference,
        public CarbonImmutable $expiresAt,
        public ?string $customerId = null,
        public ?string $guestApprovalId = null,
        public ?string $expectedReferralId = null,
    ) {
        foreach ([$intentId, $customerId, $guestApprovalId, $expectedReferralId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Registration evidence identifiers must be UUIDs.');
            }
        }
        if (trim($evidenceReference) === '' || (($customerId === null) !== ($guestApprovalId === null))) {
            throw new InvalidArgumentException('Completed identity evidence is required.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['version' => 'registration-identity-v2', 'intent_id' => $this->intentId,
            'profile' => $this->data->json()->object(), 'evidence_reference' => $this->evidenceReference,
            'expires_at' => $this->expiresAt->utc()->format('Y-m-d H:i:s.uP'), 'customer_id' => $this->customerId,
            'approval_id' => $this->guestApprovalId, 'referral_id' => $this->expectedReferralId]);
    }

    public function contextDigest(): string
    {
        return hash('sha256', $this->json()->json);
    }
}
