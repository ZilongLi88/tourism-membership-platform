<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
CREATE SCHEMA IF NOT EXISTS booking_pricing;
ALTER TABLE public.departures ADD COLUMN boat_ferry_amount numeric(14,2) NULL;
ALTER TABLE public.departures ADD CONSTRAINT ck_departure_boat CHECK (boat_ferry_amount >= 0 AND boat_ferry_amount NOT IN ('NaN'::numeric,'Infinity'::numeric,'-Infinity'::numeric));
ALTER TABLE public.booking_participants
 ADD COLUMN boat_ferry_amount numeric(14,2) NULL,
 ADD COLUMN pricing_membership_status text NULL,
 ADD COLUMN vip_discount_rate_snapshot numeric(9,6) NULL,
 ADD COLUMN vip_discount_setting_id uuid NULL REFERENCES public.system_settings(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
 ADD COLUMN vip_discount_amount_snapshot numeric(14,2) NULL;
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_pricing_complete CHECK (
 num_nonnulls(boat_ferry_amount,pricing_membership_status,vip_discount_rate_snapshot,vip_discount_setting_id,vip_discount_amount_snapshot) IN (0,5));
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_pricing_values CHECK (pricing_membership_status IS NULL OR (
 pricing_membership_status IN ('Normal','VIP') AND boat_ferry_amount >= 0 AND boat_ferry_amount NOT IN ('NaN'::numeric,'Infinity'::numeric,'-Infinity'::numeric)
 AND vip_discount_rate_snapshot BETWEEN 0 AND 100
 AND vip_discount_amount_snapshot >= 0 AND vip_discount_amount_snapshot <= tour_fee_amount
 AND vip_discount_amount_snapshot = round(tour_fee_amount * vip_discount_rate_snapshot / 100,2)
 AND (pricing_membership_status <> 'Normal' OR (vip_discount_rate_snapshot=0 AND vip_discount_amount_snapshot=0))
 AND suns_used_total=0 AND sun_discount_amount_total=0
 AND cash_amount = tour_fee_amount-vip_discount_amount_snapshot+ticket_fee_amount+boat_ferry_amount));
CREATE OR REPLACE FUNCTION booking_pricing.guard_booking_pricing() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
DECLARE s public.system_settings;
BEGIN
 IF TG_OP='DELETE' THEN
  IF OLD.pricing_membership_status IS NOT NULL THEN RAISE EXCEPTION 'Pricing snapshot is immutable' USING ERRCODE='23514'; END IF;
  RETURN OLD;
 END IF;
 IF TG_OP='UPDATE' THEN
  IF ROW(NEW.boat_ferry_amount,NEW.pricing_membership_status,NEW.vip_discount_rate_snapshot,NEW.vip_discount_setting_id,NEW.vip_discount_amount_snapshot)
   IS DISTINCT FROM ROW(OLD.boat_ferry_amount,OLD.pricing_membership_status,OLD.vip_discount_rate_snapshot,OLD.vip_discount_setting_id,OLD.vip_discount_amount_snapshot)
   OR (OLD.pricing_membership_status IS NOT NULL AND ROW(NEW.booking_id,NEW.customer_id,NEW.tour_fee_amount,NEW.ticket_fee_amount,NEW.cash_amount,NEW.price_snapshot_at,NEW.currency)
    IS DISTINCT FROM ROW(OLD.booking_id,OLD.customer_id,OLD.tour_fee_amount,OLD.ticket_fee_amount,OLD.cash_amount,OLD.price_snapshot_at,OLD.currency)) THEN
   RAISE EXCEPTION 'Pricing snapshot is immutable; legacy provenance cannot be fabricated' USING ERRCODE='23514';
  END IF;
  RETURN NEW;
 END IF;
 IF NEW.pricing_membership_status IS NOT NULL THEN
  SELECT * INTO s FROM public.system_settings WHERE id=NEW.vip_discount_setting_id;
  IF s.id IS NULL OR s.setting_key <> 'vip_tour_fee_discount_percentage' OR s.value_type <> 'decimal'
   OR s.effective_from > NEW.price_snapshot_at OR s.value::numeric NOT BETWEEN 0 AND 100
   OR (NEW.pricing_membership_status='VIP' AND NEW.vip_discount_rate_snapshot <> s.value::numeric)
   OR EXISTS (SELECT 1 FROM public.system_settings n WHERE n.setting_key=s.setting_key AND n.effective_from>s.effective_from AND n.effective_from<=NEW.price_snapshot_at) THEN
   RAISE EXCEPTION 'Invalid pricing setting provenance' USING ERRCODE='23514';
  END IF;
 END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER trg_booking_pricing BEFORE INSERT OR UPDATE OR DELETE ON public.booking_participants FOR EACH ROW EXECUTE FUNCTION booking_pricing.guard_booking_pricing();

SQL);
        $runtime = config('schema-privileges.runtime_role');
        if (! is_string($runtime) || $runtime === '' || $runtime === config('schema-privileges.owner_role')
            || DB::connection('pgsql')->selectOne('SELECT current_user AS name')->name !== config('schema-privileges.owner_role')) {
            throw new RuntimeException('Pricing amendment requires designated owner and distinct runtime.');
        }
        $role = '"'.str_replace('"', '""', $runtime).'"';
        DB::connection('pgsql')->statement("GRANT UPDATE (boat_ferry_amount) ON public.departures TO {$role}");
        DB::connection('pgsql')->statement("REVOKE ALL ON SCHEMA booking_pricing FROM PUBLIC, {$role}");
        DB::connection('pgsql')->statement("REVOKE ALL ON FUNCTION booking_pricing.guard_booking_pricing() FROM PUBLIC, {$role}");
    }

    public function down(): void
    {
        if (DB::connection('pgsql')->table('booking_participants')->whereNotNull('pricing_membership_status')->exists()
            || DB::connection('pgsql')->table('departures')->whereNotNull('boat_ferry_amount')->exists()) {
            throw new RuntimeException('Pricing evidence exists; use a forward amendment.');
        }
        DB::connection('pgsql')->unprepared(<<<'SQL'
DROP TRIGGER trg_booking_pricing ON public.booking_participants;
DROP FUNCTION booking_pricing.guard_booking_pricing();
ALTER TABLE public.booking_participants DROP CONSTRAINT ck_pricing_complete, DROP CONSTRAINT ck_pricing_values,
 DROP COLUMN boat_ferry_amount, DROP COLUMN pricing_membership_status, DROP COLUMN vip_discount_rate_snapshot, DROP COLUMN vip_discount_setting_id, DROP COLUMN vip_discount_amount_snapshot;
ALTER TABLE public.departures DROP COLUMN boat_ferry_amount;
SQL);
    }
};
