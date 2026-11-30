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
        Schema::connection('pgsql')->create('vip_activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('title');
            $table->text('description')->nullable();
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6)->nullable();
            $table->text('location')->nullable();
            $table->integer('capacity');
            $table->text('publication_status');
            $table->uuid('created_by');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.vip_activities RENAME CONSTRAINT vip_activities_pkey TO pk_vip_activities;
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_nonblank_title CHECK (btrim(title) <> '');
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_finite_starts_at CHECK (isfinite(starts_at));
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_finite_ends_at CHECK (isfinite(ends_at));
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_nonblank_publication_status CHECK (btrim(publication_status) <> '');
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_finite_created_at CHECK (isfinite(created_at));
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_finite_updated_at CHECK (isfinite(updated_at));
ALTER TABLE public.vip_activities ADD CONSTRAINT fk_vip_activities_created_by FOREIGN KEY (created_by) REFERENCES public.operators (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_capacity CHECK (capacity >= 0);
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_interval CHECK (ends_at >= starts_at);
ALTER TABLE public.vip_activities ADD CONSTRAINT ck_vip_activities_publication CHECK (publication_status IN ('Draft','Published','Cancelled'));
CREATE INDEX ix_activities_publication_start ON public.vip_activities (publication_status, starts_at);
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('vip_activities');
    }
};
