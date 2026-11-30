<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_refund_return_write() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE a public.sun_redemption_allocations; d public.sun_transactions;
BEGIN
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Financial decisions cannot be deleted' USING ERRCODE='23514'; END IF;
 IF TG_OP='UPDATE' THEN
  IF (to_jsonb(NEW)-ARRAY['status','executed_at','failure_information','actual_cash_refund_amount','execution_reference']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','executed_at','failure_information','actual_cash_refund_amount','execution_reference']) THEN RAISE EXCEPTION 'Original refund/return decision is immutable' USING ERRCODE='23514'; END IF;
  IF OLD.executed_at IS NOT NULL AND NEW.executed_at IS DISTINCT FROM OLD.executed_at THEN RAISE EXCEPTION 'Execution instant is immutable' USING ERRCODE='23514'; END IF;
  IF OLD.status='Succeeded' AND NEW.status<>OLD.status THEN RAISE EXCEPTION 'Successful result is immutable' USING ERRCODE='23514'; END IF;
  IF TG_TABLE_NAME='refunds' THEN
   IF (OLD.actual_cash_refund_amount IS NOT NULL AND NEW.actual_cash_refund_amount IS DISTINCT FROM OLD.actual_cash_refund_amount) OR (OLD.execution_reference IS NOT NULL AND NEW.execution_reference IS DISTINCT FROM OLD.execution_reference) THEN RAISE EXCEPTION 'Actual cash evidence is immutable' USING ERRCODE='23514'; END IF;
  END IF;
 END IF;
 IF TG_TABLE_NAME='refunds' THEN
  PERFORM public.lock_financial_context(NULL,NEW.booking_id);
  PERFORM 1 FROM public.payments WHERE id=NEW.payment_id FOR UPDATE;
 ELSE
  SELECT * INTO a FROM public.sun_redemption_allocations WHERE id=NEW.original_allocation_id;
  SELECT * INTO d FROM public.sun_transactions WHERE id=a.redemption_transaction_id;
  PERFORM public.lock_financial_context(d.customer_id,d.source_booking_id);
  -- Payment precedes original debit/allocation when the independent cash decision is linked.
  PERFORM 1 FROM public.payments WHERE id IN (SELECT payment_id FROM public.refunds WHERE id=NEW.refund_id) ORDER BY id FOR UPDATE;
  PERFORM 1 FROM public.sun_transactions WHERE id=d.id FOR UPDATE;
  PERFORM 1 FROM public.sun_redemption_allocations WHERE id=a.id FOR UPDATE;
 END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER trg_refund_return_write BEFORE INSERT OR UPDATE OR DELETE ON public.refunds FOR EACH ROW EXECUTE FUNCTION public.guard_refund_return_write();
CREATE TRIGGER trg_refund_return_write BEFORE INSERT OR UPDATE OR DELETE ON public.sun_returns FOR EACH ROW EXECUTE FUNCTION public.guard_refund_return_write();

CREATE OR REPLACE FUNCTION public.validate_cash_refunds() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE paid numeric; consumed numeric; r public.refunds;
BEGIN
 SELECT * INTO r FROM public.refunds WHERE id=NEW.id;
 SELECT amount_received INTO paid FROM public.payments WHERE id=r.payment_id;
 -- Executed money plus still-authorized remainder; never count the same money twice.
 SELECT coalesce(sum(coalesce(actual_cash_refund_amount,0) + CASE WHEN status='Succeeded' THEN 0 ELSE greatest(confirmed_cash_refund_amount-coalesce(actual_cash_refund_amount,0),0) END),0) INTO consumed FROM public.refunds WHERE payment_id=r.payment_id;
 IF consumed>paid THEN RAISE EXCEPTION 'Cash refunds and unresolved reservations exceed original receipt' USING ERRCODE='23514'; END IF;
 IF r.actual_cash_refund_amount IS NOT NULL AND r.actual_cash_refund_amount<>r.confirmed_cash_refund_amount AND r.status<>'NeedsReview' THEN RAISE EXCEPTION 'Actual cash mismatch must be retained for reconciliation as NeedsReview' USING ERRCODE='23514'; END IF;
 RETURN NULL;
END; $$;
CREATE CONSTRAINT TRIGGER ct_cash_refunds AFTER INSERT OR UPDATE ON public.refunds DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_cash_refunds();

CREATE OR REPLACE FUNCTION public.validate_sun_return(return_id uuid) RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE r public.sun_returns; a public.sun_redemption_allocations; d public.sun_transactions; l public.sun_transactions; p public.booking_participants;
BEGIN
 SELECT * INTO r FROM public.sun_returns WHERE id=return_id;
 IF NOT FOUND THEN RETURN; END IF;
 SELECT * INTO a FROM public.sun_redemption_allocations WHERE id=r.original_allocation_id;
 SELECT * INTO d FROM public.sun_transactions WHERE id=a.redemption_transaction_id;
 SELECT * INTO p FROM public.booking_participants WHERE id=a.participant_id;
 IF (SELECT sum(return_suns::bigint) FROM public.sun_returns WHERE original_allocation_id=a.id)>a.suns_used THEN RAISE EXCEPTION 'Successful and unresolved Sun returns exceed original allocation' USING ERRCODE='23514'; END IF;
 IF r.refund_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.refunds f WHERE f.id=r.refund_id AND f.participant_id=p.id AND f.booking_id=p.booking_id) THEN RAISE EXCEPTION 'Optional cash refund must match return participant and booking' USING ERRCODE='23514'; END IF;
 SELECT * INTO l FROM public.sun_transactions WHERE sun_return_id=r.id;
 IF r.status='Succeeded' THEN
  IF l.id IS NULL OR l.transaction_type<>'redemption_refund' OR l.signed_suns<>r.return_suns OR l.customer_id<>d.customer_id OR l.original_redemption_id IS DISTINCT FROM d.id OR l.source_booking_id IS DISTINCT FROM p.booking_id OR l.source_participant_id IS DISTINCT FROM p.id OR l.sun_value_snapshot IS DISTINCT FROM a.sun_value_snapshot OR l.setting_version_id IS DISTINCT FROM a.setting_version_id OR (l.nzd_amount_snapshot IS NOT NULL AND l.nzd_amount_snapshot<>round(r.return_suns::numeric*a.sun_value_snapshot,2)) THEN RAISE EXCEPTION 'Successful Sun return requires exact original-value ledger pair' USING ERRCODE='23514'; END IF;
 ELSIF l.id IS NOT NULL THEN RAISE EXCEPTION 'Return ledger posting requires successful return evidence' USING ERRCODE='23514'; END IF;
END; $$;
CREATE OR REPLACE FUNCTION public.check_sun_returns() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
DECLARE a public.sun_redemption_allocations; p public.booking_participants; r public.sun_returns; audit public.audit_logs;
BEGIN
 IF TG_TABLE_NAME='sun_transactions' THEN
  IF NEW.sun_return_id IS NOT NULL THEN PERFORM public.validate_sun_return(NEW.sun_return_id); END IF;
 ELSIF TG_TABLE_NAME='sun_returns' THEN
  IF TG_OP='INSERT' THEN
   SELECT * INTO a FROM public.sun_redemption_allocations WHERE id=NEW.original_allocation_id;
   SELECT * INTO p FROM public.booking_participants WHERE id=a.participant_id;
   SELECT * INTO audit FROM public.audit_logs WHERE id=NEW.cancellation_audit_id;
   IF NOT ((audit.entity_type IN ('BookingParticipant','booking_participants') AND audit.entity_id=p.id) OR (audit.entity_type IN ('Booking','bookings') AND audit.entity_id=p.booking_id)) OR audit.actor_kind IS DISTINCT FROM 'Operator' OR audit.operation_key IS DISTINCT FROM NEW.operation_key THEN RAISE EXCEPTION 'Sun return requires matching Operator cancellation audit target and operation' USING ERRCODE='23514'; END IF;
  END IF;
  PERFORM public.validate_sun_return(NEW.id);
 ELSE
  FOR r IN SELECT * FROM public.sun_returns WHERE original_allocation_id=NEW.id LOOP PERFORM public.validate_sun_return(r.id); END LOOP;
 END IF;
 RETURN NULL;
END; $$;
CREATE CONSTRAINT TRIGGER ct_sun_return_pair AFTER INSERT OR UPDATE ON public.sun_returns DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_sun_returns();
CREATE CONSTRAINT TRIGGER ct_sun_return_pair AFTER INSERT OR UPDATE OR DELETE ON public.sun_transactions DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_sun_returns();
CREATE CONSTRAINT TRIGGER ct_sun_return_pair AFTER INSERT OR UPDATE OR DELETE ON public.sun_redemption_allocations DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.check_sun_returns();

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
DROP TRIGGER trg_refund_return_write ON public.refunds;
DROP TRIGGER trg_refund_return_write ON public.sun_returns;
DROP TRIGGER ct_cash_refunds ON public.refunds;
DROP TRIGGER ct_sun_return_pair ON public.sun_returns;
DROP TRIGGER ct_sun_return_pair ON public.sun_transactions;
DROP TRIGGER ct_sun_return_pair ON public.sun_redemption_allocations;
DROP FUNCTION public.check_sun_returns();
DROP FUNCTION public.validate_sun_return(uuid);
DROP FUNCTION public.validate_cash_refunds();
DROP FUNCTION public.guard_refund_return_write();
SQL);
    }
};
