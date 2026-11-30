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
        Schema::connection('pgsql')->create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email', 255)->primary();
            $table->string('token', 255);
            $table->timestamp('created_at', 0)->nullable();
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.password_reset_tokens RENAME CONSTRAINT password_reset_tokens_pkey TO pk_password_reset_tokens');
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('password_reset_tokens');
    }
};
