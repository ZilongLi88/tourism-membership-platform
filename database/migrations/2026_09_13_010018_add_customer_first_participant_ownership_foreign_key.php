<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers ADD CONSTRAINT fk_customers_first_participant_owner FOREIGN KEY (first_qualifying_participant_id, id) REFERENCES public.booking_participants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.customers DROP CONSTRAINT fk_customers_first_participant_owner
SQL);
    }
};
