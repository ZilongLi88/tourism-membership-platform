<?php

namespace App\Console\Commands;

use App\Support\Notifications\RecoveryDispatcher;
use Illuminate\Console\Command;

final class DispatchPendingNotifications extends Command
{
    protected $signature = 'notifications:dispatch-pending {--limit= : Bounded candidate limit}';

    protected $description = 'Queue bounded in-app processing; does not authorize Customer email';

    public function handle(RecoveryDispatcher $dispatcher): int
    {
        $limit = $this->option('limit');
        if ($limit !== null && ! ctype_digit($limit)) {
            $this->error('Invalid candidate limit.');

            return self::FAILURE;
        }
        $this->info('Queued '.$dispatcher->dispatch($limit === null ? null : (int) $limit).' in-app processing jobs.');

        return self::SUCCESS;
    }
}
