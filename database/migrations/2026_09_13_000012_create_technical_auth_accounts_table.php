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
        Schema::connection('pgsql')->create('auth_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('customer_id')->nullable();
            $table->uuid('operator_id')->nullable();
            $table->string('email', 255);
            $table->timestampTz('email_verified_at', 6)->nullable();
            $table->string('password', 255);
            $table->string('remember_token', 100)->nullable();
            $table->timestampTz('disabled_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->unique('customer_id', 'uq_auth_accounts_customer_id');
            $table->unique('operator_id', 'uq_auth_accounts_operator_id');
            $table->unique('email', 'uq_auth_accounts_email');
            $table->foreign('customer_id', 'fk_auth_accounts_customer_id')->references('id')->on('customers')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('operator_id', 'fk_auth_accounts_operator_id')->references('id')->on('operators')->restrictOnDelete()->restrictOnUpdate();
        });
        DB::connection('pgsql')->statement('ALTER TABLE public.auth_accounts RENAME CONSTRAINT auth_accounts_pkey TO pk_auth_accounts');
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.auth_accounts
    ADD CONSTRAINT ck_auth_accounts_identity_xor CHECK ((customer_id IS NOT NULL) <> (operator_id IS NOT NULL)),
    ADD CONSTRAINT ck_auth_accounts_email_canonical CHECK (btrim(email) <> '' AND email = lower(btrim(email))),
    ADD CONSTRAINT ck_auth_accounts_password_nonblank CHECK (btrim(password) <> ''),
    ADD CONSTRAINT ck_auth_accounts_finite_email_verified_at CHECK (isfinite(email_verified_at)),
    ADD CONSTRAINT ck_auth_accounts_finite_disabled_at CHECK (isfinite(disabled_at)),
    ADD CONSTRAINT ck_auth_accounts_finite_created_at CHECK (isfinite(created_at)),
    ADD CONSTRAINT ck_auth_accounts_finite_updated_at CHECK (isfinite(updated_at))
SQL);
        // migrate:fresh drops tables/triggers but retains standalone PostgreSQL functions.
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE OR REPLACE FUNCTION public.guard_auth_account_identity() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $guard$
BEGIN
    IF NEW.customer_id IS DISTINCT FROM OLD.customer_id
       OR NEW.operator_id IS DISTINCT FROM OLD.operator_id THEN
        RAISE EXCEPTION 'ck_auth_accounts_identity_immutable: authentication account ownership is immutable'
            USING ERRCODE = '23514', CONSTRAINT = 'ck_auth_accounts_identity_immutable';
    END IF;
    RETURN NEW;
END;
$guard$
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE TRIGGER trg_auth_accounts_identity_immutable BEFORE UPDATE ON public.auth_accounts
FOR EACH ROW EXECUTE FUNCTION public.guard_auth_account_identity()
SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->statement('DROP TRIGGER trg_auth_accounts_identity_immutable ON public.auth_accounts');
        DB::connection('pgsql')->statement('DROP FUNCTION public.guard_auth_account_identity()');
        Schema::connection('pgsql')->dropIfExists('auth_accounts');
    }
};
