<?php

namespace App\Support\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;

/** Domain producer supplies its approved type/payload; S0 chooses no event or recipient policy. */
final readonly class NotificationMessage
{
    public string $sourceKey;

    public string $id;

    public function __construct(
        public SourceReference $source,
        string $occurrence,
        public string $recipientCustomerId,
        public string $type,
        public JsonObject $payload,
    ) {
        $this->id = (string) Str::uuid();
        $this->sourceKey = $source->type->value.':'.$source->id.':'.$occurrence;
        if (! Str::isUuid($recipientCustomerId) || trim($occurrence) === '' || trim($type) === ''
            || strlen($type) > 512 || strlen($this->sourceKey) > 512) {
            throw new InvalidArgumentException('Notification requires explicit source occurrence, recipient and type.');
        }
    }
}
