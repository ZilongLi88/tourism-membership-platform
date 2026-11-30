<?php

namespace App\Support\Referrals;

use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Explicit verified attribution, not inferred from Booker or payer. */
final readonly class RelationshipEvidence
{
    public function __construct(public string $customerId, public string $referrerId, public string $sourceReference,
        public string $note, public CarbonImmutable $effectiveAt, public string $sourceType = 'explicit_entry',
        public ?string $bookingId = null)
    {
        foreach ([$customerId, $referrerId, $bookingId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid referral identity.');
            }
        }
        if (trim($sourceReference) === '' || trim($note) === '' || ! in_array($sourceType, ['explicit_entry', 'admin_confirmation', 'other_legitimate_source'], true)) {
            throw new InvalidArgumentException('Explicit source and evidence are required.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['customer_id' => $this->customerId, 'referrer_id' => $this->referrerId,
            'source_reference' => $this->sourceReference, 'note' => $this->note, 'effective_at' => $this->effectiveAt->utc()->format('Y-m-d H:i:s.uP'),
            'source_type' => $this->sourceType, 'booking_id' => $this->bookingId]);
    }
}
