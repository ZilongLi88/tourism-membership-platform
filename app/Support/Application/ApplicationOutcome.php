<?php

namespace App\Support\Application;

/** Safe public outcome; never accepts an exception message or internal reason code. */
final readonly class ApplicationOutcome
{
    public function __construct(
        public string $code,
        public string $message,
        public int $status,
        public bool $retryable = false,
    ) {}

    /** @return array{code: string, message: string, status: int, retryable: bool} */
    public function data(): array
    {
        return ['code' => $this->code, 'message' => $this->message, 'status' => $this->status, 'retryable' => $this->retryable];
    }
}
