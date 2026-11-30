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
            throw new RuntimeException('Amendment grants require the designated owner and distinct runtime.');
        }

        return '"'.str_replace('"', '""', $runtime).'"';
    }

    public function up(): void
    {
        $role = $this->role();
        $db = DB::connection('pgsql');
        $db->statement("REVOKE ALL ON SCHEMA auth_foundation FROM PUBLIC, {$role}");
        $db->statement("REVOKE ALL ON ALL FUNCTIONS IN SCHEMA auth_foundation FROM PUBLIC, {$role}");
        $db->statement("GRANT UPDATE (date_of_birth, home_address, phone_verified_at) ON public.customers TO {$role}");
        $db->statement("GRANT SELECT, INSERT ON public.phone_otp_challenges, public.customer_password_reset_grants TO {$role}");
        $db->statement("GRANT UPDATE (attempt_count, sent_at, verified_at, consumed_at, invalidated_at) ON public.phone_otp_challenges TO {$role}");
        $db->statement("GRANT UPDATE (consumed_at, invalidated_at) ON public.customer_password_reset_grants TO {$role}");
    }

    public function down(): void
    {
        $role = $this->role();
        $db = DB::connection('pgsql');
        // Fail before removing protection/grants if a populated amendment cannot be reversed safely.
        if ($db->table('phone_otp_challenges')->exists() || $db->table('customer_password_reset_grants')->exists()
            || $db->table('customers')->whereNotNull('date_of_birth')->orWhereNotNull('home_address')->orWhereNotNull('phone_verified_at')->exists()
            || $db->table('auth_accounts')->whereNull('email')->exists()) {
            throw new RuntimeException('Refusing populated amendment rollback; use a forward correction.');
        }
        $db->statement("REVOKE UPDATE (date_of_birth, home_address, phone_verified_at) ON public.customers FROM {$role}");
        $db->statement("REVOKE ALL ON public.phone_otp_challenges, public.customer_password_reset_grants FROM {$role}");
        $db->statement("REVOKE UPDATE (attempt_count, sent_at, verified_at, consumed_at, invalidated_at) ON public.phone_otp_challenges FROM {$role}");
        $db->statement("REVOKE UPDATE (consumed_at, invalidated_at) ON public.customer_password_reset_grants FROM {$role}");
    }
};
