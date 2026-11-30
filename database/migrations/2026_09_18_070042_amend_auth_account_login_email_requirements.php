<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

ALTER TABLE public.auth_accounts ALTER COLUMN email DROP NOT NULL,
 ADD CONSTRAINT ck_auth_accounts_operator_email CHECK (operator_id IS NULL OR email IS NOT NULL),
 ADD CONSTRAINT ck_auth_accounts_verified_email_present CHECK (email_verified_at IS NULL OR email IS NOT NULL);

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM public.auth_accounts WHERE email IS NULL) THEN RAISE EXCEPTION 'Refusing rollback of email-less accounts'; END IF;
END $$;
ALTER TABLE public.auth_accounts DROP CONSTRAINT ck_auth_accounts_operator_email, DROP CONSTRAINT ck_auth_accounts_verified_email_present, ALTER COLUMN email SET NOT NULL;

SQL);
    }
};
