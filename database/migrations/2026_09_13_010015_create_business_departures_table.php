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
        Schema::connection('pgsql')->create('departures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tour_id');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->date('start_date');
            $table->date('end_date');
            $table->integer('capacity')->nullable();
            $table->decimal('tour_fee_amount', 14, 2)->nullable();
            $table->decimal('ticket_fee_amount', 14, 2)->nullable();
            $table->text('status');
            $table->uuid('completed_confirmed_by')->nullable();
            $table->timestampTz('completed_confirmed_at', 6)->nullable();
            $table->text('completion_operation_key')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->foreign('tour_id', 'fk_departures_tour_id')->references('id')->on('tours')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('completed_confirmed_by', 'fk_departures_completed_confirmed_by')->references('id')->on('operators')->restrictOnDelete()->restrictOnUpdate();
            $table->unique('completion_operation_key', 'uq_departures_completion_operation_key');
            $table->index(['tour_id', 'starts_at'], 'ix_departures_tour_start');
            $table->index(['status', 'starts_at'], 'ix_departures_status_start');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures RENAME CONSTRAINT departures_pkey TO pk_departures
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_status CHECK (status IN ('Draft', 'Published', 'InProgress', 'Completed', 'Cancelled'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_interval CHECK (ends_at >= starts_at AND end_date >= start_date)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_capacity CHECK (capacity >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_completion_bundle CHECK ((completed_confirmed_by IS NULL AND completed_confirmed_at IS NULL AND completion_operation_key IS NULL) OR (completed_confirmed_by IS NOT NULL AND completed_confirmed_at IS NOT NULL AND completion_operation_key IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_completed_evidence CHECK (status <> 'Completed' OR completed_confirmed_at IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_starts_at CHECK (isfinite(starts_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_ends_at CHECK (isfinite(ends_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_start_date CHECK (isfinite(start_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_end_date CHECK (isfinite(end_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_nonnegative_tour_fee_amount CHECK (tour_fee_amount >= 0 AND tour_fee_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_nonnegative_ticket_fee_amount CHECK (ticket_fee_amount >= 0 AND ticket_fee_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_completed_confirmed_at CHECK (isfinite(completed_confirmed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_nonblank_completion_operation_key CHECK (btrim(completion_operation_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_bounded_completion_operation_key CHECK (octet_length(completion_operation_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.departures ADD CONSTRAINT ck_departures_finite_updated_at CHECK (isfinite(updated_at))
SQL);
        // Standalone functions survive migrate:fresh; replacement keeps rebuilds safe.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_departure_calendar() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF NOT isfinite(NEW.starts_at) OR NOT isfinite(NEW.ends_at) OR (NEW.starts_at AT TIME ZONE 'Pacific/Auckland')::date IS DISTINCT FROM NEW.start_date OR (NEW.ends_at AT TIME ZONE 'Pacific/Auckland')::date IS DISTINCT FROM NEW.end_date THEN
        RAISE EXCEPTION 'ck_departures_calendar: instant must match its Auckland date'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_departures_calendar';
    END IF;
    RETURN NEW;
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_departures_calendar BEFORE INSERT OR UPDATE ON public.departures FOR EACH ROW EXECUTE FUNCTION public.validate_departure_calendar()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_departures_calendar ON public.departures
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.validate_departure_calendar()
SQL);
        Schema::connection('pgsql')->dropIfExists('departures');
    }
};
