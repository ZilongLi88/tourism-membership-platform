<?php

namespace Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// Exercises framework transport only; no business work or external effects.
class Batch0Job implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
