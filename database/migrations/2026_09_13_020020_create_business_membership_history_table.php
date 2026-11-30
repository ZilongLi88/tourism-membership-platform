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
        Schema::connection('pgsql')->create('membership_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id');
            $table->text('change_type');
            $table->text('old_member_status')->nullable();
            $table->text('new_member_status')->nullable();
            $table->text('old_level')->nullable();
            $table->text('new_level')->nullable();
            $table->timestampTz('effective_at', 6);
            $table->timestampTz('recorded_at', 6)->useCurrent();
            $table->date('evaluated_on')->nullable();
            $table->timestampTz('evaluated_at', 6)->nullable();
            $table->date('window_start_date')->nullable();
            $table->date('window_end_date')->nullable();
            $table->integer('actual_travel_days')->nullable();
            $table->integer('referral_bonus_days')->nullable();
            $table->integer('qualifying_days')->nullable();
            $table->text('rolling_level')->nullable();
            $table->text('qualification_source')->nullable();
            $table->uuid('manual_grant_id')->nullable();
            $table->text('rule_version')->nullable();
            $table->text('boundary_rule_version')->nullable();
            $table->text('source_reference')->nullable();
            $table->uuid('changed_by')->nullable();
            $table->text('reason');
            $table->text('operation_key');
            $table->foreign('customer_id', 'fk_membership_history_customer_id')->references('id')->on('customers')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('changed_by', 'fk_membership_history_changed_by')->references('id')->on('operators')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(['customer_id', 'operation_key', 'change_type'], 'uq_membership_history_operation');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history RENAME CONSTRAINT membership_history_pkey TO pk_membership_history
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_change_type CHECK (change_type IN ('registration_status', 'level', 'qualification_source'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_old_member_status CHECK (old_member_status IN ('Active', 'Inactive'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_new_member_status CHECK (new_member_status IN ('Active', 'Inactive'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_old_level CHECK (old_level IN ('Normal', 'VIP'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_new_level CHECK (new_level IN ('Normal', 'VIP'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_rolling_level CHECK (rolling_level IN ('Normal', 'VIP'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_qualification_source CHECK (qualification_source IN ('rolling', 'manual_grant'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_registration_evidence CHECK (change_type <> 'registration_status' OR new_member_status IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_evaluation_bundle CHECK (change_type = 'registration_status' OR (evaluated_on IS NOT NULL AND evaluated_at IS NOT NULL AND window_start_date IS NOT NULL AND window_end_date IS NOT NULL AND actual_travel_days IS NOT NULL AND referral_bonus_days IS NOT NULL AND qualifying_days IS NOT NULL AND rolling_level IS NOT NULL AND new_level IS NOT NULL AND source_reference IS NOT NULL AND qualification_source IS NOT NULL AND rule_version IS NOT NULL AND boundary_rule_version IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_window_order CHECK (window_start_date <= window_end_date)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_count_sum CHECK (qualifying_days::bigint = actual_travel_days::bigint + referral_bonus_days::bigint)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_rolling_threshold CHECK ((rolling_level = 'VIP') = (qualifying_days >= 12))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_manual_source CHECK (qualification_source IS DISTINCT FROM 'manual_grant' OR (manual_grant_id IS NOT NULL AND new_level IS NOT NULL AND new_level = 'VIP'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_rolling_source CHECK (qualification_source IS DISTINCT FROM 'rolling' OR (manual_grant_id IS NULL AND new_level IS NOT NULL AND rolling_level IS NOT NULL AND new_level = rolling_level))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_finite_effective_at CHECK (isfinite(effective_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_finite_recorded_at CHECK (isfinite(recorded_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_finite_evaluated_on CHECK (isfinite(evaluated_on))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_finite_evaluated_at CHECK (isfinite(evaluated_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_finite_window_start_date CHECK (isfinite(window_start_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_finite_window_end_date CHECK (isfinite(window_end_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonnegative_actual_travel_days CHECK (actual_travel_days >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonnegative_referral_bonus_days CHECK (referral_bonus_days >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonnegative_qualifying_days CHECK (qualifying_days >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonblank_rule_version CHECK (btrim(rule_version) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonblank_boundary_rule_version CHECK (btrim(boundary_rule_version) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonblank_source_reference CHECK (btrim(source_reference) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonblank_reason CHECK (btrim(reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_nonblank_operation_key CHECK (btrim(operation_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_bounded_operation_key CHECK (octet_length(operation_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.membership_history ADD CONSTRAINT fk_membership_history_grant_owner FOREIGN KEY (manual_grant_id, customer_id) REFERENCES public.manual_vip_grants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_membership_history_customer_time ON public.membership_history (customer_id, effective_at DESC, id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_membership_history_grant ON public.membership_history (manual_grant_id) WHERE manual_grant_id IS NOT NULL
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_membership_history_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    RAISE EXCEPTION 'Membership history is append-only' USING ERRCODE = '23514', CONSTRAINT = 'ck_membership_history_immutable';
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_membership_history_immutable BEFORE UPDATE OR DELETE ON public.membership_history FOR EACH ROW EXECUTE FUNCTION public.guard_membership_history_immutable()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_membership_history_immutable ON public.membership_history
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.guard_membership_history_immutable()
SQL);
        Schema::connection('pgsql')->dropIfExists('membership_history');
    }
};
