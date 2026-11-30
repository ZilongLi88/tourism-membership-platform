<?php

namespace App\Support\Services\Commands;

use App\Enums\TravelSourceType;
use App\Support\Services\ApplicationError;
use App\Support\Services\BusinessDate;
use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class HistoricalFact
{
    public string $sourceKey;

    public function __construct(public string $sourceNamespace, public string $recordId, public BusinessDate $date,
        public TravelSourceType $sourceType, public string $evidence, public ?string $participantId = null)
    {
        if ($sourceType === TravelSourceType::SystemTrip) {
            throw new ApplicationError('policy_pending');
        }
        if (trim($sourceNamespace) === '' || trim($recordId) === '' || trim($evidence) === ''
            || ($participantId !== null && ! Str::isUuid($participantId))) {
            throw new InvalidArgumentException('Verified history requires explicit source and evidence.');
        }
        $this->sourceKey = 'history:'.$sourceType->value.':'.hash('sha256', json_encode([$sourceNamespace, $recordId, $date->value], JSON_THROW_ON_ERROR));
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['source_namespace' => $this->sourceNamespace, 'record_id' => $this->recordId,
            'travel_date' => $this->date->value, 'source_type' => $this->sourceType->value,
            'evidence_note' => $this->evidence, 'participant_id' => $this->participantId, 'source_key' => $this->sourceKey]);
    }
}
