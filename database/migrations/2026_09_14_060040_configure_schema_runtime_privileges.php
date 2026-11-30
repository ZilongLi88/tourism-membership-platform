<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    private const BUSINESS = ['audit_logs', 'booking_participants', 'bookings', 'customers', 'departures', 'manual_vip_grants', 'membership_history', 'notifications', 'operators', 'payments', 'referral_bonus_days', 'referral_relationship_history', 'referral_relationships', 'referral_reward_events', 'refunds', 'sun_redemption_allocations', 'sun_returns', 'sun_transactions', 'system_settings', 'tours', 'travel_day_facts', 'vip_activities', 'vip_activity_registrations'];

    private const TECHNICAL = ['password_reset_tokens', 'sessions', 'jobs', 'failed_jobs', 'cache', 'cache_locks'];

    private const FUNCTIONS = ['check_financial_allocations()', 'check_settlement_outputs()', 'check_sun_returns()', 'guard_activity_registration_snapshot()', 'guard_audit_logs_immutable()', 'guard_auth_account_identity()', 'guard_financial_write()', 'guard_manual_vip_grants()', 'guard_membership_history_immutable()', 'guard_notification_event()', 'guard_participant_membership_snapshot()', 'guard_referral_bonus_write()', 'guard_referral_event_write()', 'guard_referral_history_immutable()', 'guard_referral_history_version()', 'guard_referral_root()', 'guard_refund_return_write()', 'guard_sun_setting()', 'guard_system_settings_immutable()', 'guard_travel_fact_provenance()', 'lock_financial_context(uuid,uuid)', 'lock_referral_context(uuid,uuid,uuid,uuid)', 'require_referral_bonus_audit()', 'require_travel_correction_audit()', 'stamp_financial_audit()', 'stamp_referral_bonus_audit()', 'stamp_travel_correction_audit()', 'validate_activity_grant_capture()', 'validate_cash_refunds()', 'validate_customer_completion_date()', 'validate_departure_calendar()', 'validate_ledger_source()', 'validate_membership_grant_snapshot()', 'validate_participant_allocations(uuid)', 'validate_participant_completion_date()', 'validate_participant_outputs(uuid)', 'validate_redemption(uuid)', 'validate_referral_bonus_issuance()', 'validate_referral_event_source()', 'validate_referral_outputs(uuid)', 'validate_sun_return(uuid)'];

    private const HELPERS = ['lock_financial_context(uuid,uuid)', 'lock_referral_context(uuid,uuid,uuid,uuid)', 'validate_redemption(uuid)', 'validate_participant_allocations(uuid)', 'validate_sun_return(uuid)', 'validate_referral_outputs(uuid)', 'validate_participant_outputs(uuid)'];

    // These four static, read/lock-only bodies require locks on tables with no runtime UPDATE grant.
    private const DEFINERS = ['guard_referral_history_version()', 'lock_referral_context(uuid,uuid,uuid,uuid)', 'guard_financial_write()', 'guard_refund_return_write()'];

    private const UPDATES = [
        'auth_accounts' => ['email', 'password', 'email_verified_at', 'remember_token', 'disabled_at', 'updated_at'],
        'booking_participants' => ['booking_id', 'customer_id', 'participant_identity_snapshot', 'travel_status', 'status_recorded_at', 'status_recorded_by', 'actual_completed_at', 'actual_completed_on', 'completion_confirmed_at', 'completion_confirmed_by', 'completion_source_key', 'completion_source_note', 'registration_state_snapshot', 'member_status_snapshot', 'membership_level_snapshot', 'membership_snapshot_at', 'snapshot_qualification_source', 'snapshot_manual_grant_id', 'own_reward_rate', 'own_qualifying_travel_days', 'own_calculated_suns', 'own_eligibility_outcome', 'own_outcome_reason', 'own_reward_rule_version', 'own_settled_at', 'settlement_status', 'last_settlement_error', 'tour_fee_amount', 'ticket_fee_amount', 'cash_amount', 'suns_used_total', 'sun_discount_amount_total', 'price_snapshot_at', 'currency', 'updated_at'],
        'bookings' => ['departure_id', 'booker_customer_id', 'status', 'confirmed_at', 'completed_at', 'cancelled_at', 'updated_at'],
        'customers' => ['display_name', 'phone', 'email', 'registered_at', 'member_status', 'registration_source', 'first_qualifying_state', 'first_qualifying_participant_id', 'first_qualifying_completed_at', 'first_qualifying_completed_on', 'first_qualifying_source_reference', 'first_qualifying_evidence_note', 'first_qualifying_verified_by', 'first_qualifying_verified_at', 'updated_at'],
        'departures' => ['tour_id', 'starts_at', 'ends_at', 'start_date', 'end_date', 'capacity', 'tour_fee_amount', 'ticket_fee_amount', 'status', 'completed_confirmed_by', 'completed_confirmed_at', 'completion_operation_key', 'updated_at'],
        'manual_vip_grants' => ['revoked_at', 'revoked_by', 'revocation_reason'],
        'notifications' => ['delivery_status', 'attempt_count', 'delivered_at', 'read_at', 'last_error', 'locked_at', 'lease_expires_at', 'claim_token'],
        'operators' => ['customer_id', 'display_name', 'role_reference', 'updated_at'],
        'referral_bonus_days' => ['validity_status'],
        'referral_reward_events' => ['first_qualifying_state_snapshot', 'is_first_qualifying_completion', 'first_completion_source_snapshot', 'reward_rate', 'calculated_suns', 'eligibility_outcome', 'bonus_day_outcome', 'outcome_reason', 'processing_status', 'settled_at', 'last_error'],
        'refunds' => ['actual_cash_refund_amount', 'status', 'executed_at', 'execution_reference', 'failure_information'],
        'sun_returns' => ['status', 'executed_at', 'failure_information'],
        'tours' => ['title', 'description', 'updated_at'],
        'travel_day_facts' => ['travel_date', 'participant_id', 'verified_by', 'verified_at', 'source_note', 'evidence_note', 'validity_status', 'correction_reference'],
        'vip_activities' => ['title', 'description', 'starts_at', 'ends_at', 'location', 'capacity', 'publication_status', 'updated_at'],
        'vip_activity_registrations' => ['registration_status', 'confirmed_at', 'membership_level_snapshot', 'qualification_source_snapshot', 'manual_grant_id_snapshot', 'qualifying_days_snapshot', 'qualification_rule_version', 'confirmation_operation_key', 'updated_at'],
    ];

    private function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    /** @return array{string, string, string} */
    private function identities(): array
    {
        $owner = config('schema-privileges.owner_role');
        $runtime = config('schema-privileges.runtime_role');
        if (! is_string($owner) || ! is_string($runtime) || $owner === '' || $runtime === '' || $owner === $runtime) {
            throw new RuntimeException('Supply distinct SCHEMA_OWNER_ROLE and SCHEMA_RUNTIME_ROLE; migration 40 never creates roles or credentials.');
        }
        $db = DB::connection('pgsql');
        $identity = $db->selectOne('SELECT current_user AS actor, current_database() AS database');
        if ($identity->actor !== $owner) {
            throw new RuntimeException('Run Batch 8 using the designated schema-owner identity.');
        }
        foreach ([$owner, $runtime] as $role) {
            $record = $db->selectOne('SELECT rolsuper,rolcreaterole,rolcreatedb,rolreplication,rolbypassrls,rolcanlogin, EXISTS (SELECT 1 FROM pg_auth_members m WHERE m.member=r.oid) AS has_memberships FROM pg_roles r WHERE rolname=?', [$role]);
            if (! $record || $record->rolsuper || $record->rolcreaterole || $record->rolcreatedb || $record->rolreplication || $record->rolbypassrls || ! $record->rolcanlogin || $record->has_memberships) {
                throw new RuntimeException('Owner/runtime must be standalone non-superuser login roles without role-management or bypass privileges.');
            }
        }
        $objects = $db->selectOne("SELECT EXISTS (SELECT 1 FROM pg_class WHERE relnamespace='public'::regnamespace AND relkind IN ('r','S') AND relowner<>(SELECT oid FROM pg_roles WHERE rolname=?)) OR EXISTS (SELECT 1 FROM pg_proc WHERE pronamespace='public'::regnamespace AND proowner<>(SELECT oid FROM pg_roles WHERE rolname=?)) OR EXISTS (SELECT 1 FROM pg_namespace WHERE nspname='public' AND nspowner<>(SELECT oid FROM pg_roles WHERE rolname=?)) OR EXISTS (SELECT 1 FROM pg_database WHERE datname=current_database() AND datdba<>(SELECT oid FROM pg_roles WHERE rolname=?)) AS foreign_owner", [$owner, $owner, $owner, $owner]);
        if ($objects->foreign_owner) {
            throw new RuntimeException('Environment provisioning must assign database, schema, tables, sequences and functions to the designated owner.');
        }

        return [$owner, $runtime, $identity->database];
    }

    private function revokeRuntime(string $runtime): void
    {
        $db = DB::connection('pgsql');
        $role = $this->identifier($runtime);
        $db->statement("REVOKE ALL PRIVILEGES ON ALL TABLES IN SCHEMA public FROM PUBLIC, {$role}");
        // Table-level REVOKE does not remove old column-level grants.
        foreach ($db->select("SELECT tablename FROM pg_tables WHERE schemaname='public'") as $table) {
            $columns = $db->select('SELECT attname FROM pg_attribute WHERE attrelid=?::regclass AND attnum>0 AND NOT attisdropped', ['public.'.$table->tablename]);
            $list = implode(', ', array_map(fn ($column) => $this->identifier($column->attname), $columns));
            $target = 'public.'.$this->identifier($table->tablename);
            $db->statement("REVOKE SELECT ({$list}), INSERT ({$list}), UPDATE ({$list}), REFERENCES ({$list}) ON {$target} FROM PUBLIC, {$role}");
        }
        $db->statement("REVOKE ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC, {$role}");
        $db->statement("REVOKE ALL PRIVILEGES ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC, {$role}");
    }

    public function up(): void
    {
        [$owner, $runtime, $database] = $this->identities();
        $db = DB::connection('pgsql');
        $expected = [...self::BUSINESS, ...self::TECHNICAL, 'auth_accounts', 'migrations'];
        sort($expected);
        $actual = array_map(fn ($row) => $row->tablename, $db->select("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename"));
        if ($actual !== $expected) {
            throw new RuntimeException('Privilege manifest requires exactly the approved 31 tables.');
        }
        $functions = $db->select("SELECT proname, oidvectortypes(proargtypes) AS args, prosecdef, proconfig FROM pg_proc WHERE pronamespace='public'::regnamespace");
        $signatures = array_map(fn ($f) => $f->proname.'('.str_replace(' ', '', $f->args).')', $functions);
        sort($signatures);
        if ($signatures !== self::FUNCTIONS) {
            throw new RuntimeException('Custom function inventory differs from the reviewed guard manifest.');
        }
        foreach ($functions as $function) {
            if ($function->prosecdef || ! str_contains((string) $function->proconfig, 'search_path=pg_catalog, public')) {
                throw new RuntimeException('Unexpected elevated function or unsafe guard search_path.');
            }
        }
        $role = $this->identifier($runtime);
        $ownerRole = $this->identifier($owner);
        $databaseName = $this->identifier($database);
        $db->statement("REVOKE ALL PRIVILEGES ON DATABASE {$databaseName} FROM PUBLIC, {$role}");
        $db->statement("GRANT CONNECT ON DATABASE {$databaseName} TO {$role}");
        $db->statement("REVOKE ALL PRIVILEGES ON SCHEMA public FROM PUBLIC, {$role}");
        $db->statement("GRANT USAGE ON SCHEMA public TO {$role}");
        $this->revokeRuntime($runtime);
        // Fail closed for future objects: subsequent migrations must extend an explicit manifest.
        $db->statement("ALTER DEFAULT PRIVILEGES FOR ROLE {$ownerRole} REVOKE ALL ON TABLES FROM PUBLIC, {$role}");
        $db->statement("ALTER DEFAULT PRIVILEGES FOR ROLE {$ownerRole} REVOKE ALL ON SEQUENCES FROM PUBLIC, {$role}");
        $db->statement("ALTER DEFAULT PRIVILEGES FOR ROLE {$ownerRole} REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC, {$role}");
        $db->statement("ALTER DEFAULT PRIVILEGES FOR ROLE {$ownerRole} REVOKE ALL ON SCHEMAS FROM PUBLIC, {$role}");
        foreach (['TABLES', 'SEQUENCES', 'FUNCTIONS'] as $kind) {
            $db->statement("ALTER DEFAULT PRIVILEGES FOR ROLE {$ownerRole} IN SCHEMA public REVOKE ALL ON {$kind} FROM PUBLIC, {$role}");
        }
        foreach ([...self::BUSINESS, 'auth_accounts'] as $table) {
            $db->statement('GRANT SELECT, INSERT ON public.'.$this->identifier($table)." TO {$role}");
        }
        foreach (self::UPDATES as $table => $columns) {
            $list = implode(', ', array_map($this->identifier(...), $columns));
            $db->statement('GRANT UPDATE ('.$list.') ON public.'.$this->identifier($table)." TO {$role}");
        }
        foreach (self::TECHNICAL as $table) {
            $db->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON public.'.$this->identifier($table)." TO {$role}");
        }
        $db->statement("GRANT USAGE ON SEQUENCE public.jobs_id_seq, public.failed_jobs_id_seq TO {$role}");
        foreach (self::DEFINERS as $signature) {
            $db->statement('ALTER FUNCTION public.'.$signature.' SECURITY DEFINER');
            $db->statement('ALTER FUNCTION public.'.$signature.' SET search_path = pg_catalog, public, pg_temp');
        }
        foreach (self::HELPERS as $signature) {
            $db->statement('GRANT EXECUTE ON FUNCTION public.'.$signature." TO {$role}");
        }
        // Trigger entry points need no runtime EXECUTE grant: the owner installed the triggers.
    }

    public function down(): void
    {
        [$owner, $runtime, $database] = $this->identities();
        $this->revokeRuntime($runtime);
        foreach (self::DEFINERS as $signature) {
            DB::connection('pgsql')->statement('ALTER FUNCTION public.'.$signature.' SECURITY INVOKER');
            DB::connection('pgsql')->statement('ALTER FUNCTION public.'.$signature.' SET search_path = pg_catalog, public');
        }
        // Rollback fails closed: no PUBLIC defaults, schema CREATE, TEMP or runtime DML is restored.
        // Owner remains able to reverse/rebuild the preceding migrations.
    }
};
