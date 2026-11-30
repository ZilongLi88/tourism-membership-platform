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
        Schema::connection('pgsql')->create('tours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('title');
            $table->text('description')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.tours RENAME CONSTRAINT tours_pkey TO pk_tours
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.tours ADD CONSTRAINT ck_tours_title_nonblank CHECK (btrim(title) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.tours ADD CONSTRAINT ck_tours_finite_created_at CHECK (isfinite(created_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.tours ADD CONSTRAINT ck_tours_finite_updated_at CHECK (isfinite(updated_at))
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('tours');
    }
};
