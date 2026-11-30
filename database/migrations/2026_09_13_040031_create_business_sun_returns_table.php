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
        Schema::connection('pgsql')->create('sun_returns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('original_allocation_id');
            $table->uuid('refund_id')->nullable();
            $table->uuid('cancellation_audit_id');
            $table->text('operation_key');
            $table->integer('return_suns');
            $table->uuid('confirmed_by');
            $table->timestampTz('confirmed_at', 6);
            $table->text('reason');
            $table->text('status');
            $table->timestampTz('executed_at', 6)->nullable();
            $table->text('failure_information')->nullable();
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.sun_returns RENAME CONSTRAINT sun_returns_pkey TO pk_sun_returns;
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_nonblank_operation_key CHECK (btrim(operation_key) <> '');
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_size_operation_key CHECK (octet_length(operation_key) <= 512);
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_finite_confirmed_at CHECK (isfinite(confirmed_at));
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_nonblank_reason CHECK (btrim(reason) <> '');
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_nonblank_status CHECK (btrim(status) <> '');
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_finite_executed_at CHECK (isfinite(executed_at));
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_nonblank_failure_information CHECK (btrim(failure_information) <> '');
ALTER TABLE public.sun_returns ADD CONSTRAINT fk_sun_returns_original_allocation_id FOREIGN KEY (original_allocation_id) REFERENCES public.sun_redemption_allocations (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_returns ADD CONSTRAINT fk_sun_returns_refund_id FOREIGN KEY (refund_id) REFERENCES public.refunds (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_returns ADD CONSTRAINT fk_sun_returns_cancellation_audit_id FOREIGN KEY (cancellation_audit_id) REFERENCES public.audit_logs (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_returns ADD CONSTRAINT fk_sun_returns_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES public.operators (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_quantity CHECK (return_suns > 0);
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_status CHECK (status IN ('Pending','Processing','Succeeded','Failed','NeedsReview'));
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_succeeded CHECK (status <> 'Succeeded' OR executed_at IS NOT NULL);
ALTER TABLE public.sun_returns ADD CONSTRAINT ck_sun_returns_failure CHECK (status NOT IN ('Failed','NeedsReview') OR (failure_information IS NOT NULL AND btrim(failure_information) <> ''));
ALTER TABLE public.sun_returns ADD CONSTRAINT uq_sun_return_operation UNIQUE (original_allocation_id, operation_key);
CREATE INDEX ix_sun_returns_status ON public.sun_returns (status, confirmed_at, id) WHERE status IN ('Pending','Processing','Failed','NeedsReview');
CREATE INDEX ix_sun_returns_refund ON public.sun_returns (refund_id) WHERE refund_id IS NOT NULL;
CREATE INDEX ix_sun_returns_audit ON public.sun_returns (cancellation_audit_id);
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('sun_returns');
    }
};
