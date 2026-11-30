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
        Schema::connection('pgsql')->create('bookings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('departure_id');
            $table->uuid('booker_customer_id');
            $table->text('status');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->foreign('departure_id', 'fk_bookings_departure_id')->references('id')->on('departures')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('booker_customer_id', 'fk_bookings_booker_customer_id')->references('id')->on('customers')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['departure_id', 'status'], 'ix_bookings_departure_status');
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings RENAME CONSTRAINT bookings_pkey TO pk_bookings
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_status CHECK (status IN ('Pending', 'Confirmed', 'Completed', 'Cancelled'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_state_evidence CHECK ((status <> 'Confirmed' OR confirmed_at IS NOT NULL) AND (status <> 'Completed' OR completed_at IS NOT NULL) AND (status <> 'Cancelled' OR cancelled_at IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_finite_confirmed_at CHECK (isfinite(confirmed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_finite_completed_at CHECK (isfinite(completed_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_finite_cancelled_at CHECK (isfinite(cancelled_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.bookings ADD CONSTRAINT ck_bookings_finite_updated_at CHECK (isfinite(updated_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_bookings_booker_created ON public.bookings (booker_customer_id, created_at DESC, id)
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('bookings');
    }
};
