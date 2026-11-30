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
        Schema::connection('pgsql')->create('vip_activity_registrations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('activity_id');
            $table->uuid('customer_id');
            $table->text('registration_status');
            $table->timestampTz('registered_at', 6);
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->text('membership_level_snapshot')->nullable();
            $table->text('qualification_source_snapshot')->nullable();
            $table->uuid('manual_grant_id_snapshot')->nullable();
            $table->integer('qualifying_days_snapshot')->nullable();
            $table->text('qualification_rule_version')->nullable();
            $table->text('confirmation_operation_key')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.vip_activity_registrations RENAME CONSTRAINT vip_activity_registrations_pkey TO pk_vip_activity_registrations;
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_nonblank_registration_status CHECK (btrim(registration_status) <> '');
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_finite_registered_at CHECK (isfinite(registered_at));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_finite_confirmed_at CHECK (isfinite(confirmed_at));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_nonblank_membership_leve_179f138f CHECK (btrim(membership_level_snapshot) <> '');
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_nonblank_qualification_s_bba2cdec CHECK (btrim(qualification_source_snapshot) <> '');
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_nonblank_qualification_r_ced7703c CHECK (btrim(qualification_rule_version) <> '');
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_nonblank_confirmation_op_8a728183 CHECK (btrim(confirmation_operation_key) <> '');
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_size_confirmation_operation_key CHECK (octet_length(confirmation_operation_key) <= 512);
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_finite_created_at CHECK (isfinite(created_at));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_finite_updated_at CHECK (isfinite(updated_at));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT fk_vip_activity_registrations_activity_id FOREIGN KEY (activity_id) REFERENCES public.vip_activities (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT fk_vip_activity_registrations_customer_id FOREIGN KEY (customer_id) REFERENCES public.customers (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT fk_activity_registration_grant_owner FOREIGN KEY (manual_grant_id_snapshot, customer_id) REFERENCES public.manual_vip_grants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_status CHECK (registration_status IN ('Pending','Confirmed','Cancelled'));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_level CHECK (membership_level_snapshot IN ('Normal','VIP'));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_source CHECK (qualification_source_snapshot IN ('rolling','manual_grant'));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_days CHECK (qualifying_days_snapshot >= 0);
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_manual CHECK (qualification_source_snapshot IS DISTINCT FROM 'manual_grant' OR manual_grant_id_snapshot IS NOT NULL);
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT ck_vip_activity_registrations_confirmed CHECK ((registration_status <> 'Confirmed' AND confirmed_at IS NULL) OR (confirmed_at IS NOT NULL AND membership_level_snapshot IS NOT NULL AND membership_level_snapshot = 'VIP' AND qualification_source_snapshot IS NOT NULL AND qualification_rule_version IS NOT NULL AND confirmation_operation_key IS NOT NULL AND (qualification_source_snapshot <> 'rolling' OR (qualifying_days_snapshot IS NOT NULL AND qualifying_days_snapshot >= 12))));
ALTER TABLE public.vip_activity_registrations ADD CONSTRAINT uq_activity_customer UNIQUE (activity_id, customer_id);
CREATE INDEX ix_activity_registration_customer ON public.vip_activity_registrations (customer_id, registered_at DESC, id);
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('vip_activity_registrations');
    }
};
