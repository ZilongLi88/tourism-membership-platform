<?php

namespace App\Support\Financial;

use App\Enums\ProcessingStatus;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Observed evidence only. No transfer is executed by constructing or recording this input. */
final readonly class RefundExecution
{
    public ?string $amount;

    public function __construct(public ProcessingStatus $status, public string $evidence, mixed $amount = null,
        public ?CashSource $source = null, public ?CarbonImmutable $executedAt = null)
    {
        $this->amount = $amount === null ? null : ExactNumbers::money($amount);
        if (! in_array($status, [ProcessingStatus::Succeeded, ProcessingStatus::Failed, ProcessingStatus::NeedsReview], true)
            || trim($evidence) === '' || ($this->amount !== null && BigDecimal::of($this->amount)->isNegative())
            || ($status === ProcessingStatus::Succeeded && ($this->amount === null || $source === null || $executedAt === null))) {
            throw new InvalidArgumentException('Result evidence is required; success requires actual amount, source and execution instant.');
        }
    }

    public function json(): JsonObject
    {
        return new JsonObject((object) ['status' => $this->status->value, 'evidence' => $this->evidence, 'actual_cash_refund_amount' => $this->amount,
            'source' => $this->source?->json()->object(), 'executed_at' => $this->executedAt?->utc()->format('Y-m-d H:i:s.uP')]);
    }
}
