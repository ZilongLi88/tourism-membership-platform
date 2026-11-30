<?php

use App\Support\Runtime\SchedulerProgress;
use Illuminate\Support\Facades\Schedule;

// One local schedule:work owner; the worker remains the only queue consumer.
Schedule::useCache('database');
Schedule::command('notifications:dispatch-pending', ['--limit' => 10])
    ->name('in-app-outbox-dispatch')
    ->everyMinute()
    ->timezone('UTC')
    // Minutes, not the outbox lease. An interrupted scheduler leaves a bounded mutex.
    ->withoutOverlapping(5, releaseOnTerminationSignals: false)
    ->before(static fn () => app(SchedulerProgress::class)->record('attempt'))
    ->onSuccess(static fn () => app(SchedulerProgress::class)->record('success'))
    ->onFailure(static function (): void {
        app(SchedulerProgress::class)->record('failure');
        // Do not rely on schedule:run's aggregate exit code or task presentation.
        fwrite(STDERR, "In-app outbox dispatch failed. Inspect private runtime logs before retrying.\n");
    });
