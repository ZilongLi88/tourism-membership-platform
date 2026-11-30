<?php

namespace App\Support\Referrals;

use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Admin-verified prior-history evidence, not absence inferred from a query. */
final readonly class FirstEvidence
{
    public function __construct(public string $customerId, public string $state, public string $sourceReference,
        public string $note, public ?BusinessDate $date = null, public ?string $participantId = null,
        public ?CarbonImmutable $actualAt = null)
    {
        if (! Str::isUuid($customerId) || ($participantId !== null && ! Str::isUuid($participantId))
            || ! in_array($state, ['Unknown', 'NoneConfirmed', 'FirstConfirmed'], true)
            || trim($sourceReference) === '' || trim($note) === ''
            || (($state === 'FirstConfirmed') !== ($date !== null))
            || ($state !== 'FirstConfirmed' && ($participantId !== null || $actualAt !== null))
            || ($actualAt !== null && BusinessDate::fromInstant($actualAt)->value !== $date?->value)) {
            throw new InvalidArgumentException('Verified first-completion evidence is inconsistent.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['customer_id' => $this->customerId, 'state' => $this->state, 'source_reference' => $this->sourceReference,
            'note' => $this->note, 'date' => $this->date?->value, 'participant_id' => $this->participantId, 'actual_at' => $this->actualAt?->utc()->format('Y-m-d H:i:s.uP')]);
    }
}
