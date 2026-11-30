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
        Schema::connection('pgsql')->create('operators', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id')->nullable();
            $table->text('display_name');
            $table->text('role_reference');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.operators RENAME CONSTRAINT operators_pkey TO pk_operators
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.operators ADD CONSTRAINT fk_operators_customer_id FOREIGN KEY (customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.operators ADD CONSTRAINT ck_operators_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.operators ADD CONSTRAINT ck_operators_finite_updated_at CHECK (isfinite(updated_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.operators ADD CONSTRAINT ck_operators_nonblank_display_name CHECK (btrim(display_name) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.operators ADD CONSTRAINT ck_operators_nonblank_role_reference CHECK (btrim(role_reference) <> '')
SQL);
    }

    public function down(): void
    {

        Schema::connection('pgsql')->dropIfExists('operators');
    }
};
