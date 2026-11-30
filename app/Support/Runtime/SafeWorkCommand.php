<?php

namespace App\Support\Runtime;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Console\WorkCommand;
use Throwable;

/** Preserve framework worker behavior; suppress raw exception text in optional JSON output. */
final class SafeWorkCommand extends WorkCommand
{
    protected function writeOutputAsJson(Job $job, $status, ?Throwable $exception = null): void
    {
        parent::writeOutputAsJson($job, $status, $exception === null ? null : new \RuntimeException('Runtime job failed; inspect sanitized logs.'));
    }
}
