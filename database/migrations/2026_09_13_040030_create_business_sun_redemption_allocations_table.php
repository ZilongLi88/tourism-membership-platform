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
        Schema::connection('pgsql')->create('sun_redemption_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('redemption_transaction_id');
            $table->uuid('participant_id');
            $table->integer('suns_used');
            $table->decimal('sun_value_snapshot', 12, 6);
            $table->decimal('sun_discount_amount', 14, 2);
            $table->uuid('setting_version_id');
            $table->timestampTz('allocated_at', 6);
            $table->text('allocation_source_key');
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.sun_redemption_allocations RENAME CONSTRAINT sun_redemption_allocations_pkey TO pk_sun_redemption_allocations;
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_finite_sun_value_snapshot CHECK (sun_value_snapshot NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_value_sun_value_snapshot CHECK (sun_value_snapshot > 0);
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_finite_sun_discount_amount CHECK (sun_discount_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_value_sun_discount_amount CHECK (sun_discount_amount >= 0);
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_finite_allocated_at CHECK (isfinite(allocated_at));
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_nonblank_allocation_source_key CHECK (btrim(allocation_source_key) <> '');
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_size_allocation_source_key CHECK (octet_length(allocation_source_key) <= 512);
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT uq_sun_redemption_allocations_allocation_source_key UNIQUE (allocation_source_key);
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT fk_sun_redemption_allocations_redemption_transaction_id FOREIGN KEY (redemption_transaction_id) REFERENCES public.sun_transactions (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT fk_sun_redemption_allocations_participant_id FOREIGN KEY (participant_id) REFERENCES public.booking_participants (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT fk_sun_redemption_allocations_setting_version_id FOREIGN KEY (setting_version_id) REFERENCES public.system_settings (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_quantity CHECK (suns_used > 0);
ALTER TABLE public.sun_redemption_allocations ADD CONSTRAINT ck_sun_redemption_allocations_rounding CHECK (sun_discount_amount = round(suns_used::numeric * sun_value_snapshot, 2));
CREATE INDEX ix_allocations_redemption ON public.sun_redemption_allocations (redemption_transaction_id);
CREATE INDEX ix_allocations_participant ON public.sun_redemption_allocations (participant_id);
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('sun_redemption_allocations');
    }
};
