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
        Schema::connection('pgsql')->create('booking_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('booking_id');
            $table->uuid('customer_id');
            $table->text('participant_identity_snapshot');
            $table->text('travel_status');
            $table->timestampTz('status_recorded_at', 6);
            $table->uuid('status_recorded_by')->nullable();
            $table->timestampTz('actual_completed_at', 6)->nullable();
            $table->date('actual_completed_on')->nullable();
            $table->timestampTz('completion_confirmed_at', 6)->nullable();
            $table->uuid('completion_confirmed_by')->nullable();
            $table->text('completion_source_key')->nullable();
            $table->text('completion_source_note')->nullable();
            $table->text('registration_state_snapshot')->nullable();
            $table->text('member_status_snapshot')->nullable();
            $table->text('membership_level_snapshot')->nullable();
            $table->timestampTz('membership_snapshot_at', 6)->nullable();
            $table->text('snapshot_qualification_source')->nullable();
            $table->uuid('snapshot_manual_grant_id')->nullable();
            $table->integer('own_reward_rate')->nullable();
            $table->integer('own_qualifying_travel_days')->nullable();
            $table->integer('own_calculated_suns')->nullable();
            $table->text('own_eligibility_outcome')->nullable();
            $table->text('own_outcome_reason')->nullable();
            $table->text('own_reward_rule_version')->nullable();
            $table->timestampTz('own_settled_at', 6)->nullable();
            $table->text('settlement_status')->nullable();
            $table->text('last_settlement_error')->nullable();
            $table->decimal('tour_fee_amount', 14, 2);
            $table->decimal('ticket_fee_amount', 14, 2);
            $table->decimal('cash_amount', 14, 2);
            $table->integer('suns_used_total');
            $table->decimal('sun_discount_amount_total', 14, 2);
            $table->timestampTz('price_snapshot_at', 6);
            $table->text('currency');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->foreign('booking_id', 'fk_booking_participants_booking_id')->references('id')->on('bookings')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('customer_id', 'fk_booking_participants_customer_id')->references('id')->on('customers')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('status_recorded_by', 'fk_booking_participants_status_recorded_by')->references('id')->on('operators')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('completion_confirmed_by', 'fk_booking_participants_completion_confirmed_by')->references('id')->on('operators')->restrictOnDelete()->restrictOnUpdate();
            $table->unique('completion_source_key', 'uq_booking_participants_completion_source_key');
            $table->unique(['id', 'customer_id'], 'uq_booking_participants_id_customer');
            $table->unique(['id', 'booking_id'], 'uq_booking_participants_id_booking');
            $table->index(['booking_id', 'travel_status'], 'ix_participants_booking_status');
            $table->index(['customer_id', 'actual_completed_on', 'actual_completed_at', 'id'], 'ix_participants_customer');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants RENAME CONSTRAINT booking_participants_pkey TO pk_booking_participants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_travel_status CHECK (travel_status IN ('Booked', 'Cancelled', 'Travelled', 'NoShow'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_completion_bundle CHECK ((completion_confirmed_at IS NULL AND completion_confirmed_by IS NULL AND completion_source_key IS NULL) OR (completion_confirmed_at IS NOT NULL AND completion_confirmed_by IS NOT NULL AND completion_source_key IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_completion_evidence CHECK (completion_confirmed_at IS NULL OR (travel_status = 'Travelled' AND actual_completed_on IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_registration_state CHECK (registration_state_snapshot IN ('Guest', 'Member'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_member_status CHECK (member_status_snapshot IN ('Active', 'Inactive'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_membership_level CHECK (membership_level_snapshot IN ('Normal', 'VIP'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_qualification_source CHECK (snapshot_qualification_source IN ('rolling', 'manual_grant'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_snapshot_bundle CHECK ((membership_snapshot_at IS NULL AND registration_state_snapshot IS NULL AND member_status_snapshot IS NULL AND membership_level_snapshot IS NULL AND snapshot_qualification_source IS NULL AND snapshot_manual_grant_id IS NULL) OR (membership_snapshot_at IS NOT NULL AND registration_state_snapshot IS NOT NULL AND ((registration_state_snapshot = 'Guest' AND member_status_snapshot IS NULL AND membership_level_snapshot IS NULL) OR (registration_state_snapshot = 'Member' AND member_status_snapshot IS NOT NULL AND membership_level_snapshot IS NOT NULL))))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_manual_snapshot CHECK (snapshot_qualification_source IS DISTINCT FROM 'manual_grant' OR snapshot_manual_grant_id IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_own_outcome CHECK (own_eligibility_outcome IN ('Eligible', 'Ineligible', 'PendingDecision'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_settlement_status CHECK (settlement_status IN ('Pending', 'Succeeded', 'Failed', 'NeedsReview'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_eligible_evidence CHECK (own_eligibility_outcome IS DISTINCT FROM 'Eligible' OR (own_reward_rate IS NOT NULL AND own_qualifying_travel_days IS NOT NULL AND own_calculated_suns IS NOT NULL AND membership_snapshot_at IS NOT NULL AND own_reward_rule_version IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_ineligible_evidence CHECK (own_eligibility_outcome IS DISTINCT FROM 'Ineligible' OR (own_outcome_reason IS NOT NULL AND own_calculated_suns IS NOT NULL AND own_calculated_suns = 0))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_own_settlement CHECK (own_settled_at IS NULL OR (completion_confirmed_at IS NOT NULL AND own_eligibility_outcome IS NOT NULL AND own_eligibility_outcome IN ('Eligible', 'Ineligible')))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_settlement_evidence CHECK (settlement_status IS DISTINCT FROM 'Succeeded' OR own_settled_at IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_tour_fee_cap CHECK (sun_discount_amount_total <= tour_fee_amount)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_currency CHECK (currency = 'NZD')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonblank_participant_identity_snapshot CHECK (btrim(participant_identity_snapshot) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_status_recorded_at CHECK (isfinite(status_recorded_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_actual_completed_at CHECK (isfinite(actual_completed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_actual_completed_on CHECK (isfinite(actual_completed_on))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_completion_confirmed_at CHECK (isfinite(completion_confirmed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonblank_completion_source_key CHECK (btrim(completion_source_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_bounded_completion_source_key CHECK (octet_length(completion_source_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_membership_snapshot_at CHECK (isfinite(membership_snapshot_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_own_reward_rate CHECK (own_reward_rate >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_own_qualifying_travel_days CHECK (own_qualifying_travel_days >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_own_calculated_suns CHECK (own_calculated_suns >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonblank_own_outcome_reason CHECK (btrim(own_outcome_reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonblank_own_reward_rule_version CHECK (btrim(own_reward_rule_version) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_own_settled_at CHECK (isfinite(own_settled_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_tour_fee_amount CHECK (tour_fee_amount >= 0 AND tour_fee_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_ticket_fee_amount CHECK (ticket_fee_amount >= 0 AND ticket_fee_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_cash_amount CHECK (cash_amount >= 0 AND cash_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_suns_used_total CHECK (suns_used_total >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_nonnegative_sun_discount_amount_total CHECK (sun_discount_amount_total >= 0 AND sun_discount_amount_total NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_price_snapshot_at CHECK (isfinite(price_snapshot_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT ck_booking_participants_finite_updated_at CHECK (isfinite(updated_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.booking_participants ADD CONSTRAINT fk_booking_participants_grant_owner FOREIGN KEY (snapshot_manual_grant_id, customer_id) REFERENCES public.manual_vip_grants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_participants_settlement ON public.booking_participants (settlement_status, completion_confirmed_at, id) WHERE completion_confirmed_at IS NOT NULL
SQL);
        // Standalone functions survive migrate:fresh; replacement keeps rebuilds safe.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.validate_participant_completion_date() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF NEW.actual_completed_at IS NOT NULL AND (NOT isfinite(NEW.actual_completed_at) OR NEW.actual_completed_on IS NULL OR (NEW.actual_completed_at AT TIME ZONE 'Pacific/Auckland')::date IS DISTINCT FROM NEW.actual_completed_on) THEN
        RAISE EXCEPTION 'ck_booking_participants_calendar: instant must match its Auckland date'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_booking_participants_calendar';
    END IF;
    RETURN NEW;
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_booking_participants_calendar BEFORE INSERT OR UPDATE ON public.booking_participants FOR EACH ROW EXECUTE FUNCTION public.validate_participant_completion_date()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
DROP TRIGGER trg_booking_participants_calendar ON public.booking_participants
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
DROP FUNCTION public.validate_participant_completion_date()
SQL);
        Schema::connection('pgsql')->dropIfExists('booking_participants');
    }
};
