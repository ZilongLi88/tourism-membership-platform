<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_activity_grant_capture() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    grant_row public.manual_vip_grants%ROWTYPE;
BEGIN
    IF TG_OP = 'UPDATE' AND ROW(NEW.customer_id, NEW.confirmed_at, NEW.manual_grant_id_snapshot, NEW.qualification_source_snapshot)
        IS NOT DISTINCT FROM ROW(OLD.customer_id, OLD.confirmed_at, OLD.manual_grant_id_snapshot, OLD.qualification_source_snapshot) THEN
        RETURN NEW;
    END IF;
    IF TG_WHEN = 'AFTER' THEN
        SELECT * INTO NEW FROM public.vip_activity_registrations WHERE id = NEW.id;
        IF NOT FOUND THEN RETURN NULL; END IF;
    END IF;
    IF NEW.manual_grant_id_snapshot IS NOT NULL AND NEW.confirmed_at IS NOT NULL THEN
        SELECT * INTO grant_row FROM public.manual_vip_grants WHERE id = NEW.manual_grant_id_snapshot;
        -- The immediate composite FK rejects missing/wrong-owner grants.
        IF FOUND AND grant_row.customer_id = NEW.customer_id AND
           NOT daily_membership.manual_vip_covers_date(
               NEW.manual_grant_id_snapshot, (NEW.confirmed_at AT TIME ZONE 'Pacific/Auckland')::date) THEN
            RAISE EXCEPTION 'Activity grant must protect the Auckland confirmation business date'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_grant_capture';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_activity_grant_capture() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
DECLARE
    grant_row public.manual_vip_grants%ROWTYPE;
BEGIN
    IF TG_OP = 'UPDATE' AND ROW(NEW.customer_id, NEW.confirmed_at, NEW.manual_grant_id_snapshot, NEW.qualification_source_snapshot)
        IS NOT DISTINCT FROM ROW(OLD.customer_id, OLD.confirmed_at, OLD.manual_grant_id_snapshot, OLD.qualification_source_snapshot) THEN
        RETURN NEW;
    END IF;
    IF TG_WHEN = 'AFTER' THEN
        SELECT * INTO NEW FROM public.vip_activity_registrations WHERE id = NEW.id;
        IF NOT FOUND THEN RETURN NULL; END IF;
    END IF;
    IF NEW.manual_grant_id_snapshot IS NOT NULL AND NEW.confirmed_at IS NOT NULL THEN
        SELECT * INTO grant_row FROM public.manual_vip_grants WHERE id = NEW.manual_grant_id_snapshot;
        -- The immediate composite FK rejects missing/wrong-owner grants.
        IF FOUND AND grant_row.customer_id = NEW.customer_id AND
           (grant_row.granted_at > NEW.confirmed_at
            OR grant_row.effective_from > NEW.confirmed_at OR grant_row.expires_at <= NEW.confirmed_at
            OR (grant_row.revoked_at IS NOT NULL AND grant_row.revoked_at <= NEW.confirmed_at)) THEN
            RAISE EXCEPTION 'Activity grant must be authorized, effective and unrevoked at confirmation'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_grant_capture';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
    }
};
