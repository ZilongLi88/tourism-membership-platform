<?php

namespace App\Support\Travel;

use App\Enums\ValidityStatus;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Explicit canonical correction; the expected snapshot prevents overwriting intervening evidence. */
final readonly class TravelEvidenceCorrection
{
    public function __construct(public string $factId, public BusinessDate $date, public ?string $participantId,
        public ValidityStatus $validity, public string $evidence, public string $reason, public JsonObject $expected)
    {
        if (! Str::isUuid($factId) || ($participantId !== null && ! Str::isUuid($participantId))
            || trim($evidence) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('Canonical fact, verified evidence and correction reason are required.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['fact_id' => strtolower($this->factId), 'travel_date' => $this->date->value,
            'participant_id' => $this->participantId === null ? null : strtolower($this->participantId),
            'validity_status' => $this->validity->value, 'evidence_note' => $this->evidence, 'reason' => $this->reason,
            'expected' => $this->expected->object()]);
    }
}
