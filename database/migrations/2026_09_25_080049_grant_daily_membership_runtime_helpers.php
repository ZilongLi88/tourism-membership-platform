<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    private function role(): string
    {
        $runtime = config('schema-privileges.runtime_role');
        if (! is_string($runtime) || $runtime === '' || $runtime === config('schema-privileges.owner_role')
            || DB::connection('pgsql')->selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
            throw new RuntimeException('Daily amendment requires the designated owner and distinct runtime.');
        }

        return '"'.str_replace('"', '""', $runtime).'"';
    }

    public function up(): void
    {
        $role = $this->role();
        DB::connection('pgsql')->statement("REVOKE ALL ON SCHEMA daily_membership FROM PUBLIC, {$role}");
        DB::connection('pgsql')->statement("GRANT USAGE ON SCHEMA daily_membership TO {$role}");
        foreach (['manual_vip_withdrawal_date(uuid)', 'manual_vip_covers_date(uuid,date)', 'guard_daily_own_insert()', 'validate_daily_own_completion()'] as $fn) {
            DB::connection('pgsql')->statement("REVOKE ALL ON FUNCTION daily_membership.{$fn} FROM PUBLIC, {$role}");
        }
        DB::connection('pgsql')->statement("GRANT EXECUTE ON FUNCTION daily_membership.manual_vip_withdrawal_date(uuid), daily_membership.manual_vip_covers_date(uuid,date) TO {$role}");
        // Existing SELECT/INSERT table grants cover the nullable ledger columns. No new UPDATE/DDL grants.
    }

    public function down(): void
    {
        if (DB::connection('pgsql')->table('membership_history')->where('change_type', 'daily_evaluation')->exists()
            || DB::connection('pgsql')->table('booking_participants')->where('own_reward_rule_version', 'own-daily-v1')->exists()
            || DB::connection('pgsql')->table('sun_transactions')->whereNotNull('source_travel_day_fact_id')->exists()) {
            throw new RuntimeException('Refusing populated daily reward rollback; use a forward correction.');
        }
        $role = $this->role();
        DB::connection('pgsql')->statement("REVOKE EXECUTE ON FUNCTION daily_membership.manual_vip_withdrawal_date(uuid), daily_membership.manual_vip_covers_date(uuid,date) FROM {$role}");
    }
};
