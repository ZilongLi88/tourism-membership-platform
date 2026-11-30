<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        // Replacements support migrate:fresh, which retains standalone functions.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.stamp_travel_correction_audit() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    -- Server-owned metadata in the existing audit JSON, not a new domain field.
    -- Full top-level xid8 survives savepoints and cannot be spoofed by the caller.
    IF NEW.entity_type IN ('customers', 'Customer', 'booking_participants', 'BookingParticipant', 'travel_day_facts', 'TravelDayFact')
       AND jsonb_typeof(NEW.after_values) = 'object' THEN
        NEW.after_values := NEW.after_values || jsonb_build_object('_schema_xact_id', pg_current_xact_id()::text);
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_audit_travel_transaction BEFORE INSERT ON public.audit_logs
FOR EACH ROW EXECUTE FUNCTION public.stamp_travel_correction_audit();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_membership_grant_snapshot() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    grant_id uuid;
    decision_at timestamptz;
    grant_row public.manual_vip_grants%ROWTYPE;
BEGIN
    PERFORM id FROM public.customers WHERE id = NEW.customer_id FOR UPDATE;
    IF TG_TABLE_NAME = 'membership_history' THEN
        IF TG_WHEN = 'AFTER' THEN
            SELECT * INTO NEW FROM public.membership_history WHERE id = NEW.id;
        END IF;
        grant_id := NEW.manual_grant_id;
        decision_at := NEW.evaluated_at;
    ELSE
        IF TG_OP = 'UPDATE' AND ROW(NEW.membership_snapshot_at, NEW.snapshot_qualification_source, NEW.snapshot_manual_grant_id, NEW.customer_id)
            IS NOT DISTINCT FROM ROW(OLD.membership_snapshot_at, OLD.snapshot_qualification_source, OLD.snapshot_manual_grant_id, OLD.customer_id) THEN
            RETURN NEW;
        END IF;
        IF TG_WHEN = 'AFTER' THEN
            SELECT * INTO NEW FROM public.booking_participants WHERE id = NEW.id;
            IF NOT FOUND THEN RETURN NULL; END IF;
        END IF;
        grant_id := NEW.snapshot_manual_grant_id;
        decision_at := NEW.membership_snapshot_at;
    END IF;
    IF grant_id IS NOT NULL THEN
        SELECT * INTO grant_row FROM public.manual_vip_grants WHERE id = grant_id;
        -- Leave nonexistent/wrong-owner targets to the named composite FK.
        IF FOUND AND grant_row.customer_id = NEW.customer_id AND
           (decision_at IS NULL OR NOT isfinite(decision_at) OR grant_row.granted_at > decision_at
            OR grant_row.effective_from > decision_at OR grant_row.expires_at <= decision_at
            OR (grant_row.revoked_at IS NOT NULL AND grant_row.revoked_at <= decision_at)) THEN
            RAISE EXCEPTION 'Grant must be authorized, effective and unrevoked at snapshot capture'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_membership_grant_capture';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_membership_history_grant_capture BEFORE INSERT ON public.membership_history
FOR EACH ROW EXECUTE FUNCTION public.validate_membership_grant_snapshot();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_participants_grant_capture BEFORE INSERT OR UPDATE ON public.booking_participants
FOR EACH ROW EXECUTE FUNCTION public.validate_membership_grant_snapshot();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_membership_history_grant_capture AFTER INSERT ON public.membership_history
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_membership_grant_snapshot();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_participants_grant_capture AFTER INSERT OR UPDATE ON public.booking_participants
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_membership_grant_snapshot();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_participant_membership_snapshot() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'UPDATE' THEN
        IF OLD.membership_snapshot_at IS NOT NULL AND
           ROW(NEW.customer_id, NEW.booking_id, NEW.registration_state_snapshot, NEW.member_status_snapshot,
               NEW.membership_level_snapshot, NEW.membership_snapshot_at, NEW.snapshot_qualification_source, NEW.snapshot_manual_grant_id)
           IS DISTINCT FROM
           ROW(OLD.customer_id, OLD.booking_id, OLD.registration_state_snapshot, OLD.member_status_snapshot,
               OLD.membership_level_snapshot, OLD.membership_snapshot_at, OLD.snapshot_qualification_source, OLD.snapshot_manual_grant_id) THEN
            RAISE EXCEPTION 'Captured trip-start membership snapshot is immutable'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_participants_snapshot_immutable';
        END IF;
        IF (OLD.own_reward_rate IS NOT NULL AND NEW.own_reward_rate IS DISTINCT FROM OLD.own_reward_rate)
           OR (OLD.own_reward_rule_version IS NOT NULL AND NEW.own_reward_rule_version IS DISTINCT FROM OLD.own_reward_rule_version)
           OR (OLD.completion_source_key IS NOT NULL AND NEW.completion_source_key IS DISTINCT FROM OLD.completion_source_key) THEN
            RAISE EXCEPTION 'Captured reward rule and completion source identity are immutable'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_participants_source_immutable';
        END IF;
        IF OLD.own_eligibility_outcome IN ('Eligible', 'Ineligible') AND
           ROW(NEW.own_eligibility_outcome, NEW.own_outcome_reason, NEW.own_qualifying_travel_days, NEW.own_calculated_suns)
           IS DISTINCT FROM ROW(OLD.own_eligibility_outcome, OLD.own_outcome_reason, OLD.own_qualifying_travel_days, OLD.own_calculated_suns) THEN
            RAISE EXCEPTION 'Decided Own evidence is immutable; unresolved outcomes may still be decided'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_participants_decided_snapshot';
        END IF;
        IF OLD.own_settled_at IS NOT NULL AND
           ROW(NEW.own_eligibility_outcome, NEW.own_outcome_reason, NEW.own_qualifying_travel_days, NEW.own_calculated_suns, NEW.own_settled_at)
           IS DISTINCT FROM ROW(OLD.own_eligibility_outcome, OLD.own_outcome_reason, OLD.own_qualifying_travel_days, OLD.own_calculated_suns, OLD.own_settled_at) THEN
            RAISE EXCEPTION 'Historical correction must preserve settled Own results'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_participants_settled_snapshot';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_participants_membership_snapshot BEFORE UPDATE ON public.booking_participants
FOR EACH ROW EXECUTE FUNCTION public.guard_participant_membership_snapshot();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_travel_fact_provenance() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Travel evidence must be corrected, not deleted'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_travel_fact_provenance';
    END IF;
    PERFORM id FROM public.customers WHERE id = NEW.customer_id FOR UPDATE;
    IF TG_OP = 'UPDATE' THEN
        IF ROW(NEW.id, NEW.customer_id, NEW.source_type, NEW.source_reference, NEW.source_key, NEW.imported_at, NEW.created_at)
            IS DISTINCT FROM ROW(OLD.id, OLD.customer_id, OLD.source_type, OLD.source_reference, OLD.source_key, OLD.imported_at, OLD.created_at) THEN
            RAISE EXCEPTION 'Travel fact source identity and original provenance are immutable'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_travel_fact_provenance';
        END IF;
        IF NEW IS DISTINCT FROM OLD AND NEW.correction_reference IS NULL THEN
            RAISE EXCEPTION 'Canonical travel correction requires a correction reference'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_travel_fact_correction_reference';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_travel_fact_provenance BEFORE INSERT OR UPDATE OR DELETE ON public.travel_day_facts
FOR EACH ROW EXECUTE FUNCTION public.guard_travel_fact_provenance();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.require_travel_correction_audit() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public SET timezone = 'UTC' AS $guard$
DECLARE
    old_values jsonb := to_jsonb(OLD);
    new_values jsonb := to_jsonb(NEW);
    protected_fields text[];
    before_change jsonb;
    after_change jsonb;
    model_name text;
BEGIN
    IF TG_TABLE_NAME = 'customers' THEN
        protected_fields := ARRAY['first_qualifying_state','first_qualifying_participant_id','first_qualifying_completed_at',
            'first_qualifying_completed_on','first_qualifying_source_reference','first_qualifying_evidence_note',
            'first_qualifying_verified_by','first_qualifying_verified_at'];
        model_name := 'Customer';
    ELSIF TG_TABLE_NAME = 'booking_participants' THEN
        IF OLD.actual_completed_on IS NULL AND OLD.actual_completed_at IS NULL AND OLD.completion_confirmed_at IS NULL THEN
            RETURN NULL;
        END IF;
        protected_fields := ARRAY['customer_id','booking_id','travel_status','status_recorded_at','status_recorded_by',
            'actual_completed_at','actual_completed_on','completion_confirmed_at','completion_confirmed_by',
            'completion_source_key','completion_source_note'];
        model_name := 'BookingParticipant';
    ELSE
        protected_fields := ARRAY['participant_id','travel_date','verified_by','verified_at','source_note','evidence_note','validity_status','correction_reference'];
        model_name := 'TravelDayFact';
    END IF;
    SELECT jsonb_object_agg(k, old_values -> k), jsonb_object_agg(k, new_values -> k)
      INTO before_change, after_change FROM unnest(protected_fields) AS k
      WHERE old_values -> k IS DISTINCT FROM new_values -> k;
    IF before_change IS NULL THEN RETURN NULL; END IF;
    -- Audit may follow the UPDATE; the deferred trigger checks at commit.
    -- Compare each changed protected field, permitting additional initiator/review metadata.
    IF NOT EXISTS (SELECT 1 FROM public.audit_logs a
        WHERE a.entity_type IN (TG_TABLE_NAME, model_name) AND a.entity_id = NEW.id
          AND a.before_values @> before_change AND a.after_values @> after_change
          AND a.after_values ->> '_schema_xact_id' = pg_current_xact_id()::text) THEN
        RAISE EXCEPTION 'Correction requires matching before/after audit in the same transaction'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_travel_correction_audit';
    END IF;
    RETURN NULL;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_customers_first_evidence_audit AFTER UPDATE ON public.customers
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.require_travel_correction_audit();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_participants_completion_audit AFTER UPDATE ON public.booking_participants
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.require_travel_correction_audit();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_travel_facts_correction_audit AFTER UPDATE ON public.travel_day_facts
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.require_travel_correction_audit();
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement('DROP TRIGGER ct_participants_grant_capture ON public.booking_participants');
        DB::connection('pgsql')->statement('DROP TRIGGER ct_membership_history_grant_capture ON public.membership_history');
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER ct_travel_facts_correction_audit ON public.travel_day_facts
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER ct_participants_completion_audit ON public.booking_participants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER ct_customers_first_evidence_audit ON public.customers
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_travel_fact_provenance ON public.travel_day_facts
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_participants_membership_snapshot ON public.booking_participants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_participants_grant_capture ON public.booking_participants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_membership_history_grant_capture ON public.membership_history
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_audit_travel_transaction ON public.audit_logs
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.require_travel_correction_audit()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_travel_fact_provenance()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_participant_membership_snapshot()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.validate_membership_grant_snapshot()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.stamp_travel_correction_audit()
SQL);
    }
};
