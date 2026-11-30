<?php

namespace App\Support\Runtime;

use Illuminate\Foundation\Exceptions\Handler;
use Throwable;

final class SafeConsoleHandler extends Handler
{
    public function renderForConsole($output, Throwable $e): void
    {
        $output->writeln('<error>Runtime command failed. Inspect sanitized application logs.</error>');
    }
}
