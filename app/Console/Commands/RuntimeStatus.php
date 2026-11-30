<?php

namespace App\Console\Commands;

use App\Support\Runtime\RuntimeHealth;
use Illuminate\Console\Command;

final class RuntimeStatus extends Command
{
    protected $signature = 'runtime:status {--json : Stable machine-readable output} {--database-only : Read-only PostgreSQL readiness only}';

    protected $description = 'Read-only local runtime diagnostics; no Customer data or processing authority';

    public function handle(RuntimeHealth $health): int
    {
        $result = $health->inspect((bool) $this->option('database-only'));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

        return match ($result['status']) {
            'healthy' => 0,
            'degraded' => 1,
            'unavailable' => 2,
            default => 3,
        };
    }
}
