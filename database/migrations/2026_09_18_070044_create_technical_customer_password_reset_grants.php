<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

CREATE TABLE public.customer_password_reset_grants (
 id uuid CONSTRAINT pk_customer_password_reset_grants PRIMARY KEY,
 customer_id uuid NOT NULL REFERENCES public.customers(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 auth_account_id uuid NOT NULL REFERENCES public.auth_accounts(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 authorization_audit_id uuid NOT NULL REFERENCES public.audit_logs(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 token_digest char(64) NOT NULL,
 credential_state_digest char(64) NOT NULL,
 session_binding_digest char(64) NOT NULL,
 created_at timestamptz(6) NOT NULL,
 expires_at timestamptz(6) NOT NULL,
 consumed_at timestamptz(6) NULL,
 invalidated_at timestamptz(6) NULL,
 source text NOT NULL,
 CONSTRAINT uq_reset_grant_token UNIQUE(token_digest),
 CONSTRAINT uq_reset_grant_audit UNIQUE(authorization_audit_id),
 CONSTRAINT ck_reset_grant_source CHECK (source IN ('phone_otp','admin_identity_review')),
 CONSTRAINT ck_reset_grant_digests CHECK (token_digest ~ '^[0-9a-f]{64}$' AND credential_state_digest ~ '^[0-9a-f]{64}$' AND session_binding_digest ~ '^[0-9a-f]{64}$'),
 CONSTRAINT ck_reset_grant_times CHECK (isfinite(created_at) AND isfinite(expires_at) AND expires_at>created_at AND (consumed_at IS NULL OR (isfinite(consumed_at) AND consumed_at>=created_at AND consumed_at<expires_at)) AND (invalidated_at IS NULL OR (isfinite(invalidated_at) AND invalidated_at>=created_at)))
);
CREATE INDEX ix_reset_grant_customer ON public.customer_password_reset_grants(customer_id);
CREATE INDEX ix_reset_grant_account ON public.customer_password_reset_grants(auth_account_id);
CREATE INDEX ix_reset_grant_expiry ON public.customer_password_reset_grants(expires_at);
CREATE OR REPLACE FUNCTION auth_foundation.stamp_identity_audit() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public,pg_temp AS $$
BEGIN
 IF NEW.action IN ('customer_identity_changed','password_reset_authorized') THEN
 NEW.after_values:=coalesce(NEW.after_values,'{}'::jsonb)||jsonb_build_object('_schema_xact_id',pg_current_xact_id()::text);
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER trg_identity_audit_stamp BEFORE INSERT ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION auth_foundation.stamp_identity_audit();
CREATE OR REPLACE FUNCTION auth_foundation.guard_reset_grant() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE a public.audit_logs%ROWTYPE;
BEGIN
 IF TG_OP='UPDATE' THEN
  IF (to_jsonb(NEW)-ARRAY['consumed_at','invalidated_at']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['consumed_at','invalidated_at']) OR (OLD.consumed_at IS NOT NULL AND NEW.consumed_at IS DISTINCT FROM OLD.consumed_at) OR (OLD.invalidated_at IS NOT NULL AND NEW.invalidated_at IS DISTINCT FROM OLD.invalidated_at) THEN RAISE EXCEPTION 'Immutable reset grant' USING ERRCODE='23514'; END IF;
  IF NEW.consumed_at IS DISTINCT FROM OLD.consumed_at AND (OLD.invalidated_at IS NOT NULL OR OLD.expires_at<=clock_timestamp()) THEN RAISE EXCEPTION 'Reset grant expired or invalidated' USING ERRCODE='23514'; END IF;
 ELSE
  IF NEW.consumed_at IS NOT NULL OR NEW.invalidated_at IS NOT NULL THEN RAISE EXCEPTION 'Issue unused reset grant' USING ERRCODE='23514'; END IF;
  SELECT * INTO a FROM public.audit_logs WHERE id=NEW.authorization_audit_id;
  IF a.id IS NULL OR a.entity_type<>'AuthAccount' OR a.entity_id<>NEW.auth_account_id OR a.action<>'password_reset_authorized'
   OR NOT (a.after_values @> jsonb_build_object('customer_id',NEW.customer_id,'source',NEW.source,'grant_id',NEW.id,'_schema_xact_id',pg_current_xact_id()::text)) THEN RAISE EXCEPTION 'Reset grant requires same-transaction target audit' USING ERRCODE='23514'; END IF;
  IF NEW.source='admin_identity_review' THEN
   IF a.actor_kind<>'Operator' OR NOT EXISTS (SELECT 1 FROM public.operators WHERE id=a.performed_by AND role_reference='Admin') OR nullif(btrim(a.after_values->>'identity_evidence_reference'),'') IS NULL
    OR NOT EXISTS (SELECT 1 FROM public.auth_accounts WHERE id::text=a.after_values->>'authorizing_account_id' AND operator_id=a.performed_by AND disabled_at IS NULL AND email_verified_at IS NOT NULL)
    THEN RAISE EXCEPTION 'Assisted reset requires enabled Admin and identity evidence' USING ERRCODE='23514'; END IF;
  ELSE
   PERFORM 1 FROM public.phone_otp_challenges WHERE id::text=a.after_values->>'challenge_id' FOR UPDATE;
   IF EXISTS (SELECT 1 FROM public.customer_password_reset_grants g JOIN public.audit_logs prior ON prior.id=g.authorization_audit_id WHERE g.source='phone_otp' AND prior.after_values->>'challenge_id'=a.after_values->>'challenge_id') THEN RAISE EXCEPTION 'OTP already authorized a reset grant' USING ERRCODE='23514'; END IF;
   IF NOT EXISTS (SELECT 1 FROM public.phone_otp_challenges p WHERE p.id::text=a.after_values->>'challenge_id' AND p.customer_id=NEW.customer_id AND p.auth_account_id=NEW.auth_account_id AND p.purpose='password_reset' AND p.consumed_at IS NOT NULL AND p.invalidated_at IS NULL AND p.expires_at>clock_timestamp() AND p.session_binding_digest=NEW.session_binding_digest AND p.xmin::text=(pg_current_xact_id()::text::bigint % 4294967296)::text) THEN RAISE EXCEPTION 'Reset grant requires consumed matching OTP in this transaction' USING ERRCODE='23514'; END IF;
  END IF;
 END IF;
 IF NEW.invalidated_at IS NULL AND NOT EXISTS (SELECT 1 FROM public.auth_accounts WHERE id=NEW.auth_account_id AND customer_id=NEW.customer_id AND disabled_at IS NULL) THEN RAISE EXCEPTION 'Reset account invalid' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER trg_reset_grant_guard BEFORE INSERT OR UPDATE ON public.customer_password_reset_grants FOR EACH ROW EXECUTE FUNCTION auth_foundation.guard_reset_grant();
REVOKE ALL ON FUNCTION auth_foundation.stamp_identity_audit(), auth_foundation.guard_reset_grant() FROM PUBLIC;

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

DO $$ BEGIN IF EXISTS (SELECT 1 FROM public.customer_password_reset_grants) THEN RAISE EXCEPTION 'Refusing lossy reset-grant rollback'; END IF; END $$;
DROP TABLE public.customer_password_reset_grants;
DROP TRIGGER trg_identity_audit_stamp ON public.audit_logs;
DROP FUNCTION auth_foundation.guard_reset_grant();
DROP FUNCTION auth_foundation.stamp_identity_audit();

SQL);
    }
};
