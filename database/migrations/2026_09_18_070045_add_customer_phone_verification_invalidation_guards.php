<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

CREATE OR REPLACE FUNCTION auth_foundation.invalidate_customer_phone() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public,pg_temp AS $$
BEGIN
 IF NEW.phone IS DISTINCT FROM OLD.phone THEN
  NEW.phone_verified_at:=NULL;
  PERFORM 1 FROM public.auth_accounts WHERE customer_id=OLD.id ORDER BY id FOR UPDATE;
  PERFORM 1 FROM public.phone_otp_challenges WHERE customer_id=OLD.id ORDER BY id FOR UPDATE;
  UPDATE public.phone_otp_challenges SET invalidated_at=greatest(clock_timestamp(),created_at) WHERE customer_id=OLD.id AND consumed_at IS NULL AND invalidated_at IS NULL;
  PERFORM 1 FROM public.customer_password_reset_grants WHERE customer_id=OLD.id ORDER BY id FOR UPDATE;
  UPDATE public.customer_password_reset_grants SET invalidated_at=greatest(clock_timestamp(),created_at) WHERE customer_id=OLD.id AND consumed_at IS NULL AND invalidated_at IS NULL;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER trg_customer_phone_invalidation BEFORE UPDATE ON public.customers FOR EACH ROW EXECUTE FUNCTION auth_foundation.invalidate_customer_phone();
CREATE OR REPLACE FUNCTION auth_foundation.require_customer_identity_audit() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE before_data jsonb; after_data jsonb;
BEGIN
 before_data:=jsonb_build_object('display_name',OLD.display_name,'date_of_birth',OLD.date_of_birth,'phone',OLD.phone,'phone_verified_at',OLD.phone_verified_at);
 after_data:=jsonb_build_object('display_name',NEW.display_name,'date_of_birth',NEW.date_of_birth,'phone',NEW.phone,'phone_verified_at',NEW.phone_verified_at);
 IF before_data IS DISTINCT FROM after_data AND NOT EXISTS (SELECT 1 FROM public.audit_logs a WHERE a.entity_type='Customer' AND a.entity_id=NEW.id AND a.action='customer_identity_changed' AND a.before_values @> before_data AND a.after_values @> (after_data||jsonb_build_object('_schema_xact_id',pg_current_xact_id()::text))) THEN RAISE EXCEPTION 'Identity changes require exact same-transaction audit' USING ERRCODE='23514'; END IF;
 RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER ct_customer_identity_audit AFTER UPDATE ON public.customers DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION auth_foundation.require_customer_identity_audit();
CREATE OR REPLACE FUNCTION auth_foundation.invalidate_account_proofs() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public,pg_temp AS $$
BEGIN
 IF NEW.password IS DISTINCT FROM OLD.password OR NEW.disabled_at IS DISTINCT FROM OLD.disabled_at THEN
  PERFORM 1 FROM public.phone_otp_challenges WHERE auth_account_id=OLD.id ORDER BY id FOR UPDATE;
  UPDATE public.phone_otp_challenges SET invalidated_at=greatest(clock_timestamp(),created_at) WHERE auth_account_id=OLD.id AND consumed_at IS NULL AND invalidated_at IS NULL;
  PERFORM 1 FROM public.customer_password_reset_grants WHERE auth_account_id=OLD.id ORDER BY id FOR UPDATE;
  UPDATE public.customer_password_reset_grants SET invalidated_at=greatest(clock_timestamp(),created_at) WHERE auth_account_id=OLD.id AND consumed_at IS NULL AND invalidated_at IS NULL;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER trg_account_proof_invalidation BEFORE UPDATE ON public.auth_accounts FOR EACH ROW EXECUTE FUNCTION auth_foundation.invalidate_account_proofs();
REVOKE ALL ON FUNCTION auth_foundation.invalidate_customer_phone(), auth_foundation.require_customer_identity_audit(), auth_foundation.invalidate_account_proofs() FROM PUBLIC;

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

DROP TRIGGER trg_customer_phone_invalidation ON public.customers;
DROP TRIGGER ct_customer_identity_audit ON public.customers;
DROP TRIGGER trg_account_proof_invalidation ON public.auth_accounts;
DROP FUNCTION auth_foundation.invalidate_customer_phone();
DROP FUNCTION auth_foundation.require_customer_identity_audit();
DROP FUNCTION auth_foundation.invalidate_account_proofs();

SQL);
    }
};
