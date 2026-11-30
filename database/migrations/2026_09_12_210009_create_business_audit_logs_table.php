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
        Schema::connection('pgsql')->create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('entity_type');
            $table->uuid('entity_id');
            $table->text('action');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values')->nullable();
            $table->uuid('performed_by')->nullable();
            $table->text('actor_kind');
            $table->timestampTz('performed_at', 6);
            $table->timestampTz('effective_at', 6)->nullable();
            $table->text('reason');
            $table->text('operation_key');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs RENAME CONSTRAINT audit_logs_pkey TO pk_audit_logs
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT fk_audit_logs_performed_by FOREIGN KEY (performed_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_actor CHECK ((actor_kind = 'Operator' AND performed_by IS NOT NULL) OR (actor_kind = 'System' AND performed_by IS NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_json_objects CHECK ((before_values IS NULL OR jsonb_typeof(before_values) = 'object') AND (after_values IS NULL OR jsonb_typeof(after_values) = 'object'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_finite_performed_at CHECK (isfinite(performed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_finite_effective_at CHECK (isfinite(effective_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_nonblank_entity_type CHECK (btrim(entity_type) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_nonblank_action CHECK (btrim(action) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_nonblank_actor_kind CHECK (btrim(actor_kind) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_nonblank_reason CHECK (btrim(reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_nonblank_operation_key CHECK (btrim(operation_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.audit_logs ADD CONSTRAINT ck_audit_logs_size_operation_key CHECK (octet_length(operation_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_audit_target ON public.audit_logs (entity_type, entity_id, performed_at DESC, id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_audit_operation ON public.audit_logs (operation_key)
SQL);
        // migrate:fresh drops tables/triggers but PostgreSQL retains standalone functions.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_audit_logs_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    RAISE EXCEPTION 'Audit rows are append-only'
        USING ERRCODE = '23514', CONSTRAINT = 'ck_audit_logs_immutable';
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_audit_logs_immutable BEFORE UPDATE OR DELETE ON public.audit_logs FOR EACH ROW EXECUTE FUNCTION public.guard_audit_logs_immutable()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_audit_logs_immutable ON public.audit_logs
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_audit_logs_immutable()
SQL);
        Schema::connection('pgsql')->dropIfExists('audit_logs');
    }
};
