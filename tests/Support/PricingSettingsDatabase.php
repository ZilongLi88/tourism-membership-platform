<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Connection-private fixtures; no reset, migration or public data mutation. */
final class PricingSettingsDatabase
{
    private const TABLES = ['operators', 'auth_accounts', 'customers', 'system_settings', 'audit_logs', 'travel_day_facts', 'manual_vip_grants', 'membership_history', 'tours', 'departures', 'bookings', 'booking_participants', 'sun_transactions'];

    public static function open(): void
    {
        if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'tourism_platform_test') {
            throw new RuntimeException('Explicit testing database required.');
        }
        DB::setDefaultConnection('pgsql');
        if (DB::selectOne('SELECT current_database() AS name')->name !== 'tourism_platform_test') {
            throw new RuntimeException('Unexpected connected database.');
        }
        foreach (self::TABLES as $table) {
            DB::statement("CREATE TEMP TABLE {$table} (LIKE public.{$table} INCLUDING ALL)");
        }
    }

    public static function close(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            DB::statement("DROP TABLE IF EXISTS pg_temp.{$table}");
        }
    }
}
