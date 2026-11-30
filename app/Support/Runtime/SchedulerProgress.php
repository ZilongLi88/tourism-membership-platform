<?php

namespace App\Support\Runtime;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Ephemeral technical observations, never dispatch or business authority. */
final class SchedulerProgress
{
    public function record(string $outcome): void
    {
        if (! in_array($outcome, ['attempt', 'success', 'failure'], true)) {
            throw new \InvalidArgumentException('Unknown scheduler observation.');
        }
        try {
            $cache = Cache::store('database');
            $store = $cache->getStore();
            if (! $store instanceof LockProvider) {
                throw new \RuntimeException('Shared cache locks required.');
            }
            $store->lock('runtime:scheduler:observation', 5)->block(1, function () use ($cache, $outcome): void {
                $key = 'runtime:scheduler:'.$outcome;
                $cache->put($key, max((int) (microtime(true) * 1_000_000), (int) $cache->get($key, 0)), 86400);
            });
        } catch (Throwable) {
            // A database outage must not replace the original task outcome with a heartbeat error.
            fwrite(STDERR, "Scheduler observation unavailable.\n");
        }
    }
}
