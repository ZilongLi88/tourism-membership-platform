<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

-- A separate function namespace preserves migration 40's immutable public guard manifest on migrate:fresh.
CREATE SCHEMA IF NOT EXISTS auth_foundation;
REVOKE ALL ON SCHEMA auth_foundation FROM PUBLIC;
CREATE TABLE public.phone_otp_challenges (
 id uuid CONSTRAINT pk_phone_otp_challenges PRIMARY KEY,
 purpose text NOT NULL,
 customer_id uuid NULL REFERENCES public.customers(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 auth_account_id uuid NULL REFERENCES public.auth_accounts(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 intent_id uuid NOT NULL,
 phone_e164 varchar(16) NOT NULL,
 context_digest char(64) NOT NULL,
 session_binding_digest char(64) NOT NULL,
 code_mac char(64) NOT NULL,
 key_id varchar(32) NOT NULL,
 attempt_count integer NOT NULL DEFAULT 0,
 attempt_limit integer NOT NULL,
 created_at timestamptz(6) NOT NULL,
 expires_at timestamptz(6) NOT NULL,
 sent_at timestamptz(6) NULL,
 verified_at timestamptz(6) NULL,
 consumed_at timestamptz(6) NULL,
 invalidated_at timestamptz(6) NULL,
 CONSTRAINT ck_phone_otp_purpose CHECK (purpose IN ('registration','password_reset','phone_change')),
 CONSTRAINT ck_phone_otp_source CHECK ((purpose='registration' AND auth_account_id IS NULL) OR (purpose='password_reset' AND customer_id IS NOT NULL AND auth_account_id IS NOT NULL) OR (purpose='phone_change' AND customer_id IS NOT NULL)),
 CONSTRAINT ck_phone_otp_destination CHECK (phone_e164 ~ '^\+[1-9][0-9]{1,14}$'),
 CONSTRAINT ck_phone_otp_digests CHECK (context_digest ~ '^[0-9a-f]{64}$' AND session_binding_digest ~ '^[0-9a-f]{64}$' AND code_mac ~ '^[0-9a-f]{64}$' AND btrim(key_id)<>''),
 CONSTRAINT ck_phone_otp_attempts CHECK (attempt_count BETWEEN 0 AND attempt_limit AND attempt_limit>0),
 CONSTRAINT ck_phone_otp_times CHECK (isfinite(created_at) AND isfinite(expires_at) AND expires_at>created_at AND (sent_at IS NULL OR (isfinite(sent_at) AND sent_at>=created_at)) AND (verified_at IS NULL OR (isfinite(verified_at) AND verified_at>=created_at AND verified_at<expires_at)) AND (consumed_at IS NULL OR (verified_at IS NOT NULL AND isfinite(consumed_at) AND consumed_at>=verified_at AND consumed_at<expires_at)) AND (invalidated_at IS NULL OR (isfinite(invalidated_at) AND invalidated_at>=created_at)))
);
CREATE UNIQUE INDEX uq_phone_otp_live_intent ON public.phone_otp_challenges(purpose,intent_id) WHERE consumed_at IS NULL AND invalidated_at IS NULL;
CREATE INDEX ix_phone_otp_expiry ON public.phone_otp_challenges(expires_at);
CREATE INDEX ix_phone_otp_customer ON public.phone_otp_challenges(customer_id,purpose) WHERE customer_id IS NOT NULL;
CREATE INDEX ix_phone_otp_account ON public.phone_otp_challenges(auth_account_id) WHERE auth_account_id IS NOT NULL;
CREATE INDEX ix_phone_otp_destination ON public.phone_otp_challenges(phone_e164,created_at);
CREATE OR REPLACE FUNCTION auth_foundation.guard_phone_otp() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public,pg_temp AS $$
BEGIN
 IF TG_OP='INSERT' THEN
  IF NEW.attempt_count<>0 OR NEW.verified_at IS NOT NULL OR NEW.consumed_at IS NOT NULL OR NEW.invalidated_at IS NOT NULL THEN RAISE EXCEPTION 'OTP must be issued unverified and unused' USING ERRCODE='23514'; END IF;
 ELSE
  IF (to_jsonb(NEW)-ARRAY['attempt_count','sent_at','verified_at','consumed_at','invalidated_at']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['attempt_count','sent_at','verified_at','consumed_at','invalidated_at'])
   OR NEW.attempt_count<OLD.attempt_count OR NEW.attempt_count>OLD.attempt_count+1
   OR (OLD.sent_at IS NOT NULL AND NEW.sent_at IS DISTINCT FROM OLD.sent_at)
   OR (OLD.verified_at IS NOT NULL AND NEW.verified_at IS DISTINCT FROM OLD.verified_at)
   OR (OLD.consumed_at IS NOT NULL AND NEW.consumed_at IS DISTINCT FROM OLD.consumed_at)
   OR (OLD.invalidated_at IS NOT NULL AND NEW.invalidated_at IS DISTINCT FROM OLD.invalidated_at) THEN RAISE EXCEPTION 'Immutable OTP evidence' USING ERRCODE='23514'; END IF;
  IF (NEW.verified_at IS DISTINCT FROM OLD.verified_at OR NEW.consumed_at IS DISTINCT FROM OLD.consumed_at OR NEW.attempt_count<>OLD.attempt_count)
    AND (OLD.consumed_at IS NOT NULL OR OLD.invalidated_at IS NOT NULL OR OLD.expires_at<=clock_timestamp() OR (OLD.attempt_count>=OLD.attempt_limit AND (NEW.verified_at IS DISTINCT FROM OLD.verified_at OR NEW.attempt_count<>OLD.attempt_count))) THEN RAISE EXCEPTION 'OTP is no longer usable' USING ERRCODE='23514'; END IF;
  IF NEW.verified_at IS DISTINCT FROM OLD.verified_at AND (OLD.sent_at IS NULL OR NEW.attempt_count<>OLD.attempt_count+1) THEN RAISE EXCEPTION 'OTP verification requires a sent challenge and attempt' USING ERRCODE='23514'; END IF;
 END IF;
 IF NEW.auth_account_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.auth_accounts a WHERE a.id=NEW.auth_account_id AND a.customer_id=NEW.customer_id AND a.disabled_at IS NULL) THEN
  -- Invalidation must remain possible after disabling an account.
  IF TG_OP='INSERT' OR NEW.invalidated_at IS NULL THEN RAISE EXCEPTION 'OTP account ownership or state invalid' USING ERRCODE='23514'; END IF;
 END IF;
 IF NEW.purpose='password_reset' AND NEW.invalidated_at IS NULL AND NOT EXISTS (SELECT 1 FROM public.customers c WHERE c.id=NEW.customer_id AND c.phone=NEW.phone_e164 AND c.phone_verified_at IS NOT NULL) THEN RAISE EXCEPTION 'Reset OTP requires current verified destination' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER trg_phone_otp_guard BEFORE INSERT OR UPDATE ON public.phone_otp_challenges FOR EACH ROW EXECUTE FUNCTION auth_foundation.guard_phone_otp();
REVOKE ALL ON FUNCTION auth_foundation.guard_phone_otp() FROM PUBLIC;

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

DO $$ BEGIN IF EXISTS (SELECT 1 FROM public.phone_otp_challenges) THEN RAISE EXCEPTION 'Refusing lossy OTP rollback'; END IF; END $$;
DROP TABLE public.phone_otp_challenges;
DROP FUNCTION auth_foundation.guard_phone_otp();
DROP SCHEMA auth_foundation;

SQL);
    }
};
