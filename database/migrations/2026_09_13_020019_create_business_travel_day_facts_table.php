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
        Schema::connection('pgsql')->create('travel_day_facts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id');
            $table->date('travel_date');
            $table->uuid('participant_id')->nullable();
            $table->text('source_type');
            $table->text('source_reference');
            $table->text('source_key');
            $table->uuid('verified_by');
            $table->timestampTz('verified_at', 6);
            $table->timestampTz('imported_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->text('source_note')->nullable();
            $table->text('evidence_note')->nullable();
            $table->text('validity_status');
            $table->text('correction_reference')->nullable();
            $table->foreign('customer_id', 'fk_travel_day_facts_customer_id')->references('id')->on('customers')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('verified_by', 'fk_travel_day_facts_verified_by')->references('id')->on('operators')->restrictOnDelete()->restrictOnUpdate();
            $table->unique('source_key', 'uq_travel_day_facts_source_key');
            $table->unique(['participant_id', 'travel_date'], 'uq_travel_participant_date');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts RENAME CONSTRAINT travel_day_facts_pkey TO pk_travel_day_facts
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_source_type CHECK (source_type IN ('system_trip', 'historical_import', 'manual_verified_history'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_validity CHECK (validity_status IN ('Valid', 'Invalid'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_import_evidence CHECK (source_type <> 'historical_import' OR imported_at IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_history_evidence CHECK (source_type = 'system_trip' OR COALESCE(btrim(source_note), '') <> '' OR COALESCE(btrim(evidence_note), '') <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_unlinked_system_evidence CHECK (source_type <> 'system_trip' OR participant_id IS NOT NULL OR COALESCE(btrim(evidence_note), '') <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_finite_travel_date CHECK (isfinite(travel_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_nonblank_source_reference CHECK (btrim(source_reference) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_nonblank_source_key CHECK (btrim(source_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_bounded_source_key CHECK (octet_length(source_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_finite_verified_at CHECK (isfinite(verified_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_finite_imported_at CHECK (isfinite(imported_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT ck_travel_day_facts_nonblank_correction_reference CHECK (btrim(correction_reference) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.travel_day_facts ADD CONSTRAINT fk_travel_day_facts_participant_owner FOREIGN KEY (participant_id, customer_id) REFERENCES public.booking_participants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_travel_customer_valid_date ON public.travel_day_facts (customer_id, travel_date, id) WHERE validity_status = 'Valid'
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_travel_valid_date ON public.travel_day_facts (travel_date, customer_id) WHERE validity_status = 'Valid'
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('travel_day_facts');
    }
};
