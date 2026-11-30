<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
-- Original confirmation evidence survives cancellation and later membership changes.
-- Complete multi-source operations pre-lock their sorted Customer/activity set.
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
CREATE TRIGGER trg_activity_registration_snapshot BEFORE INSERT OR UPDATE OR DELETE ON public.vip_activity_registrations
FOR EACH ROW EXECUTE FUNCTION public.guard_activity_registration_snapshot();

-- Validate grant time only at capture, never against now() on historical reads/retries.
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
CREATE TRIGGER trg_activity_registration_timed_grant BEFORE INSERT OR UPDATE ON public.vip_activity_registrations
FOR EACH ROW EXECUTE FUNCTION public.validate_activity_grant_capture();
CREATE CONSTRAINT TRIGGER ct_activity_registration_grant AFTER INSERT OR UPDATE ON public.vip_activity_registrations
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.validate_activity_grant_capture();

-- The frozen notification is the domain outbox, distinct from disposable jobs.
-- Claim-token comparison belongs in the worker's conditional UPDATE, not a guessed state machine.
CREATE OR REPLACE FUNCTION public.guard_notification_event() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Notification event facts cannot be deleted'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_notification_event_immutable';
    END IF;
    IF ROW(NEW.id, NEW.source_type, NEW.source_id, NEW.source_key, NEW.recipient_customer_id,
           NEW.notification_type, NEW.payload, NEW.created_at)
       IS DISTINCT FROM
       ROW(OLD.id, OLD.source_type, OLD.source_id, OLD.source_key, OLD.recipient_customer_id,
           OLD.notification_type, OLD.payload, OLD.created_at) THEN
        RAISE EXCEPTION 'Notification event identity, recipient and payload are immutable'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_notification_event_immutable';
    END IF;
    RETURN NEW;
END;
$guard$;
CREATE TRIGGER trg_notification_event BEFORE UPDATE OR DELETE ON public.notifications
FOR EACH ROW EXECUTE FUNCTION public.guard_notification_event();

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
DROP TRIGGER trg_activity_registration_snapshot ON public.vip_activity_registrations;
DROP TRIGGER trg_activity_registration_timed_grant ON public.vip_activity_registrations;
DROP TRIGGER ct_activity_registration_grant ON public.vip_activity_registrations;
DROP TRIGGER trg_notification_event ON public.notifications;
DROP FUNCTION public.guard_notification_event();
DROP FUNCTION public.validate_activity_grant_capture();
DROP FUNCTION public.guard_activity_registration_snapshot();
SQL);
    }
};
