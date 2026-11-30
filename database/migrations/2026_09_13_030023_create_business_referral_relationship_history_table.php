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
        Schema::connection('pgsql')->create('referral_relationship_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('relationship_id');
            $table->integer('version');
            $table->uuid('old_referrer_customer_id')->nullable();
            $table->uuid('new_referrer_customer_id');
            $table->text('relationship_status');
            $table->text('source_type');
            $table->uuid('source_booking_id')->nullable();
            $table->text('source_reference')->nullable();
            $table->text('source_note');
            $table->timestampTz('submitted_at', 6)->nullable();
            $table->uuid('submitted_by_customer_id')->nullable();
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->uuid('confirmed_by')->nullable();
            $table->timestampTz('effective_from', 6)->nullable();
            $table->uuid('changed_by')->nullable();
            $table->timestampTz('changed_at', 6);
            $table->text('reason');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history RENAME CONSTRAINT referral_relationship_history_pkey TO pk_referral_relationship_history
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_relationship_id FOREIGN KEY (relationship_id) REFERENCES public.referral_relationships (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_old_referrer_customer_id FOREIGN KEY (old_referrer_customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_new_referrer_customer_id FOREIGN KEY (new_referrer_customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_source_booking_id FOREIGN KEY (source_booking_id) REFERENCES public.bookings (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_submitted_by_customer_id FOREIGN KEY (submitted_by_customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT fk_referral_relationship_history_changed_by FOREIGN KEY (changed_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_version CHECK (version > 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_status CHECK (relationship_status IN ('Recorded', 'Confirmed'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_source_type CHECK (source_type IN ('explicit_entry', 'admin_confirmation', 'other_legitimate_source'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_confirmation CHECK (relationship_status <> 'Confirmed' OR (confirmed_at IS NOT NULL AND effective_from IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_correction_actor CHECK (old_referrer_customer_id IS NULL OR changed_by IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_nonblank_source_reference CHECK (btrim(source_reference) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_nonblank_source_note CHECK (btrim(source_note) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_finite_submitted_at CHECK (isfinite(submitted_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_finite_confirmed_at CHECK (isfinite(confirmed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_finite_effective_from CHECK (isfinite(effective_from))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_finite_changed_at CHECK (isfinite(changed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT ck_referral_relationship_history_nonblank_reason CHECK (btrim(reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationship_history ADD CONSTRAINT uq_referral_history_version UNIQUE (relationship_id, version)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_referral_history_effective ON public.referral_relationship_history (relationship_id, effective_from DESC, version DESC)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_referral_history_referrer ON public.referral_relationship_history (new_referrer_customer_id, changed_at DESC)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_referral_history_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    RAISE EXCEPTION 'Referral history is append-only; corrections append a version' USING ERRCODE = '23514', CONSTRAINT = 'ck_referral_history_immutable';
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_referral_history_immutable BEFORE UPDATE OR DELETE ON public.referral_relationship_history FOR EACH ROW EXECUTE FUNCTION public.guard_referral_history_immutable()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_referral_history_immutable ON public.referral_relationship_history
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_referral_history_immutable()
SQL);
        Schema::connection('pgsql')->dropIfExists('referral_relationship_history');
    }
};
