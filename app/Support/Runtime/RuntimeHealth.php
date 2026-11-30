<?php

namespace App\Support\Runtime;

use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/** CLI-only aggregate diagnostics. Dedicated read-only connection, no payload loading or repairs. */
final class RuntimeHealth
{
    public const STALE_SECONDS = 360;

    public const BACKLOG_SECONDS = 120;

    /** @return array<string, mixed> */
    public function inspect(bool $databaseOnly = false): array
    {
        $started = microtime(true);
        $result = ['version' => 1, 'status' => 'unavailable', 'database' => 'unavailable', 'queries' => 0];
        try {
            $config = DB::connection()->getConfig();
            if ($config['driver'] !== 'pgsql') {
                throw new \RuntimeException('PostgreSQL required.');
            }
            $connector = new class extends PostgresConnector
            {
                /** @param array<string, mixed> $config */
                protected function getDsn(array $config)
                {
                    return parent::getDsn($config).";connect_timeout=3;options='-c statement_timeout=2000 -c default_transaction_read_only=on'";
                }
            };
            $pdo = $connector->connect($config);
            $query = function (string $sql, array $bindings = []) use ($pdo, &$result): array {
                $result['queries']++;
                $statement = $pdo->prepare($sql);
                $statement->execute($bindings);

                return $statement->fetchAll(PDO::FETCH_ASSOC);
            };
            $now = (int) $query('SELECT extract(epoch from clock_timestamp())::bigint AS now')[0]['now'];
            $result['database'] = 'healthy';
            $result['status'] = 'healthy';
            if (! $databaseOnly) {
                // This Phase 1 diagnostic deliberately refuses to misreport a different configured topology.
                foreach (['queue.connections.database.connection', 'cache.stores.database.connection', 'queue.failed.database'] as $key) {
                    $name = config($key);
                    if ($name !== null && array_intersect_key(DB::connection($name)->getConfig(), array_flip(['host', 'port', 'database', 'username'])) !== array_intersect_key($config, array_flip(['host', 'port', 'database', 'username']))) {
                        throw new \RuntimeException('Separate runtime database is not supported by this diagnostic.');
                    }
                }
                if (config('queue.default') !== 'database' || config('cache.default') !== 'database') {
                    throw new \RuntimeException('Unsupported runtime topology.');
                }
                $queue = (string) config('queue.connections.database.queue', 'default');
                $retry = (int) config('queue.connections.database.retry_after');
                $result['queue'] = $query('SELECT
                    count(*) FILTER (WHERE reserved_at IS NULL AND available_at <= ?)::int AS ready,
                    count(*) FILTER (WHERE reserved_at IS NULL AND available_at > ?)::int AS delayed,
                    count(*) FILTER (WHERE reserved_at IS NOT NULL)::int AS reserved,
                    count(*) FILTER (WHERE reserved_at <= ?)::int AS reservation_expired,
                    greatest(0, ? - min(available_at) FILTER (WHERE reserved_at IS NULL AND available_at <= ?))::int AS oldest_ready_seconds,
                    greatest(0, ? - min(reserved_at))::int AS oldest_reservation_seconds
                    FROM jobs WHERE queue = ?', [$now, $now, $now - $retry, $now, $now, $now, $queue])[0];
                $result['historical_failed_jobs'] = (int) $query('SELECT count(*) AS total FROM failed_jobs WHERE queue = ?', [$queue])[0]['total'];
                $max = (int) config('notification-processing.max_attempts');
                $result['outbox'] = $query("SELECT
                    count(*) FILTER (WHERE delivery_status IN ('Pending','Failed') AND created_at <= now() AND attempt_count < ?)::int AS retryable,
                    count(*) FILTER (WHERE delivery_status = 'Processing' AND lease_expires_at > now())::int AS valid_claim,
                    count(*) FILTER (WHERE delivery_status = 'Processing' AND lease_expires_at <= now() AND attempt_count < ?)::int AS expired_recoverable_claim,
                    count(*) FILTER (WHERE delivery_status <> 'Delivered' AND attempt_count >= ? AND (lease_expires_at IS NULL OR lease_expires_at <= now()))::int AS exhausted,
                    count(*) FILTER (WHERE delivery_status = 'Delivered')::int AS delivered,
                    count(*) FILTER (WHERE created_at > now())::int AS future_record,
                    greatest(0, extract(epoch from now() - min(CASE WHEN delivery_status IN ('Pending','Failed') THEN created_at ELSE lease_expires_at END)
                      FILTER (WHERE attempt_count < ? AND created_at <= now() AND (delivery_status IN ('Pending','Failed') OR (delivery_status = 'Processing' AND lease_expires_at <= now())))))::int AS oldest_retryable_seconds
                    FROM notifications WHERE payload->>'channel' = 'in_app'", [$max, $max, $max, $max])[0];
                $prefix = (string) config('cache.prefix');
                $rows = $query('SELECT key, value FROM cache WHERE key IN (?, ?, ?) AND expiration > ?', [
                    $prefix.'runtime:scheduler:attempt', $prefix.'runtime:scheduler:success', $prefix.'runtime:scheduler:failure', $now,
                ]);
                $signals = ['attempt' => null, 'success' => null, 'failure' => null];
                foreach ($rows as $row) {
                    if (preg_match('/\Ai:([0-9]+);\z/D', $row['value'], $match)) {
                        $signals[substr($row['key'], strlen($prefix.'runtime:scheduler:'))] = (int) $match[1] / 1_000_000;
                    }
                }
                $scheduler = $signals['success'] === null ? 'unknown' : 'healthy';
                if (($signals['success'] !== null && $now - $signals['success'] > self::STALE_SECONDS)
                    || ($signals['failure'] !== null && $signals['failure'] >= ($signals['success'] ?? 0))) {
                    $scheduler = 'degraded';
                }
                $result['scheduler'] = ['status' => $scheduler, 'last_attempt_epoch' => $signals['attempt'],
                    'last_success_epoch' => $signals['success'], 'last_failure_epoch' => $signals['failure'], 'stale_after_seconds' => self::STALE_SECONDS];
                $result['worker_liveness'] = 'unknown';
                $result['status'] = $scheduler;
                if ($result['queue']['oldest_ready_seconds'] >= self::BACKLOG_SECONDS
                    || $result['queue']['reservation_expired'] > 0
                    || $result['outbox']['oldest_retryable_seconds'] >= self::BACKLOG_SECONDS
                    || $result['outbox']['exhausted'] > 0) {
                    $result['status'] = 'degraded';
                }
                $result['backlog_warning_seconds'] = self::BACKLOG_SECONDS;
            }
        } catch (Throwable) {
            $result['status'] = 'unavailable';
            $result['error'] = 'Runtime dependency or diagnostic unavailable; inspect sanitized local logs and configuration.';
        }
        $result['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);

        return $result;
    }
}
