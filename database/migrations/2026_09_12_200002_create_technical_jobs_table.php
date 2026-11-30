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
        Schema::connection('pgsql')->create('jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('queue', 255);
            $table->text('payload');
            $table->integer('attempts');
            $table->bigInteger('reserved_at')->nullable();
            $table->bigInteger('available_at');
            $table->bigInteger('created_at');
            $table->index('queue', 'ix_jobs_queue');
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.jobs RENAME CONSTRAINT jobs_pkey TO pk_jobs');
        DB::connection('pgsql')->statement('ALTER TABLE public.jobs ADD CONSTRAINT ck_jobs_attempts CHECK (attempts BETWEEN 0 AND 65535)');
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('jobs');
    }
};
