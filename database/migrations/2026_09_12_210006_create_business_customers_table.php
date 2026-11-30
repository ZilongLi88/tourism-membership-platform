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
        // The verifier FK follows Operators; the Participant ownership FK stays in Batch 3.
        Schema::connection('pgsql')->create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('display_name');
            $table->text('phone')->nullable();
            $table->text('email')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('registered_at', 6)->nullable();
            $table->text('member_status')->nullable();
            $table->text('registration_source')->nullable();
            $table->text('first_qualifying_state')->nullable();
            $table->uuid('first_qualifying_participant_id')->nullable();
            $table->timestampTz('first_qualifying_completed_at', 6)->nullable();
            $table->date('first_qualifying_completed_on')->nullable();
            $table->text('first_qualifying_source_reference')->nullable();
            $table->text('first_qualifying_evidence_note')->nullable();
            $table->uuid('first_qualifying_verified_by')->nullable();
            $table->timestampTz('first_qualifying_verified_at', 6)->nullable();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers RENAME CONSTRAINT customers_pkey TO pk_customers
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_registration CHECK ((registered_at IS NULL AND member_status IS NULL) OR (registered_at IS NOT NULL AND member_status IS NOT NULL AND registration_source IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_member_status CHECK (member_status IN ('Active', 'Inactive'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_first_state CHECK (first_qualifying_state IN ('Unknown', 'NoneConfirmed', 'FirstConfirmed'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_first_evidence CHECK ((COALESCE(first_qualifying_state, 'Unknown') = 'FirstConfirmed' AND first_qualifying_completed_on IS NOT NULL AND first_qualifying_verified_by IS NOT NULL AND first_qualifying_verified_at IS NOT NULL AND (first_qualifying_participant_id IS NOT NULL OR first_qualifying_source_reference IS NOT NULL)) OR (COALESCE(first_qualifying_state, 'Unknown') IN ('Unknown', 'NoneConfirmed') AND first_qualifying_participant_id IS NULL AND first_qualifying_completed_at IS NULL AND first_qualifying_completed_on IS NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_verifier_pair CHECK ((first_qualifying_verified_by IS NULL) = (first_qualifying_verified_at IS NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_finite_registered_at CHECK (isfinite(registered_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_finite_first_qualifying_completed_at CHECK (isfinite(first_qualifying_completed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_finite_first_qualifying_completed_on CHECK (isfinite(first_qualifying_completed_on))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_finite_first_qualifying_verified_at CHECK (isfinite(first_qualifying_verified_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_finite_updated_at CHECK (isfinite(updated_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_nonblank_display_name CHECK (btrim(display_name) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_nonblank_registration_source CHECK (btrim(registration_source) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT ck_customers_nonblank_first_qualifying_source_reference CHECK (btrim(first_qualifying_source_reference) <> '')
SQL);
        // migrate:fresh drops tables/triggers but PostgreSQL retains standalone functions.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_customer_completion_date() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF NEW.first_qualifying_completed_at IS NOT NULL AND
       (NOT isfinite(NEW.first_qualifying_completed_at) OR NEW.first_qualifying_completed_on IS NULL OR
        (NEW.first_qualifying_completed_at AT TIME ZONE 'Pacific/Auckland')::date IS DISTINCT FROM NEW.first_qualifying_completed_on) THEN
        RAISE EXCEPTION 'Customer completion instant must match its Auckland date'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_customers_completion_date';
    END IF;
    RETURN NEW;
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_customers_completion_date BEFORE INSERT OR UPDATE ON public.customers FOR EACH ROW EXECUTE FUNCTION public.validate_customer_completion_date()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_customers_completion_date ON public.customers
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.validate_customer_completion_date()
SQL);
        Schema::connection('pgsql')->dropIfExists('customers');
    }
};
