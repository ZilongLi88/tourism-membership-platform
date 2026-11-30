<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        // Standalone functions survive migrate:fresh; replace and explicitly remove on rollback.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_referral_root() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND NEW IS DISTINCT FROM OLD) THEN
        RAISE EXCEPTION 'Referral root identity is immutable' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_root_immutable';
    END IF;
    PERFORM id FROM public.customers WHERE id = NEW.referred_customer_id FOR UPDATE;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_referral_root_guard BEFORE INSERT OR UPDATE OR DELETE ON public.referral_relationships
FOR EACH ROW EXECUTE FUNCTION public.guard_referral_root();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_referral_history_version() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    referred_id uuid;
    last_version integer;
    prior public.referral_relationship_history%ROWTYPE;
BEGIN
    SELECT referred_customer_id INTO referred_id FROM public.referral_relationships WHERE id = NEW.relationship_id;
    PERFORM id FROM public.customers WHERE id = referred_id FOR UPDATE;
    PERFORM id FROM public.referral_relationships WHERE id = NEW.relationship_id FOR UPDATE;
    SELECT max(version) INTO last_version FROM public.referral_relationship_history WHERE relationship_id = NEW.relationship_id;
    IF EXISTS (SELECT 1 FROM public.referral_relationship_history WHERE relationship_id = NEW.relationship_id AND version = NEW.version) THEN
        RETURN NEW; -- Named UNIQUE reports duplicate versions.
    END IF;
    IF last_version IS NULL THEN
        IF NEW.old_referrer_customer_id IS NOT NULL THEN
            RAISE EXCEPTION 'Initial referral history cannot claim a prior Referrer' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_history_prior';
        END IF;
    ELSE
        IF NEW.version <= last_version THEN
            RAISE EXCEPTION 'Referral versions must advance' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_history_version_order';
        END IF;
        SELECT * INTO prior FROM public.referral_relationship_history
          WHERE relationship_id = NEW.relationship_id
            AND (NEW.effective_from IS NULL OR effective_from IS NULL OR effective_from <= NEW.effective_from)
          ORDER BY effective_from DESC NULLS LAST, version DESC LIMIT 1;
        IF NOT FOUND OR NEW.old_referrer_customer_id IS DISTINCT FROM prior.new_referrer_customer_id THEN
            RAISE EXCEPTION 'Correction must identify the prior applicable Referrer; ambiguous history requires review'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_history_prior';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_referral_history_version BEFORE INSERT ON public.referral_relationship_history
FOR EACH ROW EXECUTE FUNCTION public.guard_referral_history_version();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.lock_referral_context(a uuid, b uuid, participant uuid, history uuid) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE booking uuid; departure uuid; root uuid;
BEGIN
    PERFORM id FROM public.customers WHERE id IN (a, b) ORDER BY id FOR UPDATE;
    SELECT p.booking_id, k.departure_id INTO booking, departure FROM public.booking_participants p
        JOIN public.bookings k ON k.id = p.booking_id WHERE p.id = participant;
    PERFORM id FROM public.departures WHERE id = departure FOR UPDATE;
    PERFORM id FROM public.bookings WHERE id = booking FOR UPDATE;
    PERFORM id FROM public.booking_participants WHERE id = participant FOR UPDATE;
    SELECT relationship_id INTO root FROM public.referral_relationship_history WHERE id = history;
    PERFORM id FROM public.referral_relationships WHERE id = root FOR UPDATE;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_referral_event_write() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Referral decisions must be preserved' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_event_immutable';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        IF (to_jsonb(NEW) - ARRAY['first_qualifying_state_snapshot','is_first_qualifying_completion','first_completion_source_snapshot',
             'reward_rate','calculated_suns','eligibility_outcome','bonus_day_outcome','outcome_reason','processing_status','settled_at','last_error'])
           IS DISTINCT FROM
           (to_jsonb(OLD) - ARRAY['first_qualifying_state_snapshot','is_first_qualifying_completion','first_completion_source_snapshot',
             'reward_rate','calculated_suns','eligibility_outcome','bonus_day_outcome','outcome_reason','processing_status','settled_at','last_error']) THEN
            RAISE EXCEPTION 'Referral source attribution and eligibility snapshot are immutable' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_event_immutable';
        END IF;
        IF (OLD.eligibility_outcome <> 'PendingDecision' AND ROW(NEW.eligibility_outcome,NEW.reward_rate,NEW.calculated_suns)
              IS DISTINCT FROM ROW(OLD.eligibility_outcome,OLD.reward_rate,OLD.calculated_suns))
           OR (OLD.bonus_day_outcome <> 'PendingDecision' AND NEW.bonus_day_outcome IS DISTINCT FROM OLD.bonus_day_outcome)
           OR (OLD.first_qualifying_state_snapshot <> 'Unknown' AND NEW.first_qualifying_state_snapshot IS DISTINCT FROM OLD.first_qualifying_state_snapshot)
           OR (OLD.is_first_qualifying_completion IS NOT NULL AND NEW.is_first_qualifying_completion IS DISTINCT FROM OLD.is_first_qualifying_completion)
           OR (OLD.first_completion_source_snapshot IS NOT NULL AND NEW.first_completion_source_snapshot IS DISTINCT FROM OLD.first_completion_source_snapshot)
           OR (OLD.settled_at IS NOT NULL AND NEW.settled_at IS DISTINCT FROM OLD.settled_at)
           OR (NEW.outcome_reason IS DISTINCT FROM OLD.outcome_reason AND NEW.eligibility_outcome = OLD.eligibility_outcome AND NEW.bonus_day_outcome = OLD.bonus_day_outcome) THEN
            RAISE EXCEPTION 'Decided referral evidence cannot be rewritten through processing metadata' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_event_decided';
        END IF;
    END IF;
    PERFORM public.lock_referral_context(NEW.referrer_customer_id_snapshot, NEW.referred_customer_id_snapshot, NEW.participant_id, NEW.relationship_history_id);
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_referral_event_write BEFORE INSERT OR UPDATE OR DELETE ON public.referral_reward_events
FOR EACH ROW EXECUTE FUNCTION public.guard_referral_event_write();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_referral_event_source() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    e public.referral_reward_events%ROWTYPE;
    h public.referral_relationship_history%ROWTYPE;
    p public.booking_participants%ROWTYPE;
    b public.customers%ROWTYPE;
    g public.manual_vip_grants%ROWTYPE;
    root_b uuid;
BEGIN
    IF TG_OP = 'UPDATE' AND ROW(NEW.eligibility_outcome,NEW.bonus_day_outcome,NEW.is_first_qualifying_completion,NEW.first_qualifying_state_snapshot,NEW.first_completion_source_snapshot)
        IS NOT DISTINCT FROM ROW(OLD.eligibility_outcome,OLD.bonus_day_outcome,OLD.is_first_qualifying_completion,OLD.first_qualifying_state_snapshot,OLD.first_completion_source_snapshot) THEN
        RETURN NULL; -- Later metadata/fact corrections do not replay original eligibility.
    END IF;
    PERFORM public.lock_referral_context(NEW.referrer_customer_id_snapshot, NEW.referred_customer_id_snapshot, NEW.participant_id, NEW.relationship_history_id);
    SELECT * INTO e FROM public.referral_reward_events WHERE id = NEW.id;
    IF NOT FOUND THEN RETURN NULL; END IF;
    SELECT * INTO h FROM public.referral_relationship_history WHERE id = e.relationship_history_id;
    SELECT referred_customer_id INTO root_b FROM public.referral_relationships WHERE id = h.relationship_id;
    SELECT * INTO p FROM public.booking_participants WHERE id = e.participant_id;
    SELECT * INTO b FROM public.customers WHERE id = e.referred_customer_id_snapshot;
    IF h.new_referrer_customer_id IS DISTINCT FROM e.referrer_customer_id_snapshot OR root_b IS DISTINCT FROM e.referred_customer_id_snapshot
       OR p.customer_id IS DISTINCT FROM e.referred_customer_id_snapshot OR h.relationship_status <> 'Confirmed'
       OR h.effective_from > e.eligibility_snapshot_at THEN
        RAISE EXCEPTION 'Referral event must match confirmed A/B/history and effective source' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_event_source';
    END IF;
    IF EXISTS (SELECT 1 FROM public.referral_relationship_history other
        WHERE other.relationship_id = h.relationship_id AND other.relationship_status = 'Confirmed'
          AND other.effective_from <= e.eligibility_snapshot_at
          AND ROW(other.effective_from, other.version) > ROW(h.effective_from, h.version)) THEN
        RAISE EXCEPTION 'Selected referral history is not applicable at the saved decision instant' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_event_source';
    END IF;
    IF p.travel_status <> 'Travelled' OR p.completion_confirmed_at IS NULL
       OR p.actual_completed_on IS DISTINCT FROM e.event_business_date
       OR e.event_business_date IS DISTINCT FROM (SELECT max(travel_date) FROM public.travel_day_facts WHERE participant_id = p.id AND validity_status = 'Valid')
       OR NOT EXISTS (SELECT 1 FROM public.travel_day_facts f WHERE f.participant_id = p.id AND f.validity_status = 'Valid' AND f.source_type = 'system_trip') THEN
        RAISE EXCEPTION 'Referral events need verified normal travel and factual completion dates, not imported-only evidence'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_event_travel';
    END IF;
    IF TG_OP = 'INSERT' AND e.manual_grant_id_snapshot IS NOT NULL THEN
        SELECT * INTO g FROM public.manual_vip_grants WHERE id = e.manual_grant_id_snapshot;
        IF g.granted_at > e.eligibility_snapshot_at OR g.effective_from > e.eligibility_snapshot_at
            OR g.expires_at <= e.eligibility_snapshot_at OR (g.revoked_at IS NOT NULL AND g.revoked_at <= e.eligibility_snapshot_at) THEN
            RAISE EXCEPTION 'Referral Grant must be valid at original snapshot capture' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_grant_capture';
        END IF;
    END IF;
    IF e.eligibility_outcome = 'Eligible' AND EXISTS (
        SELECT 1 FROM public.referral_relationships r CROSS JOIN LATERAL (
            SELECT h2.new_referrer_customer_id FROM public.referral_relationship_history h2
            WHERE h2.relationship_id = r.id AND h2.relationship_status = 'Confirmed' AND h2.effective_from <= e.eligibility_snapshot_at
            ORDER BY h2.effective_from DESC, h2.version DESC LIMIT 1
        ) applicable WHERE r.referred_customer_id = e.referred_customer_id_snapshot AND r.id <> h.relationship_id
          AND applicable.new_referrer_customer_id <> e.referrer_customer_id_snapshot) THEN
        RAISE EXCEPTION 'Competing confirmed referral attribution requires review'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_attribution_review';
    END IF;
    IF e.is_first_qualifying_completion IS TRUE THEN
        IF b.first_qualifying_state IS DISTINCT FROM 'FirstConfirmed' OR b.first_qualifying_participant_id IS DISTINCT FROM p.id
            OR b.first_qualifying_completed_on IS DISTINCT FROM e.event_business_date THEN
            RAISE EXCEPTION 'First referral outcome needs verified first-Participant evidence' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_first_evidence';
        END IF;
        IF EXISTS (SELECT 1 FROM public.referral_reward_events prior
            WHERE prior.referred_customer_id_snapshot = e.referred_customer_id_snapshot AND prior.id <> e.id
              AND ((prior.is_first_qualifying_completion IS TRUE AND (prior.eligibility_outcome <> 'PendingDecision' OR prior.bonus_day_outcome <> 'PendingDecision'))
                   OR (prior.event_business_date <= e.event_business_date AND prior.eligibility_outcome = 'Ineligible')))
           OR EXISTS (SELECT 1 FROM public.referral_bonus_days prior
              WHERE prior.referred_customer_id_snapshot = e.referred_customer_id_snapshot AND prior.referral_reward_event_id <> e.id) THEN
            RAISE EXCEPTION 'Prior first/no-award evidence requires review, not a new first entitlement'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_first_once';
        END IF;
    END IF;
    RETURN NULL;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_referral_event_source AFTER INSERT OR UPDATE ON public.referral_reward_events
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_referral_event_source();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_referral_bonus_write() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE e public.referral_reward_events%ROWTYPE;
BEGIN
    IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND (to_jsonb(NEW) - 'validity_status') IS DISTINCT FROM (to_jsonb(OLD) - 'validity_status')) THEN
        RAISE EXCEPTION 'Bonus attribution, factual date and original source are immutable' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_bonus_immutable';
    END IF;
    SELECT * INTO e FROM public.referral_reward_events WHERE id = NEW.referral_reward_event_id;
    PERFORM public.lock_referral_context(NEW.beneficiary_customer_id, NEW.referred_customer_id_snapshot, e.participant_id, NEW.relationship_history_id);
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_referral_bonus_write BEFORE INSERT OR UPDATE OR DELETE ON public.referral_bonus_days
FOR EACH ROW EXECUTE FUNCTION public.guard_referral_bonus_write();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_referral_bonus_issuance() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    bonus public.referral_bonus_days%ROWTYPE;
    e public.referral_reward_events%ROWTYPE;
    p public.booking_participants%ROWTYPE;
    b public.customers%ROWTYPE;
    final_date date;
BEGIN
    SELECT * INTO e FROM public.referral_reward_events WHERE id = NEW.referral_reward_event_id;
    PERFORM public.lock_referral_context(NEW.beneficiary_customer_id, NEW.referred_customer_id_snapshot, e.participant_id, NEW.relationship_history_id);
    SELECT * INTO bonus FROM public.referral_bonus_days WHERE id = NEW.id;
    SELECT * INTO e FROM public.referral_reward_events WHERE id = bonus.referral_reward_event_id;
    SELECT * INTO p FROM public.booking_participants WHERE id = e.participant_id;
    SELECT * INTO b FROM public.customers WHERE id = bonus.referred_customer_id_snapshot;
    SELECT max(travel_date) INTO final_date FROM public.travel_day_facts WHERE participant_id = p.id AND validity_status = 'Valid';
    IF ROW(bonus.beneficiary_customer_id,bonus.referred_customer_id_snapshot,bonus.relationship_history_id)
       IS DISTINCT FROM ROW(e.referrer_customer_id_snapshot,e.referred_customer_id_snapshot,e.relationship_history_id)
       OR e.eligibility_outcome <> 'Eligible' OR e.bonus_day_outcome <> 'Awarded' OR e.is_first_qualifying_completion IS NOT TRUE
       OR p.travel_status <> 'Travelled' OR p.completion_confirmed_at IS NULL
       OR b.first_qualifying_state IS DISTINCT FROM 'FirstConfirmed' OR b.first_qualifying_participant_id IS DISTINCT FROM p.id
       OR b.first_qualifying_completed_on IS DISTINCT FROM bonus.effective_date
       OR final_date IS NULL OR bonus.effective_date IS DISTINCT FROM final_date
       OR bonus.effective_date IS DISTINCT FROM p.actual_completed_on OR bonus.effective_date IS DISTINCT FROM e.event_business_date
       OR NOT EXISTS (SELECT 1 FROM public.travel_day_facts f WHERE f.participant_id = p.id AND f.validity_status = 'Valid' AND f.source_type = 'system_trip') THEN
        RAISE EXCEPTION 'Bonus needs matching eligible first event and final actual qualifying travel date'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_bonus_source_date';
    END IF;
    IF EXISTS (SELECT 1 FROM public.referral_bonus_days other WHERE other.referred_customer_id_snapshot = bonus.referred_customer_id_snapshot AND other.id <> bonus.id)
       OR EXISTS (SELECT 1 FROM public.referral_reward_events prior WHERE prior.referred_customer_id_snapshot = bonus.referred_customer_id_snapshot AND prior.id <> e.id
          AND ((prior.is_first_qualifying_completion IS TRUE AND (prior.eligibility_outcome <> 'PendingDecision' OR prior.bonus_day_outcome <> 'PendingDecision'))
               OR (prior.event_business_date <= e.event_business_date AND prior.eligibility_outcome = 'Ineligible'))) THEN
        RAISE EXCEPTION 'A correction or another root cannot create a second first bonus'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_first_once';
    END IF;
    RETURN NULL;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_referral_bonus_issuance AFTER INSERT ON public.referral_bonus_days
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_referral_bonus_issuance();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.stamp_referral_bonus_audit() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF NEW.entity_type IN ('referral_bonus_days','ReferralBonusDay') AND jsonb_typeof(NEW.after_values) = 'object' THEN
        NEW.after_values := NEW.after_values || jsonb_build_object('_schema_xact_id', pg_current_xact_id()::text);
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_audit_referral_transaction BEFORE INSERT ON public.audit_logs
FOR EACH ROW EXECUTE FUNCTION public.stamp_referral_bonus_audit();
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.require_referral_bonus_audit() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF NEW.validity_status IS DISTINCT FROM OLD.validity_status AND NOT EXISTS (
        SELECT 1 FROM public.audit_logs a WHERE a.entity_type IN ('referral_bonus_days','ReferralBonusDay') AND a.entity_id = NEW.id
        AND a.before_values @> jsonb_build_object('validity_status', OLD.validity_status)
        AND a.after_values @> jsonb_build_object('validity_status', NEW.validity_status)
        AND a.after_values ->> '_schema_xact_id' = pg_current_xact_id()::text) THEN
        RAISE EXCEPTION 'Bonus validity correction requires matching audit in the same transaction'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_bonus_audit';
    END IF;
    RETURN NULL;
END;
$guard$;
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER ct_referral_bonus_audit AFTER UPDATE ON public.referral_bonus_days
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.require_referral_bonus_audit();
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER ct_referral_bonus_audit ON public.referral_bonus_days
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_audit_referral_transaction ON public.audit_logs
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER ct_referral_bonus_issuance ON public.referral_bonus_days
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_referral_bonus_write ON public.referral_bonus_days
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER ct_referral_event_source ON public.referral_reward_events
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_referral_event_write ON public.referral_reward_events
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_referral_history_version ON public.referral_relationship_history
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_referral_root_guard ON public.referral_relationships
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.require_referral_bonus_audit()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.stamp_referral_bonus_audit()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.validate_referral_bonus_issuance()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_referral_bonus_write()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.validate_referral_event_source()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_referral_event_write()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.lock_referral_context(uuid, uuid, uuid, uuid)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_referral_history_version()
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_referral_root()
SQL);
    }
};
