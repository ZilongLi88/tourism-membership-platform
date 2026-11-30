<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
-- Setting-key namespace: tourism.schema.setting.<key>. Acquire before business locks.
CREATE OR REPLACE FUNCTION public.guard_sun_setting() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE v numeric;
BEGIN
 PERFORM pg_advisory_xact_lock(hashtextextended('tourism.schema.setting.' || NEW.setting_key, 0));
 IF NEW.setting_key = 'sun_nzd_value' THEN
  BEGIN v := NEW.value::numeric; EXCEPTION WHEN OTHERS THEN RAISE EXCEPTION 'Invalid Sun value' USING ERRCODE='23514'; END;
  IF NEW.value_type <> 'decimal' OR v IS NULL OR v IN ('NaN'::numeric,'Infinity'::numeric,'-Infinity'::numeric) OR v <= 0 OR v >= 1000000 OR v <> round(v,6) THEN
   RAISE EXCEPTION 'Sun value must fit positive finite numeric(12,6) exactly' USING ERRCODE='23514';
  END IF;
 END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER trg_sun_setting BEFORE INSERT ON public.system_settings FOR EACH ROW EXECUTE FUNCTION public.guard_sun_setting();

-- Discover the complete affected booking/customer set, then lock in frozen order.
-- Callers spanning multiple bookings must pre-lock their complete sorted set.
CREATE OR REPLACE FUNCTION public.lock_financial_context(owner_id uuid, booking uuid) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
 PERFORM pg_advisory_xact_lock_shared(hashtextextended('tourism.schema.setting.sun_nzd_value',0));
 PERFORM 1 FROM public.customers c WHERE c.id = owner_id OR c.id IN (SELECT p.customer_id FROM public.booking_participants p WHERE p.booking_id=booking) ORDER BY c.id FOR UPDATE;
 PERFORM 1 FROM public.departures d WHERE d.id IN (SELECT b.departure_id FROM public.bookings b WHERE b.id=booking) ORDER BY d.id FOR UPDATE;
 PERFORM 1 FROM public.bookings b WHERE b.id=booking FOR UPDATE;
 PERFORM 1 FROM public.booking_participants p WHERE p.booking_id=booking ORDER BY p.id FOR UPDATE;
END; $$;
CREATE OR REPLACE FUNCTION public.guard_financial_write() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE d public.sun_transactions; b uuid; owner_id uuid;
BEGIN
 IF TG_TABLE_NAME IN ('payments','sun_transactions','sun_redemption_allocations') AND TG_OP <> 'INSERT' THEN
  RAISE EXCEPTION 'Original financial facts are append-only' USING ERRCODE='23514';
 END IF;
 IF TG_TABLE_NAME='sun_transactions' THEN
  PERFORM public.lock_financial_context(NEW.customer_id,NEW.source_booking_id);
  IF NEW.referral_reward_event_id IS NOT NULL THEN
   PERFORM 1 FROM public.referral_relationships r JOIN public.referral_relationship_history h ON h.relationship_id=r.id JOIN public.referral_reward_events e ON e.relationship_history_id=h.id WHERE e.id=NEW.referral_reward_event_id ORDER BY r.id FOR UPDATE OF r;
  END IF;
  IF NEW.transaction_type='redemption' AND coalesce((SELECT sum(signed_suns::bigint) FROM public.sun_transactions WHERE customer_id=NEW.customer_id),0) + NEW.signed_suns::bigint < 0 THEN
   RAISE EXCEPTION 'Redemption exceeds locked ledger balance' USING ERRCODE='23514';
  END IF;
 ELSIF TG_TABLE_NAME='sun_redemption_allocations' THEN
  SELECT * INTO d FROM public.sun_transactions WHERE id=NEW.redemption_transaction_id;
  PERFORM public.lock_financial_context(d.customer_id,d.source_booking_id);
  PERFORM 1 FROM public.sun_transactions WHERE id=d.id FOR UPDATE;
 ELSIF TG_TABLE_NAME='payments' THEN
  PERFORM public.lock_financial_context(NEW.payer_customer_id,NEW.booking_id);
 ELSE
  IF TG_OP='DELETE' THEN b:=OLD.booking_id; owner_id:=OLD.customer_id; ELSE b:=NEW.booking_id; owner_id:=NEW.customer_id; END IF;
  PERFORM public.lock_financial_context(owner_id,b);
 END IF;
 IF TG_OP='DELETE' THEN RETURN OLD; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER trg_financial_write BEFORE INSERT OR UPDATE OR DELETE ON public.payments FOR EACH ROW EXECUTE FUNCTION public.guard_financial_write();
CREATE TRIGGER trg_financial_write BEFORE INSERT OR UPDATE OR DELETE ON public.sun_transactions FOR EACH ROW EXECUTE FUNCTION public.guard_financial_write();
CREATE TRIGGER trg_financial_write BEFORE INSERT OR UPDATE OR DELETE ON public.sun_redemption_allocations FOR EACH ROW EXECUTE FUNCTION public.guard_financial_write();
CREATE TRIGGER trg_00_financial_write BEFORE INSERT OR UPDATE OR DELETE ON public.booking_participants FOR EACH ROW EXECUTE FUNCTION public.guard_financial_write();

CREATE OR REPLACE FUNCTION public.validate_redemption(debit_id uuid) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE d public.sun_transactions;
BEGIN
 SELECT * INTO d FROM public.sun_transactions WHERE id=debit_id;
 IF NOT FOUND OR d.transaction_type <> 'redemption' THEN RETURN; END IF;
 IF (SELECT coalesce(sum(suns_used::bigint),0) FROM public.sun_redemption_allocations WHERE redemption_transaction_id=d.id) <> abs(d.signed_suns::bigint)
 OR (SELECT coalesce(sum(sun_discount_amount),0) FROM public.sun_redemption_allocations WHERE redemption_transaction_id=d.id) IS DISTINCT FROM d.nzd_amount_snapshot THEN
  RAISE EXCEPTION 'Redemption must reconcile to final allocation totals' USING ERRCODE='23514';
 END IF;
 IF EXISTS (SELECT 1 FROM public.sun_redemption_allocations a JOIN public.booking_participants p ON p.id=a.participant_id WHERE a.redemption_transaction_id=d.id AND (p.booking_id IS DISTINCT FROM d.source_booking_id OR a.sun_value_snapshot IS DISTINCT FROM d.sun_value_snapshot OR a.setting_version_id IS DISTINCT FROM d.setting_version_id OR (d.source_participant_id IS NOT NULL AND d.source_participant_id<>p.id))) THEN
  RAISE EXCEPTION 'Allocation must retain debit booking, participant and value' USING ERRCODE='23514';
 END IF;
END; $$;
CREATE OR REPLACE FUNCTION public.validate_participant_allocations(participant uuid) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE p public.booking_participants; suns numeric; discount numeric;
BEGIN
 SELECT * INTO p FROM public.booking_participants WHERE id=participant;
 IF NOT FOUND THEN RETURN; END IF;
 SELECT coalesce(sum(suns_used::bigint),0),coalesce(sum(sun_discount_amount),0) INTO suns,discount FROM public.sun_redemption_allocations WHERE participant_id=p.id;
 IF p.suns_used_total IS DISTINCT FROM suns OR p.sun_discount_amount_total IS DISTINCT FROM discount OR discount>p.tour_fee_amount THEN
  RAISE EXCEPTION 'Participant original allocation totals or Tour Fee cap mismatch' USING ERRCODE='23514';
 END IF;
 IF EXISTS (SELECT 1 FROM public.sun_redemption_allocations a JOIN public.sun_transactions d ON d.id=a.redemption_transaction_id WHERE a.participant_id=p.id AND (d.transaction_type<>'redemption' OR d.source_booking_id IS DISTINCT FROM p.booking_id)) THEN
  RAISE EXCEPTION 'Allocation source must be same-booking redemption' USING ERRCODE='23514';
 END IF;
END; $$;
CREATE OR REPLACE FUNCTION public.check_financial_allocations() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE s public.system_settings; d public.sun_transactions; a public.sun_redemption_allocations;
BEGIN
 IF TG_TABLE_NAME='sun_transactions' THEN
  IF TG_OP='INSERT' AND NEW.transaction_type='redemption' THEN
   SELECT * INTO s FROM public.system_settings WHERE setting_key='sun_nzd_value' AND effective_from<=NEW.posted_at ORDER BY effective_from DESC LIMIT 1;
   IF s.id IS DISTINCT FROM NEW.setting_version_id OR s.value::numeric IS DISTINCT FROM NEW.sun_value_snapshot THEN RAISE EXCEPTION 'Redemption must use effective saved setting' USING ERRCODE='23514'; END IF;
  END IF;
  PERFORM public.validate_redemption(NEW.id);
 ELSIF TG_TABLE_NAME='sun_redemption_allocations' THEN
  SELECT * INTO d FROM public.sun_transactions WHERE id=NEW.redemption_transaction_id;
  IF d.transaction_type IS DISTINCT FROM 'redemption' THEN RAISE EXCEPTION 'Allocation requires redemption' USING ERRCODE='23514'; END IF;
  PERFORM public.validate_redemption(NEW.redemption_transaction_id);
  PERFORM public.validate_participant_allocations(NEW.participant_id);
 ELSE
  IF TG_OP <> 'INSERT' THEN PERFORM public.validate_participant_allocations(OLD.id); END IF;
  IF TG_OP <> 'DELETE' THEN
   PERFORM public.validate_participant_allocations(NEW.id);
   FOR a IN SELECT * FROM public.sun_redemption_allocations WHERE participant_id=NEW.id LOOP PERFORM public.validate_redemption(a.redemption_transaction_id); END LOOP;
  END IF;
 END IF;
 RETURN NULL;
END; $$;
CREATE CONSTRAINT TRIGGER ct_redemption_allocations AFTER INSERT OR UPDATE OR DELETE ON public.sun_transactions DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_financial_allocations();
CREATE CONSTRAINT TRIGGER ct_redemption_allocations AFTER INSERT OR UPDATE OR DELETE ON public.sun_redemption_allocations DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_financial_allocations();
CREATE CONSTRAINT TRIGGER ct_participant_allocations AFTER INSERT OR UPDATE OR DELETE ON public.booking_participants DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_financial_allocations();

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
DROP TRIGGER trg_sun_setting ON public.system_settings;
DROP TRIGGER trg_financial_write ON public.payments;
DROP TRIGGER trg_financial_write ON public.sun_transactions;
DROP TRIGGER trg_financial_write ON public.sun_redemption_allocations;
DROP TRIGGER trg_00_financial_write ON public.booking_participants;
DROP TRIGGER ct_redemption_allocations ON public.sun_transactions;
DROP TRIGGER ct_redemption_allocations ON public.sun_redemption_allocations;
DROP TRIGGER ct_participant_allocations ON public.booking_participants;
DROP FUNCTION public.check_financial_allocations();
DROP FUNCTION public.validate_participant_allocations(uuid);
DROP FUNCTION public.validate_redemption(uuid);
DROP FUNCTION public.guard_financial_write();
DROP FUNCTION public.lock_financial_context(uuid, uuid);
DROP FUNCTION public.guard_sun_setting();
SQL);
    }
};
