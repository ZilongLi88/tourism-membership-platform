<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->statement('ALTER TABLE public.customers ADD CONSTRAINT fk_customers_first_qualifying_verified_by FOREIGN KEY (first_qualifying_verified_by) REFERENCES public.operators (id) ON DELETE RESTRICT ON UPDATE RESTRICT');
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement('ALTER TABLE public.customers DROP CONSTRAINT fk_customers_first_qualifying_verified_by');
    }
};
