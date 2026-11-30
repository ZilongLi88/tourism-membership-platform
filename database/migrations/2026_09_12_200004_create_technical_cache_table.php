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
        Schema::connection('pgsql')->create('cache', function (Blueprint $table) {
            $table->string('key', 255)->primary();
            $table->text('value');
            $table->bigInteger('expiration');
            $table->index('expiration', 'ix_cache_expiration');
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.cache RENAME CONSTRAINT cache_pkey TO pk_cache');
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('cache');
    }
};
