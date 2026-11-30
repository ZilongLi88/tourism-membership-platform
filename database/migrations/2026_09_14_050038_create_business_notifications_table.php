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
        Schema::connection('pgsql')->create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->text('source_type');
            $table->uuid('source_id');
            $table->text('source_key');
            $table->uuid('recipient_customer_id');
            $table->text('notification_type');
            $table->jsonb('payload');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->text('delivery_status');
            $table->integer('attempt_count')->default(0);
            $table->timestampTz('delivered_at', 6)->nullable();
            $table->timestampTz('read_at', 6)->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('locked_at', 6)->nullable();
            $table->timestampTz('lease_expires_at', 6)->nullable();
            $table->uuid('claim_token')->nullable();
        });
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.notifications RENAME CONSTRAINT notifications_pkey TO pk_notifications;
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_nonblank_source_type CHECK (btrim(source_type) <> '');
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_nonblank_source_key CHECK (btrim(source_key) <> '');
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_size_source_key CHECK (octet_length(source_key) <= 512);
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_nonblank_notification_type CHECK (btrim(notification_type) <> '');
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_size_notification_type CHECK (octet_length(notification_type) <= 512);
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_finite_created_at CHECK (isfinite(created_at));
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_nonblank_delivery_status CHECK (btrim(delivery_status) <> '');
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_finite_delivered_at CHECK (isfinite(delivered_at));
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_finite_read_at CHECK (isfinite(read_at));
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_finite_locked_at CHECK (isfinite(locked_at));
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_finite_lease_expires_at CHECK (isfinite(lease_expires_at));
ALTER TABLE public.notifications ADD CONSTRAINT fk_notifications_recipient_customer_id FOREIGN KEY (recipient_customer_id) REFERENCES public.customers (id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_payload CHECK (jsonb_typeof(payload) = 'object');
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_attempts CHECK (attempt_count >= 0);
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_status CHECK (delivery_status IN ('Pending','Processing','Delivered','Failed'));
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_lease CHECK ((delivery_status = 'Processing' AND locked_at IS NOT NULL AND lease_expires_at IS NOT NULL AND claim_token IS NOT NULL AND lease_expires_at > locked_at) OR (delivery_status <> 'Processing' AND locked_at IS NULL AND lease_expires_at IS NULL AND claim_token IS NULL));
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_delivered CHECK (delivery_status <> 'Delivered' OR delivered_at IS NOT NULL);
ALTER TABLE public.notifications ADD CONSTRAINT ck_notifications_failed CHECK (delivery_status <> 'Failed' OR (last_error IS NOT NULL AND btrim(last_error) <> ''));
ALTER TABLE public.notifications ADD CONSTRAINT uq_notification_source_recipient_type UNIQUE (source_key, recipient_customer_id, notification_type);
CREATE INDEX ix_notifications_inbox ON public.notifications (recipient_customer_id, created_at DESC, id);
CREATE INDEX ix_notifications_pending ON public.notifications (created_at, id) WHERE delivery_status IN ('Pending','Failed');
CREATE INDEX ix_notifications_lease ON public.notifications (lease_expires_at, id) WHERE delivery_status = 'Processing';
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('notifications');
    }
};
