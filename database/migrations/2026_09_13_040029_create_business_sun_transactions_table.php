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
        Schema::connection('pgsql')->create('sun_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id');
            $table->text('transaction_type');
            $table->integer('signed_suns');
            $table->text('operation_key');
            $table->uuid('source_booking_id')->nullable();
            $table->uuid('source_participant_id')->nullable();
            $table->uuid('referral_reward_event_id')->nullable();
            $table->uuid('original_redemption_id')->nullable();
            $table->uuid('sun_return_id')->nullable();
            $table->uuid('correction_of_transaction_id')->nullable();
            $table->text('membership_level_snapshot')->nullable();
            $table->integer('reward_rate')->nullable();
            $table->text('reward_rule_version')->nullable();
            $table->decimal('sun_value_snapshot', 12, 6)->nullable();
            $table->decimal('nzd_amount_snapshot', 14, 2)->nullable();
            $table->uuid('setting_version_id')->nullable();
            $table->date('business_date');
            $table->timestampTz('posted_at', 6)->useCurrent();
            $table->uuid('performed_by')->nullable();
            $table->text('reason')->nullable();
            $table->text('source_key');
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.sun_transactions RENAME CONSTRAINT sun_transactions_pkey TO pk_sun_transactions;
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_nonblank_transaction_type CHECK (btrim(transaction_type) <> '');
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_nonblank_operation_key CHECK (btrim(operation_key) <> '');
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_size_operation_key CHECK (octet_length(operation_key) <= 512);
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_nonblank_membership_level_snapshot CHECK (btrim(membership_level_snapshot) <> '');
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_nonblank_reward_rule_version CHECK (btrim(reward_rule_version) <> '');
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_finite_sun_value_snapshot CHECK (sun_value_snapshot NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_value_sun_value_snapshot CHECK (sun_value_snapshot > 0);
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_finite_nzd_amount_snapshot CHECK (nzd_amount_snapshot NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_value_nzd_amount_snapshot CHECK (nzd_amount_snapshot >= 0);
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_finite_business_date CHECK (isfinite(business_date));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_finite_posted_at CHECK (isfinite(posted_at));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_nonblank_reason CHECK (btrim(reason) <> '');
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_nonblank_source_key CHECK (btrim(source_key) <> '');
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_size_source_key CHECK (octet_length(source_key) <= 512);
ALTER TABLE public.sun_transactions ADD CONSTRAINT uq_sun_transactions_source_key UNIQUE (source_key);
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_customer_id FOREIGN KEY (customer_id) REFERENCES public.customers (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_source_booking_id FOREIGN KEY (source_booking_id) REFERENCES public.bookings (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_source_participant_id FOREIGN KEY (source_participant_id) REFERENCES public.booking_participants (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_referral_reward_event_id FOREIGN KEY (referral_reward_event_id) REFERENCES public.referral_reward_events (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_original_redemption_id FOREIGN KEY (original_redemption_id) REFERENCES public.sun_transactions (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_correction_of_transaction_id FOREIGN KEY (correction_of_transaction_id) REFERENCES public.sun_transactions (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_setting_version_id FOREIGN KEY (setting_version_id) REFERENCES public.system_settings (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_performed_by FOREIGN KEY (performed_by) REFERENCES public.operators (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_sign CHECK ((transaction_type IN ('own_travel_reward','referral_travel_reward','redemption_refund') AND signed_suns > 0) OR (transaction_type = 'redemption' AND signed_suns < 0) OR (transaction_type = 'manual_adjustment' AND signed_suns <> 0));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_level CHECK (membership_level_snapshot IN ('Normal','VIP'));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_rate CHECK (reward_rate >= 0);
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_not_self CHECK (original_redemption_id IS DISTINCT FROM id AND correction_of_transaction_id IS DISTINCT FROM id);
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_transactions_source_matrix CHECK ((transaction_type = 'own_travel_reward' AND source_booking_id IS NOT NULL AND source_participant_id IS NOT NULL AND membership_level_snapshot IS NOT NULL AND reward_rate IS NOT NULL AND reward_rule_version IS NOT NULL AND referral_reward_event_id IS NULL AND original_redemption_id IS NULL AND sun_return_id IS NULL AND correction_of_transaction_id IS NULL AND sun_value_snapshot IS NULL AND nzd_amount_snapshot IS NULL AND setting_version_id IS NULL) OR
(transaction_type = 'referral_travel_reward' AND source_booking_id IS NOT NULL AND source_participant_id IS NOT NULL AND referral_reward_event_id IS NOT NULL AND membership_level_snapshot IS NOT NULL AND reward_rate IS NOT NULL AND reward_rule_version IS NOT NULL AND original_redemption_id IS NULL AND sun_return_id IS NULL AND correction_of_transaction_id IS NULL AND sun_value_snapshot IS NULL AND nzd_amount_snapshot IS NULL AND setting_version_id IS NULL) OR
(transaction_type = 'redemption' AND source_booking_id IS NOT NULL AND sun_value_snapshot IS NOT NULL AND nzd_amount_snapshot IS NOT NULL AND setting_version_id IS NOT NULL AND referral_reward_event_id IS NULL AND original_redemption_id IS NULL AND sun_return_id IS NULL AND correction_of_transaction_id IS NULL AND membership_level_snapshot IS NULL AND reward_rate IS NULL AND reward_rule_version IS NULL) OR
(transaction_type = 'redemption_refund' AND source_booking_id IS NOT NULL AND source_participant_id IS NOT NULL AND original_redemption_id IS NOT NULL AND sun_return_id IS NOT NULL AND sun_value_snapshot IS NOT NULL AND setting_version_id IS NOT NULL AND referral_reward_event_id IS NULL AND correction_of_transaction_id IS NULL AND membership_level_snapshot IS NULL AND reward_rate IS NULL AND reward_rule_version IS NULL) OR
(transaction_type = 'manual_adjustment' AND referral_reward_event_id IS NULL AND original_redemption_id IS NULL AND sun_return_id IS NULL AND membership_level_snapshot IS NULL AND reward_rate IS NULL AND reward_rule_version IS NULL AND sun_value_snapshot IS NULL AND nzd_amount_snapshot IS NULL AND setting_version_id IS NULL AND performed_by IS NOT NULL AND reason IS NOT NULL AND btrim(reason) <> ''));
ALTER TABLE public.sun_transactions ADD CONSTRAINT uq_sun_referral_event UNIQUE (referral_reward_event_id);
ALTER TABLE public.sun_transactions ADD CONSTRAINT uq_sun_return UNIQUE (sun_return_id);
CREATE UNIQUE INDEX ux_sun_own_once ON public.sun_transactions (source_participant_id) WHERE transaction_type = 'own_travel_reward';
CREATE INDEX ix_sun_customer_posted ON public.sun_transactions (customer_id, posted_at, id);
CREATE INDEX ix_sun_booking ON public.sun_transactions (source_booking_id) WHERE source_booking_id IS NOT NULL;
CREATE INDEX ix_sun_participant ON public.sun_transactions (source_participant_id) WHERE source_participant_id IS NOT NULL;
CREATE INDEX ix_sun_original_redemption ON public.sun_transactions (original_redemption_id) WHERE original_redemption_id IS NOT NULL;
CREATE INDEX ix_sun_correction ON public.sun_transactions (correction_of_transaction_id) WHERE correction_of_transaction_id IS NOT NULL;
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('sun_transactions');
    }
};
