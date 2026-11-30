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
        Schema::connection('pgsql')->create('sessions', function (Blueprint $table) {
            $table->string('id', 255)->primary();
            // Laravel's handler retains user_id; it identifies an AuthAccount UUID.
            $table->uuid('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->text('payload');
            $table->bigInteger('last_activity');
            $table->index('user_id', 'ix_sessions_user_id');
            $table->index('last_activity', 'ix_sessions_last_activity');
            $table->foreign('user_id', 'fk_sessions_user_id')->references('id')->on('auth_accounts')->cascadeOnDelete()->restrictOnUpdate();
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.sessions RENAME CONSTRAINT sessions_pkey TO pk_sessions');
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('sessions');
    }
};
