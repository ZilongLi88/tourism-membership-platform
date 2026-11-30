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
        Schema::connection('pgsql')->create('system_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('setting_key');
            $table->integer('version');
            $table->text('value_type');
            $table->text('value');
            $table->timestampTz('effective_from', 6);
            $table->uuid('changed_by');
            $table->timestampTz('changed_at', 6);
            $table->text('reason');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings RENAME CONSTRAINT system_settings_pkey TO pk_system_settings
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT fk_system_settings_changed_by FOREIGN KEY (changed_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_version CHECK (version > 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_value_type CHECK (value_type IN ('integer', 'decimal', 'text', 'boolean'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_finite_effective_from CHECK (isfinite(effective_from))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_finite_changed_at CHECK (isfinite(changed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_nonblank_setting_key CHECK (btrim(setting_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_nonblank_value CHECK (btrim(value) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_nonblank_value_type CHECK (btrim(value_type) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_nonblank_reason CHECK (btrim(reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT ck_system_settings_size_setting_key CHECK (octet_length(setting_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT uq_setting_version UNIQUE (setting_key, version)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.system_settings ADD CONSTRAINT uq_setting_effective UNIQUE (setting_key, effective_from)
SQL);
        // migrate:fresh drops tables/triggers but PostgreSQL retains standalone functions.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_system_settings_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    RAISE EXCEPTION 'Setting versions are append-only'
        USING ERRCODE = '23514', CONSTRAINT = 'ck_system_settings_immutable';
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_system_settings_immutable BEFORE UPDATE OR DELETE ON public.system_settings FOR EACH ROW EXECUTE FUNCTION public.guard_system_settings_immutable()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_system_settings_immutable ON public.system_settings
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_system_settings_immutable()
SQL);
        Schema::connection('pgsql')->dropIfExists('system_settings');
    }
};
