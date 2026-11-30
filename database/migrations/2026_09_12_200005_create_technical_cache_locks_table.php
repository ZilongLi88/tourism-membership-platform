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
        Schema::connection('pgsql')->create('cache_locks', function (Blueprint $table) {
            $table->string('key', 255)->primary();
            $table->string('owner', 255);
            $table->bigInteger('expiration');
            $table->index('expiration', 'ix_cache_locks_expiration');
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.cache_locks RENAME CONSTRAINT cache_locks_pkey TO pk_cache_locks');
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('cache_locks');
    }
};
