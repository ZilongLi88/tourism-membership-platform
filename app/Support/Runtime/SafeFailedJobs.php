<?php

namespace App\Support\Runtime;

use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Date;

/** Retain the retry envelope; never persist arbitrary exception messages or trace arguments. */
final class SafeFailedJobs extends DatabaseUuidFailedJobProvider
{
    public function log($connection, $queue, $payload, $exception)
    {
        $uuid = json_decode($payload, true)['uuid'];
        $this->getTable()->insert([
            'uuid' => $uuid, 'connection' => $connection, 'queue' => $queue, 'payload' => $payload,
            'exception' => 'Runtime job failed: '.get_debug_type($exception), 'failed_at' => Date::now(),
        ]);

        return $uuid;
    }
}
