<?php

declare(strict_types=1);

namespace App\Support\Suns;

use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReturnDecision
{
    public int $quantity;

    public function __construct(public string $allocationId, mixed $quantity, public string $cancellationAuditId, public string $reason, public ?string $refundId = null)
    {
        foreach ([$allocationId, $cancellationAuditId, $refundId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Return sources must be UUIDs.');
            }
        }
        $this->quantity = ExactNumbers::suns($quantity);
        if ($this->quantity <= 0 || trim($reason) === '') {
            throw new InvalidArgumentException('An explicit positive return and reason are required.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['allocation_id' => strtolower($this->allocationId), 'quantity' => $this->quantity,
            'cancellation_audit_id' => strtolower($this->cancellationAuditId), 'reason' => $this->reason, 'refund_id' => $this->refundId === null ? null : strtolower($this->refundId)]);
    }
}
