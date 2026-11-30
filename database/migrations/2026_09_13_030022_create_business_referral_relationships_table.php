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
        Schema::connection('pgsql')->create('referral_relationships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('referred_customer_id');
            $table->timestampTz('created_at', 6)->useCurrent();
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationships RENAME CONSTRAINT referral_relationships_pkey TO pk_referral_relationships
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationships ADD CONSTRAINT fk_referral_relationships_referred_customer_id FOREIGN KEY (referred_customer_id) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_relationships ADD CONSTRAINT ck_referral_relationships_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_referrals_referred ON public.referral_relationships (referred_customer_id, created_at, id)
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('referral_relationships');
    }
};
