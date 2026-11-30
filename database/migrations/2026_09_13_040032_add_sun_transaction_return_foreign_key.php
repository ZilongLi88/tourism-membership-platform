<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_transactions_sun_return_id FOREIGN KEY (sun_return_id) REFERENCES public.sun_returns (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.sun_transactions DROP CONSTRAINT fk_sun_transactions_sun_return_id;
SQL);
    }
};
