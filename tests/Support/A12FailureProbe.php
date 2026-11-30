<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/** Synthetic failure only, no business data or external transport. */
final class A12FailureProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('A12 synthetic failure: synthetic-otp-reset-password-bank-secret');
    }
}
