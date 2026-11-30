<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.vip_activities DROP CONSTRAINT ck_vip_activities_publication;
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_publication CHECK (publication_status IN ('Draft','Published','Cancelled','Archived'));
CREATE OR REPLACE FUNCTION public.guard_activity_registration_snapshot() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.confirmed_at IS NOT NULL THEN
            RAISE EXCEPTION 'Confirmed activity history cannot be deleted'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_confirmation_immutable';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.confirmed_at IS NOT NULL AND
       ROW(NEW.id, NEW.activity_id, NEW.customer_id, NEW.registered_at, NEW.created_at,
           NEW.confirmed_at, NEW.membership_level_snapshot, NEW.qualification_source_snapshot,
           NEW.manual_grant_id_snapshot, NEW.qualifying_days_snapshot,
           NEW.qualification_rule_version, NEW.confirmation_operation_key)
       IS DISTINCT FROM
       ROW(OLD.id, OLD.activity_id, OLD.customer_id, OLD.registered_at, OLD.created_at,
           OLD.confirmed_at, OLD.membership_level_snapshot, OLD.qualification_source_snapshot,
           OLD.manual_grant_id_snapshot, OLD.qualifying_days_snapshot,
           OLD.qualification_rule_version, OLD.confirmation_operation_key) THEN
        RAISE EXCEPTION 'Captured activity confirmation snapshot is immutable'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_confirmation_immutable';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        PERFORM id FROM public.customers WHERE id IN (OLD.customer_id, NEW.customer_id) ORDER BY id FOR UPDATE;
        PERFORM id FROM public.vip_activities WHERE id IN (OLD.activity_id, NEW.activity_id) ORDER BY id FOR UPDATE;
    ELSE
        PERFORM id FROM public.customers WHERE id = NEW.customer_id FOR UPDATE;
        PERFORM id FROM public.vip_activities WHERE id = NEW.activity_id FOR UPDATE;
    END IF;
    -- Existing captured places survive archive. New rows and new confirmations do not.
    -- The Customer/activity locks above serialize admission with the archive UPDATE.
    IF TG_OP = 'INSERT' OR
       (TG_OP = 'UPDATE' AND (NEW.activity_id IS DISTINCT FROM OLD.activity_id
        OR (OLD.confirmed_at IS NULL AND NEW.confirmed_at IS NOT NULL)
        OR (NEW.registration_status = 'Confirmed' AND OLD.registration_status <> 'Confirmed'))) THEN
        IF EXISTS (SELECT 1 FROM public.vip_activities
                   WHERE id = NEW.activity_id AND publication_status = 'Archived') THEN
            RAISE EXCEPTION 'Archived activity does not accept new registrations'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_archived_admission';
        END IF;
    END IF;
    RETURN NEW;
END;
$guard$;
SQL);
    }

    public function down(): void
    {
        if (DB::connection('pgsql')->table('vip_activities')->where('publication_status', 'Archived')->exists()) {
            throw new RuntimeException('Refusing archive rollback with Archived activities; preserve history and use a forward amendment.');
        }
        DB::connection('pgsql')->unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_activity_registration_snapshot() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.confirmed_at IS NOT NULL THEN
            RAISE EXCEPTION 'Confirmed activity history cannot be deleted'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_confirmation_immutable';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.confirmed_at IS NOT NULL AND
       ROW(NEW.id, NEW.activity_id, NEW.customer_id, NEW.registered_at, NEW.created_at,
           NEW.confirmed_at, NEW.membership_level_snapshot, NEW.qualification_source_snapshot,
           NEW.manual_grant_id_snapshot, NEW.qualifying_days_snapshot,
           NEW.qualification_rule_version, NEW.confirmation_operation_key)
       IS DISTINCT FROM
       ROW(OLD.id, OLD.activity_id, OLD.customer_id, OLD.registered_at, OLD.created_at,
           OLD.confirmed_at, OLD.membership_level_snapshot, OLD.qualification_source_snapshot,
           OLD.manual_grant_id_snapshot, OLD.qualifying_days_snapshot,
           OLD.qualification_rule_version, OLD.confirmation_operation_key) THEN
        RAISE EXCEPTION 'Captured activity confirmation snapshot is immutable'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_activity_confirmation_immutable';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        PERFORM id FROM public.customers WHERE id IN (OLD.customer_id, NEW.customer_id) ORDER BY id FOR UPDATE;
        PERFORM id FROM public.vip_activities WHERE id IN (OLD.activity_id, NEW.activity_id) ORDER BY id FOR UPDATE;
    ELSE
        PERFORM id FROM public.customers WHERE id = NEW.customer_id FOR UPDATE;
        PERFORM id FROM public.vip_activities WHERE id = NEW.activity_id FOR UPDATE;
    END IF;
    RETURN NEW;
END;
$guard$;
ALTER TABLE public.vip_activities DROP CONSTRAINT ck_vip_activities_publication;
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_publication CHECK (publication_status IN ('Draft','Published','Cancelled'));
SQL);
    }
};
