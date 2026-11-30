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
        Schema::connection('pgsql')->create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('booking_id');
            $table->uuid('payer_customer_id')->nullable();
            $table->text('payer_description')->nullable();
            $table->decimal('amount_received', 14, 2);
            $table->text('currency');
            $table->text('method')->nullable();
            $table->text('receipt_reference')->nullable();
            $table->timestampTz('received_at', 6);
            $table->uuid('confirmed_by');
            $table->timestampTz('confirmed_at', 6);
            $table->text('operation_key');
            $table->text('source_key');
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.payments RENAME CONSTRAINT payments_pkey TO pk_payments;
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_nonblank_payer_description CHECK (btrim(payer_description) <> '');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_finite_amount_received CHECK (amount_received NOT IN ('NaN'::numeric, 'Infinity'::numeric, '-Infinity'::numeric));
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_value_amount_received CHECK (amount_received >= 0);
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_nonblank_currency CHECK (btrim(currency) <> '');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_nonblank_method CHECK (btrim(method) <> '');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_nonblank_receipt_reference CHECK (btrim(receipt_reference) <> '');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_size_receipt_reference CHECK (octet_length(receipt_reference) <= 512);
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_finite_received_at CHECK (isfinite(received_at));
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_finite_confirmed_at CHECK (isfinite(confirmed_at));
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_nonblank_operation_key CHECK (btrim(operation_key) <> '');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_size_operation_key CHECK (octet_length(operation_key) <= 512);
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_nonblank_source_key CHECK (btrim(source_key) <> '');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_size_source_key CHECK (octet_length(source_key) <= 512);
ALTER TABLE public.payments ADD CONSTRAINT uq_payments_source_key UNIQUE (source_key);
ALTER TABLE public.payments ADD CONSTRAINT fk_payments_booking_id FOREIGN KEY (booking_id) REFERENCES public.bookings (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.payments ADD CONSTRAINT fk_payments_payer_customer_id FOREIGN KEY (payer_customer_id) REFERENCES public.customers (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.payments ADD CONSTRAINT fk_payments_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES public.operators (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_positive CHECK (amount_received > 0);
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_currency CHECK (currency = 'NZD');
ALTER TABLE public.payments ADD CONSTRAINT ck_payments_payer CHECK (payer_customer_id IS NOT NULL OR (payer_description IS NOT NULL AND btrim(payer_description) <> ''));
ALTER TABLE public.payments ADD CONSTRAINT uq_payments_booking UNIQUE (id, booking_id);
CREATE INDEX ix_payments_booking_received ON public.payments (booking_id, received_at, id);
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('payments');
    }
};
