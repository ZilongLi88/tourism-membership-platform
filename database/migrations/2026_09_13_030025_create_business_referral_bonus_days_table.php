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
        Schema::connection('pgsql')->create('referral_bonus_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('beneficiary_customer_id');
            $table->uuid('referred_customer_id_snapshot');
            $table->uuid('relationship_history_id');
            $table->uuid('referral_reward_event_id');
            $table->date('effective_date');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->text('validity_status');
            $table->text('source_key');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days RENAME CONSTRAINT referral_bonus_days_pkey TO pk_referral_bonus_days
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT fk_referral_bonus_days_beneficiary_customer_id FOREIGN KEY (beneficiary_customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT fk_referral_bonus_days_referred_customer_id_snapshot FOREIGN KEY (referred_customer_id_snapshot) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT fk_referral_bonus_days_relationship_history_id FOREIGN KEY (relationship_history_id) REFERENCES public.referral_relationship_history (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT fk_referral_bonus_days_referral_reward_event_id FOREIGN KEY (referral_reward_event_id) REFERENCES public.referral_reward_events (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT ck_referral_bonus_days_validity CHECK (validity_status IN ('Valid', 'Invalid'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT ck_referral_bonus_days_finite_effective_date CHECK (isfinite(effective_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT ck_referral_bonus_days_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT ck_referral_bonus_days_nonblank_source_key CHECK (btrim(source_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT ck_referral_bonus_days_bounded_source_key CHECK (octet_length(source_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT uq_referral_bonus_source_key UNIQUE (source_key)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_bonus_days ADD CONSTRAINT uq_referral_bonus_reward_event UNIQUE (referral_reward_event_id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_bonus_beneficiary_valid_date ON public.referral_bonus_days (beneficiary_customer_id, effective_date, id) WHERE validity_status = 'Valid'
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_bonus_valid_date ON public.referral_bonus_days (effective_date, beneficiary_customer_id) WHERE validity_status = 'Valid'
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_bonus_history ON public.referral_bonus_days (relationship_history_id)
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('referral_bonus_days');
    }
};
