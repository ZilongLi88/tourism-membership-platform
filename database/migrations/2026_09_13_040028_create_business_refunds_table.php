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
        Schema::connection('pgsql')->create('refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('booking_id');
            $table->uuid('payment_id');
            $table->uuid('participant_id');
            $table->decimal('suggested_cash_refund_amount', 14, 2)->nullable();
            $table->decimal('confirmed_cash_refund_amount', 14, 2);
            $table->decimal('actual_cash_refund_amount', 14, 2)->nullable();
            $table->uuid('confirmed_by');
            $table->timestampTz('confirmed_at', 6);
            $table->text('reason');
            $table->text('status');
            $table->timestampTz('executed_at', 6)->nullable();
            $table->text('execution_reference')->nullable();
            $table->text('failure_information')->nullable();
            $table->text('operation_key');
            $table->text('source_key');
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.refunds RENAME CONSTRAINT refunds_pkey TO pk_refunds;
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_finite_suggested_cash_refund_amount CHECK (suggested_cash_refund_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_value_suggested_cash_refund_amount CHECK (suggested_cash_refund_amount >= 0);
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_finite_confirmed_cash_refund_amount CHECK (confirmed_cash_refund_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_value_confirmed_cash_refund_amount CHECK (confirmed_cash_refund_amount >= 0);
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_finite_actual_cash_refund_amount CHECK (actual_cash_refund_amount NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_value_actual_cash_refund_amount CHECK (actual_cash_refund_amount >= 0);
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_finite_confirmed_at CHECK (isfinite(confirmed_at));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_nonblank_reason CHECK (btrim(reason) <> '');
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_nonblank_status CHECK (btrim(status) <> '');
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_finite_executed_at CHECK (isfinite(executed_at));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_nonblank_execution_reference CHECK (btrim(execution_reference) <> '');
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_size_execution_reference CHECK (octet_length(execution_reference) <= 512);
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_nonblank_failure_information CHECK (btrim(failure_information) <> '');
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_nonblank_operation_key CHECK (btrim(operation_key) <> '');
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_size_operation_key CHECK (octet_length(operation_key) <= 512);
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_nonblank_source_key CHECK (btrim(source_key) <> '');
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_size_source_key CHECK (octet_length(source_key) <= 512);
ALTER TABLE public.refunds ADD CONSTRAINT uq_refunds_source_key UNIQUE (source_key);
ALTER TABLE public.refunds ADD CONSTRAINT fk_refunds_booking_id FOREIGN KEY (booking_id) REFERENCES public.bookings (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.refunds ADD CONSTRAINT fk_refunds_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES public.operators (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.refunds ADD CONSTRAINT fk_refunds_payment_booking FOREIGN KEY (payment_id, booking_id) REFERENCES public.payments (id, booking_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.refunds ADD CONSTRAINT fk_refunds_participant_booking FOREIGN KEY (participant_id, booking_id) REFERENCES public.booking_participants (id, booking_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_status CHECK (status IN ('Pending','Processing','Succeeded','Failed','NeedsReview'));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_succeeded CHECK (status <> 'Succeeded' OR (actual_cash_refund_amount IS NOT NULL AND executed_at IS NOT NULL AND execution_reference IS NOT NULL AND btrim(execution_reference) <> ''));
ALTER TABLE public.refunds ADD CONSTRAINT ck_refunds_failure CHECK (status NOT IN ('Failed','NeedsReview') OR (failure_information IS NOT NULL AND btrim(failure_information) <> ''));
CREATE INDEX ix_refunds_payment_status ON public.refunds (payment_id, status);
CREATE INDEX ix_refunds_participant ON public.refunds (participant_id);
CREATE INDEX ix_refunds_booking ON public.refunds (booking_id, confirmed_at);
CREATE INDEX ix_refunds_operation ON public.refunds (operation_key);
CREATE INDEX ix_refunds_processing ON public.refunds (status, confirmed_at, id) WHERE status IN ('Pending','Processing','Failed','NeedsReview');
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('refunds');
    }
};
