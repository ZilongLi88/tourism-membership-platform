<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        Schema::connection('pgsql')->create('manual_vip_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id');
            $table->timestampTz('granted_at', 6);
            $table->timestampTz('effective_from', 6);
            $table->timestampTz('expires_at', 6);
            $table->uuid('granted_by');
            $table->text('reason');
            $table->text('note')->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->uuid('revoked_by')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->text('source_key');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants RENAME CONSTRAINT manual_vip_grants_pkey TO pk_manual_vip_grants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT fk_manual_vip_grants_customer_id FOREIGN KEY (customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT fk_manual_vip_grants_granted_by FOREIGN KEY (granted_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT fk_manual_vip_grants_revoked_by FOREIGN KEY (revoked_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_interval CHECK (expires_at > effective_from)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_revocation CHECK ((revoked_at IS NULL AND revoked_by IS NULL AND revocation_reason IS NULL) OR (revoked_at IS NOT NULL AND revoked_by IS NOT NULL AND revocation_reason IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_finite_granted_at CHECK (isfinite(granted_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_finite_effective_from CHECK (isfinite(effective_from))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_finite_expires_at CHECK (isfinite(expires_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_finite_revoked_at CHECK (isfinite(revoked_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_nonblank_reason CHECK (btrim(reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_nonblank_revocation_reason CHECK (btrim(revocation_reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_nonblank_source_key CHECK (btrim(source_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT ck_manual_vip_grants_size_source_key CHECK (octet_length(source_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT uq_manual_vip_grants_source_key UNIQUE (source_key)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.manual_vip_grants ADD CONSTRAINT uq_manual_vip_grants_owner UNIQUE (id, customer_id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_manual_vip_customer_start ON public.manual_vip_grants (customer_id, effective_from DESC) WHERE revoked_at IS NULL
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_manual_vip_expiry ON public.manual_vip_grants (expires_at, customer_id) WHERE revoked_at IS NULL
SQL);
        // migrate:fresh drops tables/triggers but PostgreSQL retains standalone functions.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_manual_vip_grants() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Original grants must be preserved'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_manual_vip_grants_immutable';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        IF (to_jsonb(NEW) - ARRAY['revoked_at', 'revoked_by', 'revocation_reason'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['revoked_at', 'revoked_by', 'revocation_reason'])
            OR (OLD.revoked_at IS NOT NULL AND ROW(NEW.revoked_at, NEW.revoked_by, NEW.revocation_reason)
                IS DISTINCT FROM ROW(OLD.revoked_at, OLD.revoked_by, OLD.revocation_reason)) THEN
            RAISE EXCEPTION 'Original grant and recorded revocation evidence are immutable'
                USING ERRCODE = '23514', CONSTRAINT = 'ck_manual_vip_grants_immutable';
        END IF;
    END IF;
    IF NOT isfinite(NEW.effective_from) OR NOT isfinite(NEW.expires_at) OR
       (NEW.effective_from AT TIME ZONE 'Pacific/Auckland')::time <> time '00:00:00' OR
       (NEW.expires_at AT TIME ZONE 'Pacific/Auckland')::time <> time '00:00:00' OR
       (NEW.expires_at AT TIME ZONE 'Pacific/Auckland')::date IS DISTINCT FROM
           ((NEW.effective_from AT TIME ZONE 'Pacific/Auckland')::date + interval '12 months')::date THEN
        RAISE EXCEPTION 'Grant endpoints must be Auckland midnights twelve calendar months apart'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_manual_vip_grants_calendar';
    END IF;
    -- Single-owner serialization backstop; service-wide ordered locks arrive with services.
    PERFORM id FROM public.customers WHERE id = NEW.customer_id FOR UPDATE;
    RETURN NEW;
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_manual_vip_grants_guard BEFORE INSERT OR UPDATE OR DELETE ON public.manual_vip_grants FOR EACH ROW EXECUTE FUNCTION public.guard_manual_vip_grants()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_manual_vip_grants_guard ON public.manual_vip_grants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_manual_vip_grants()
SQL);
        Schema::connection('pgsql')->dropIfExists('manual_vip_grants');
    }
};
