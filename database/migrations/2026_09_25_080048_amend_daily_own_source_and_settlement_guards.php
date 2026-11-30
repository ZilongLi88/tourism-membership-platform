<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
CREATE SCHEMA IF NOT EXISTS daily_membership;
REVOKE ALL ON SCHEMA daily_membership FROM PUBLIC;
CREATE OR REPLACE FUNCTION daily_membership.manual_vip_withdrawal_date(grant_id uuid) RETURNS date LANGUAGE plpgsql STABLE SECURITY INVOKER SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE g public.manual_vip_grants; chosen date; matches integer;
BEGIN
 SELECT * INTO g FROM public.manual_vip_grants WHERE id=grant_id;
 IF NOT FOUND OR g.revoked_at IS NULL THEN RETURN NULL; END IF;
 SELECT count(*),min(coalesce((a.after_values->>'effective_business_date')::date,(g.revoked_at AT TIME ZONE 'Pacific/Auckland')::date+1)) INTO matches,chosen FROM public.audit_logs a
 WHERE a.entity_type='ManualVipGrant' AND a.entity_id=g.id AND a.action='manual-vip.withdrawal'
 AND a.actor_kind='Operator' AND a.performed_by=g.revoked_by
 AND (a.after_values->>'revoked_at')::timestamptz=g.revoked_at

 AND coalesce(btrim(a.after_values->>'authorization_reference'),'')<>'';
 IF matches<>1 OR chosen IS NULL OR NOT isfinite(chosen) THEN RAISE EXCEPTION 'Ambiguous withdrawal date evidence' USING ERRCODE='23514'; END IF;
 RETURN chosen;
END; $$;
CREATE OR REPLACE FUNCTION daily_membership.manual_vip_covers_date(grant_id uuid, day date) RETURNS boolean LANGUAGE plpgsql STABLE SECURITY INVOKER SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE g public.manual_vip_grants; withdrawn date;
BEGIN
 SELECT * INTO g FROM public.manual_vip_grants WHERE id=grant_id;
 IF NOT FOUND OR day IS NULL THEN RETURN false; END IF;
 withdrawn:=daily_membership.manual_vip_withdrawal_date(grant_id);
 RETURN day>=greatest((g.effective_from AT TIME ZONE 'Pacific/Auckland')::date,(g.granted_at AT TIME ZONE 'Pacific/Auckland')::date+1)
 AND day<(g.expires_at AT TIME ZONE 'Pacific/Auckland')::date AND (withdrawn IS NULL OR day<withdrawn);
END; $$;

ALTER TABLE public.booking_participants DROP CONSTRAINT ck_booking_participants_eligible_evidence;
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_eligible_evidence CHECK (own_eligibility_outcome IS DISTINCT FROM 'Eligible' OR (own_qualifying_travel_days IS NOT NULL AND own_calculated_suns IS NOT NULL AND own_reward_rule_version IS NOT NULL AND ((own_reward_rule_version='own-daily-v1' AND own_reward_rate IS NULL) OR (own_reward_rule_version<>'own-daily-v1' AND own_reward_rate IS NOT NULL AND membership_snapshot_at IS NOT NULL))));
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_participants_daily_rate CHECK (own_reward_rule_version IS DISTINCT FROM 'own-daily-v1' OR own_reward_rate IS NULL);
DROP INDEX public.ux_sun_own_once;
CREATE UNIQUE INDEX ux_sun_own_legacy_once ON public.sun_transactions(source_participant_id) WHERE transaction_type='own_travel_reward' AND source_travel_day_fact_id IS NULL;
CREATE OR REPLACE FUNCTION public.validate_membership_grant_snapshot() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    grant_id uuid;
    decision_at timestamptz;
    decision_date date;
    grant_row public.manual_vip_grants%ROWTYPE;
BEGIN
    PERFORM id FROM public.customers WHERE id = NEW.customer_id FOR UPDATE;
    IF TG_TABLE_NAME = 'membership_history' THEN
        IF TG_WHEN = 'AFTER' THEN
            SELECT * INTO NEW FROM public.membership_history WHERE id = NEW.id;
        END IF;
        grant_id := NEW.manual_grant_id;
        decision_at := NEW.evaluated_at;
        decision_date := NEW.evaluated_on;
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
           ((TG_TABLE_NAME='membership_history' AND NOT daily_membership.manual_vip_covers_date(grant_id,decision_date)) OR
            (TG_TABLE_NAME<>'membership_history' AND (decision_at IS NULL OR NOT isfinite(decision_at) OR grant_row.granted_at > decision_at
            OR grant_row.effective_from > decision_at OR grant_row.expires_at <= decision_at
            OR (grant_row.revoked_at IS NOT NULL AND grant_row.revoked_at <= decision_at)))) THEN
            RAISE EXCEPTION 'Grant must be authorized, effective and unrevoked at snapshot capture'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_membership_grant_capture';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE OR REPLACE FUNCTION public.validate_ledger_source() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE p public.booking_participants; e public.referral_reward_events; original public.sun_transactions; f public.travel_day_facts; h public.membership_history;
BEGIN
 IF NEW.source_participant_id IS NOT NULL THEN
  SELECT * INTO p FROM public.booking_participants WHERE id=NEW.source_participant_id;
  IF NEW.source_booking_id IS NOT NULL AND p.booking_id IS DISTINCT FROM NEW.source_booking_id THEN RAISE EXCEPTION 'Ledger participant and booking disagree' USING ERRCODE='23514'; END IF;
 END IF;
 IF NEW.transaction_type='own_travel_reward' THEN
  SELECT * INTO f FROM public.travel_day_facts WHERE id=NEW.source_travel_day_fact_id;
  SELECT * INTO h FROM public.membership_history WHERE id=NEW.membership_history_id;
  IF f.id IS NULL OR h.id IS NULL OR p.id IS NULL OR p.travel_status IS DISTINCT FROM 'Travelled' OR p.completion_confirmed_at IS NULL OR p.completion_source_key IS NULL
   OR p.customer_id IS DISTINCT FROM NEW.customer_id OR p.own_eligibility_outcome IS DISTINCT FROM 'Eligible' OR p.own_reward_rule_version IS DISTINCT FROM 'own-daily-v1'
   OR f.customer_id IS DISTINCT FROM NEW.customer_id OR f.participant_id IS DISTINCT FROM p.id OR f.source_type IS DISTINCT FROM 'system_trip' OR f.validity_status IS DISTINCT FROM 'Valid'
   OR f.travel_date IS DISTINCT FROM NEW.business_date OR f.travel_date>p.actual_completed_on
   OR h.customer_id IS DISTINCT FROM NEW.customer_id OR h.change_type IS DISTINCT FROM 'daily_evaluation' OR h.evaluated_on IS DISTINCT FROM NEW.business_date
   OR h.source_reference IS DISTINCT FROM ('own-day:'||f.id::text) OR h.new_member_status IS DISTINCT FROM 'Active'
   OR h.new_level IS DISTINCT FROM NEW.membership_level_snapshot OR h.rule_version IS DISTINCT FROM NEW.reward_rule_version THEN
   RAISE EXCEPTION 'Daily Own requires exact canonical fact and dated decision evidence' USING ERRCODE='23514';
  END IF;
 ELSIF NEW.transaction_type='referral_travel_reward' THEN
  SELECT * INTO e FROM public.referral_reward_events WHERE id=NEW.referral_reward_event_id;
  IF e.eligibility_outcome IS DISTINCT FROM 'Eligible' OR e.participant_id IS DISTINCT FROM p.id OR e.referrer_customer_id_snapshot IS DISTINCT FROM NEW.customer_id OR e.referred_customer_id_snapshot IS DISTINCT FROM p.customer_id OR e.membership_level_snapshot IS DISTINCT FROM NEW.membership_level_snapshot OR e.reward_rate IS DISTINCT FROM NEW.reward_rate OR e.reward_rule_version IS DISTINCT FROM NEW.reward_rule_version OR e.calculated_suns IS DISTINCT FROM NEW.signed_suns OR e.event_business_date IS DISTINCT FROM NEW.business_date THEN RAISE EXCEPTION 'Referral ledger must match saved beneficiary, event, amount and factual date' USING ERRCODE='23514'; END IF;
 ELSIF NEW.transaction_type='manual_adjustment' THEN
  IF NEW.correction_of_transaction_id IS NOT NULL THEN
   SELECT * INTO original FROM public.sun_transactions WHERE id=NEW.correction_of_transaction_id;
   IF original.customer_id IS DISTINCT FROM NEW.customer_id OR (NEW.source_booking_id IS NOT NULL AND NEW.source_booking_id IS DISTINCT FROM original.source_booking_id) OR (NEW.source_participant_id IS NOT NULL AND NEW.source_participant_id IS DISTINCT FROM original.source_participant_id) THEN RAISE EXCEPTION 'Correction must retain original owner and optional source context' USING ERRCODE='23514'; END IF;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.audit_logs a WHERE a.entity_type IN ('SunTransaction','sun_transactions') AND a.entity_id=NEW.id AND a.operation_key=NEW.operation_key AND a.actor_kind='Operator' AND a.performed_by=NEW.performed_by AND a.reason=NEW.reason AND a.after_values @> jsonb_build_object('customer_id',NEW.customer_id,'signed_suns',NEW.signed_suns,'correction_of_transaction_id',NEW.correction_of_transaction_id,'_schema_xact_id',pg_current_xact_id()::text)) THEN RAISE EXCEPTION 'Manual adjustment requires matching same-transaction immutable audit' USING ERRCODE='23514'; END IF;
 END IF;
 RETURN NULL;
END; $$;
CREATE OR REPLACE FUNCTION public.validate_participant_outputs(participant uuid) RETURNS void LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE p public.booking_participants; awards bigint; quantity bigint; legacy bigint;
BEGIN
 SELECT * INTO p FROM public.booking_participants WHERE id=participant;
 IF NOT FOUND THEN RETURN; END IF;
 SELECT count(*),coalesce(sum(signed_suns::bigint),0),count(*) FILTER(WHERE source_travel_day_fact_id IS NULL) INTO awards,quantity,legacy
 FROM public.sun_transactions WHERE source_participant_id=p.id AND transaction_type='own_travel_reward';
 IF p.own_eligibility_outcome IS DISTINCT FROM 'Eligible' AND awards<>0 THEN RAISE EXCEPTION 'Unresolved/ineligible Own cannot have outputs' USING ERRCODE='23514'; END IF;
 IF p.own_reward_rule_version='own-daily-v1' THEN
  IF legacy<>0 OR (awards>0 AND p.own_settled_at IS NULL) OR (p.own_settled_at IS NOT NULL AND p.own_eligibility_outcome='Eligible' AND (awards IS DISTINCT FROM p.own_qualifying_travel_days::bigint OR quantity IS DISTINCT FROM p.own_calculated_suns::bigint)) THEN
   RAISE EXCEPTION 'Daily Own settlement requires the complete immutable aggregate' USING ERRCODE='23514'; END IF;
 ELSE
  IF awards<>legacy OR (p.own_settled_at IS NOT NULL AND p.own_eligibility_outcome='Eligible' AND awards<>1) THEN RAISE EXCEPTION 'Legacy Own requires its original single output' USING ERRCODE='23514'; END IF;
 END IF;
 IF p.settlement_status='Succeeded' AND EXISTS (SELECT 1 FROM public.referral_reward_events e WHERE e.participant_id=p.id AND (e.processing_status<>'Succeeded' OR e.settled_at IS NULL)) THEN RAISE EXCEPTION 'Participant success requires settled referral outcomes' USING ERRCODE='23514'; END IF;
END; $$;
CREATE OR REPLACE FUNCTION daily_membership.guard_daily_own_insert() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE p public.booking_participants;
BEGIN
 IF NEW.transaction_type<>'own_travel_reward' THEN RETURN NEW; END IF;
 SELECT * INTO p FROM public.booking_participants WHERE id=NEW.source_participant_id;
 IF NEW.source_travel_day_fact_id IS NULL OR NEW.membership_history_id IS NULL OR p.own_reward_rule_version IS DISTINCT FROM 'own-daily-v1' OR p.own_settled_at IS NOT NULL
 OR EXISTS(SELECT 1 FROM public.sun_transactions WHERE source_participant_id=p.id AND transaction_type='own_travel_reward' AND source_travel_day_fact_id IS NULL) THEN
  RAISE EXCEPTION 'New Own requires an open daily source, never legacy reissuance' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER trg_z_daily_own_insert BEFORE INSERT ON public.sun_transactions FOR EACH ROW EXECUTE FUNCTION daily_membership.guard_daily_own_insert();
CREATE OR REPLACE FUNCTION daily_membership.validate_daily_own_completion() RETURNS trigger LANGUAGE plpgsql SECURITY INVOKER SET search_path=pg_catalog,public,pg_temp AS $$
DECLARE p public.booking_participants;
BEGIN
 IF NEW.own_reward_rule_version IS DISTINCT FROM 'own-daily-v1' OR NEW.own_settled_at IS NULL THEN RETURN NULL; END IF;
 IF TG_OP='UPDATE' AND OLD.own_settled_at IS NOT NULL THEN RETURN NULL; END IF;
 SELECT * INTO p FROM public.booking_participants WHERE id=NEW.id;
 IF p.own_eligibility_outcome='Eligible' AND (
  NOT EXISTS(SELECT 1 FROM public.travel_day_facts WHERE participant_id=p.id AND source_type='system_trip' AND validity_status='Valid') OR
  EXISTS(SELECT id FROM public.travel_day_facts WHERE participant_id=p.id AND source_type='system_trip' AND validity_status='Valid'
         EXCEPT SELECT source_travel_day_fact_id FROM public.sun_transactions WHERE source_participant_id=p.id AND transaction_type='own_travel_reward') OR
  EXISTS(SELECT source_travel_day_fact_id FROM public.sun_transactions WHERE source_participant_id=p.id AND transaction_type='own_travel_reward'
         EXCEPT SELECT id FROM public.travel_day_facts WHERE participant_id=p.id AND source_type='system_trip' AND validity_status='Valid')) THEN
  RAISE EXCEPTION 'Original daily settlement must cover the exact factual source set' USING ERRCODE='23514'; END IF;
 PERFORM public.validate_participant_outputs(p.id);
 RETURN NULL;
END; $$;
CREATE CONSTRAINT TRIGGER ct_daily_own_completion AFTER INSERT OR UPDATE ON public.booking_participants DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION daily_membership.validate_daily_own_completion();

SQL);
    }

    public function down(): void
    {
        if (DB::connection('pgsql')->table('membership_history')->where('change_type', 'daily_evaluation')->exists()
            || DB::connection('pgsql')->table('booking_participants')->where('own_reward_rule_version', 'own-daily-v1')->exists()
            || DB::connection('pgsql')->table('sun_transactions')->whereNotNull('source_travel_day_fact_id')->exists()) {
            throw new RuntimeException('Refusing populated daily reward rollback; use a forward correction.');
        }
        DB::connection('pgsql')->unprepared(<<<'SQL'
DROP TRIGGER ct_daily_own_completion ON public.booking_participants;
DROP TRIGGER trg_z_daily_own_insert ON public.sun_transactions;
DROP FUNCTION daily_membership.validate_daily_own_completion();
DROP FUNCTION daily_membership.guard_daily_own_insert();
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
CREATE OR REPLACE FUNCTION public.validate_ledger_source() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE p public.booking_participants; e public.referral_reward_events; original public.sun_transactions;
BEGIN
 IF NEW.source_participant_id IS NOT NULL THEN
  SELECT * INTO p FROM public.booking_participants WHERE id=NEW.source_participant_id;
  IF NEW.source_booking_id IS NOT NULL AND p.booking_id IS DISTINCT FROM NEW.source_booking_id THEN RAISE EXCEPTION 'Ledger participant and booking disagree' USING ERRCODE='23514'; END IF;
 END IF;
 IF NEW.transaction_type='own_travel_reward' THEN
  IF p.travel_status IS DISTINCT FROM 'Travelled' OR p.completion_confirmed_at IS NULL OR p.completion_source_key IS NULL OR p.customer_id IS DISTINCT FROM NEW.customer_id OR p.own_eligibility_outcome IS DISTINCT FROM 'Eligible' OR p.membership_level_snapshot IS DISTINCT FROM NEW.membership_level_snapshot OR p.own_reward_rate IS DISTINCT FROM NEW.reward_rate OR p.own_reward_rule_version IS DISTINCT FROM NEW.reward_rule_version OR p.own_calculated_suns IS DISTINCT FROM NEW.signed_suns OR p.actual_completed_on IS DISTINCT FROM NEW.business_date THEN RAISE EXCEPTION 'Own ledger must match decided original completion snapshot' USING ERRCODE='23514'; END IF;
  IF NOT EXISTS (SELECT 1 FROM public.travel_day_facts WHERE participant_id=p.id AND customer_id=p.customer_id AND source_type='system_trip' AND validity_status='Valid') OR NEW.business_date IS DISTINCT FROM (SELECT max(travel_date) FROM public.travel_day_facts WHERE participant_id=p.id AND validity_status='Valid') THEN RAISE EXCEPTION 'Own award requires live factual travel, never historical import backfill' USING ERRCODE='23514'; END IF;
 ELSIF NEW.transaction_type='referral_travel_reward' THEN
  SELECT * INTO e FROM public.referral_reward_events WHERE id=NEW.referral_reward_event_id;
  IF e.eligibility_outcome IS DISTINCT FROM 'Eligible' OR e.participant_id IS DISTINCT FROM p.id OR e.referrer_customer_id_snapshot IS DISTINCT FROM NEW.customer_id OR e.referred_customer_id_snapshot IS DISTINCT FROM p.customer_id OR e.membership_level_snapshot IS DISTINCT FROM NEW.membership_level_snapshot OR e.reward_rate IS DISTINCT FROM NEW.reward_rate OR e.reward_rule_version IS DISTINCT FROM NEW.reward_rule_version OR e.calculated_suns IS DISTINCT FROM NEW.signed_suns OR e.event_business_date IS DISTINCT FROM NEW.business_date THEN RAISE EXCEPTION 'Referral ledger must match saved beneficiary, event, amount and factual date' USING ERRCODE='23514'; END IF;
 ELSIF NEW.transaction_type='manual_adjustment' THEN
  IF NEW.correction_of_transaction_id IS NOT NULL THEN
   SELECT * INTO original FROM public.sun_transactions WHERE id=NEW.correction_of_transaction_id;
   IF original.customer_id IS DISTINCT FROM NEW.customer_id OR (NEW.source_booking_id IS NOT NULL AND NEW.source_booking_id IS DISTINCT FROM original.source_booking_id) OR (NEW.source_participant_id IS NOT NULL AND NEW.source_participant_id IS DISTINCT FROM original.source_participant_id) THEN RAISE EXCEPTION 'Correction must retain original owner and optional source context' USING ERRCODE='23514'; END IF;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.audit_logs a WHERE a.entity_type IN ('SunTransaction','sun_transactions') AND a.entity_id=NEW.id AND a.operation_key=NEW.operation_key AND a.actor_kind='Operator' AND a.performed_by=NEW.performed_by AND a.reason=NEW.reason AND a.after_values @> jsonb_build_object('customer_id',NEW.customer_id,'signed_suns',NEW.signed_suns,'correction_of_transaction_id',NEW.correction_of_transaction_id,'_schema_xact_id',pg_current_xact_id()::text)) THEN RAISE EXCEPTION 'Manual adjustment requires matching same-transaction immutable audit' USING ERRCODE='23514'; END IF;
 END IF;
 RETURN NULL;
END; $$;
CREATE OR REPLACE FUNCTION public.validate_participant_outputs(participant uuid) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE p public.booking_participants; awards bigint;
BEGIN
 SELECT * INTO p FROM public.booking_participants WHERE id=participant;
 IF NOT FOUND THEN RETURN; END IF;
 SELECT count(*) INTO awards FROM public.sun_transactions WHERE source_participant_id=p.id AND transaction_type='own_travel_reward';
 IF p.own_eligibility_outcome IS DISTINCT FROM 'Eligible' AND awards<>0 THEN RAISE EXCEPTION 'Unresolved/ineligible Own decision cannot have a posting' USING ERRCODE='23514'; END IF;
 IF p.own_settled_at IS NOT NULL AND p.own_eligibility_outcome='Eligible' AND awards<>1 THEN RAISE EXCEPTION 'Settled eligible Own result requires ledger output' USING ERRCODE='23514'; END IF;
 IF p.settlement_status='Succeeded' AND EXISTS (SELECT 1 FROM public.referral_reward_events e WHERE e.participant_id=p.id AND (e.processing_status<>'Succeeded' OR e.settled_at IS NULL)) THEN RAISE EXCEPTION 'Participant success requires all recorded referral outcomes settled' USING ERRCODE='23514'; END IF;
END; $$;
DROP FUNCTION daily_membership.manual_vip_covers_date(uuid,date);
DROP FUNCTION daily_membership.manual_vip_withdrawal_date(uuid);
DROP SCHEMA daily_membership;
DROP INDEX public.ux_sun_own_legacy_once;
CREATE UNIQUE INDEX ux_sun_own_once ON public.sun_transactions(source_participant_id) WHERE transaction_type='own_travel_reward';
ALTER TABLE public.booking_participants DROP CONSTRAINT ck_participants_daily_rate;
ALTER TABLE public.booking_participants DROP CONSTRAINT ck_booking_participants_eligible_evidence;
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_eligible_evidence CHECK (own_eligibility_outcome IS DISTINCT FROM 'Eligible' OR (own_reward_rate IS NOT NULL AND own_qualifying_travel_days IS NOT NULL AND own_calculated_suns IS NOT NULL AND membership_snapshot_at IS NOT NULL AND own_reward_rule_version IS NOT NULL));
SQL);
    }
};
