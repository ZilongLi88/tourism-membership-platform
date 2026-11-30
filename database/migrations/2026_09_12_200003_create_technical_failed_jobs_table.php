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
        Schema::connection('pgsql')->create('failed_jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('uuid', 255)->unique('uq_failed_jobs_uuid');
            $table->text('connection');
            $table->text('queue');
            $table->text('payload');
            $table->text('exception');
            $table->timestamp('failed_at', 0)->useCurrent();
            $table->index(['connection', 'queue', 'failed_at'], 'ix_failed_jobs_connection_queue_time');
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.failed_jobs RENAME CONSTRAINT failed_jobs_pkey TO pk_failed_jobs');
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('failed_jobs');
    }
};
