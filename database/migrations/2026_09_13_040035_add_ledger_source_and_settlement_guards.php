<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
-- The transaction marker is written by PostgreSQL, not trusted from audit JSON.
CREATE OR REPLACE FUNCTION public.stamp_financial_audit() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
 IF NEW.entity_type IN ('SunTransaction','sun_transactions') THEN
  NEW.after_values := coalesce(NEW.after_values,'{}'::jsonb) || jsonb_build_object('_schema_xact_id',pg_current_xact_id()::text);
 END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER trg_financial_audit BEFORE INSERT ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION public.stamp_financial_audit();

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
CREATE CONSTRAINT TRIGGER ct_ledger_source AFTER INSERT ON public.sun_transactions DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_ledger_source();

CREATE OR REPLACE FUNCTION public.validate_referral_outputs(event_id uuid) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE e public.referral_reward_events; awards bigint; bonuses bigint;
BEGIN
 SELECT * INTO e FROM public.referral_reward_events WHERE id=event_id;
 IF NOT FOUND THEN RETURN; END IF;
 SELECT count(*) INTO awards FROM public.sun_transactions WHERE referral_reward_event_id=e.id;
 SELECT count(*) INTO bonuses FROM public.referral_bonus_days WHERE referral_reward_event_id=e.id;
 IF (e.eligibility_outcome<>'Eligible' AND awards<>0) OR (e.bonus_day_outcome<>'Awarded' AND bonuses<>0) THEN RAISE EXCEPTION 'Unresolved/ineligible referral cannot have award outputs' USING ERRCODE='23514'; END IF;
 IF e.processing_status='Succeeded' OR e.settled_at IS NOT NULL THEN
  IF e.eligibility_outcome='PendingDecision' OR e.bonus_day_outcome='PendingDecision' OR (e.eligibility_outcome='Eligible' AND awards<>1) OR (e.bonus_day_outcome='Awarded' AND bonuses<>1) THEN RAISE EXCEPTION 'Settled referral requires all decided ledger and bonus outputs' USING ERRCODE='23514'; END IF;
 END IF;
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
CREATE OR REPLACE FUNCTION public.check_settlement_outputs() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
 IF TG_TABLE_NAME='sun_transactions' THEN
  PERFORM public.validate_participant_outputs(NEW.source_participant_id);
  PERFORM public.validate_referral_outputs(NEW.referral_reward_event_id);
 ELSIF TG_TABLE_NAME='booking_participants' THEN
  PERFORM public.validate_participant_outputs(NEW.id);
 ELSIF TG_TABLE_NAME='referral_reward_events' THEN
  PERFORM public.validate_referral_outputs(NEW.id);
  PERFORM public.validate_participant_outputs(NEW.participant_id);
 ELSE
  PERFORM public.validate_referral_outputs(NEW.referral_reward_event_id);
 END IF;
 RETURN NULL;
END; $$;
CREATE CONSTRAINT TRIGGER ct_financial_outputs AFTER INSERT OR UPDATE ON public.booking_participants DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_settlement_outputs();
CREATE CONSTRAINT TRIGGER ct_financial_outputs AFTER INSERT OR UPDATE ON public.referral_reward_events DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_settlement_outputs();
CREATE CONSTRAINT TRIGGER ct_financial_outputs AFTER INSERT OR UPDATE ON public.referral_bonus_days DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_settlement_outputs();
CREATE CONSTRAINT TRIGGER ct_financial_outputs AFTER INSERT ON public.sun_transactions DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_settlement_outputs();

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
DROP TRIGGER trg_financial_audit ON public.audit_logs;
DROP TRIGGER ct_ledger_source ON public.sun_transactions;
DROP TRIGGER ct_financial_outputs ON public.booking_participants;
DROP TRIGGER ct_financial_outputs ON public.referral_reward_events;
DROP TRIGGER ct_financial_outputs ON public.referral_bonus_days;
DROP TRIGGER ct_financial_outputs ON public.sun_transactions;
DROP FUNCTION public.check_settlement_outputs();
DROP FUNCTION public.validate_participant_outputs(uuid);
DROP FUNCTION public.validate_referral_outputs(uuid);
DROP FUNCTION public.validate_ledger_source();
DROP FUNCTION public.stamp_financial_audit();
SQL);
    }
};
