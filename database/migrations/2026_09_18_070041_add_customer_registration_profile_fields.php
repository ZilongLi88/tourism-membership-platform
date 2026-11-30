<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

ALTER TABLE public.customers
 ADD COLUMN date_of_birth date NULL,
 ADD COLUMN home_address text NULL,
 ADD COLUMN phone_verified_at timestamptz(6) NULL,
 ADD CONSTRAINT ck_customers_birth_finite CHECK (date_of_birth IS NULL OR isfinite(date_of_birth)),
 ADD CONSTRAINT ck_customers_phone_verified_finite CHECK (phone_verified_at IS NULL OR isfinite(phone_verified_at)),
 ADD CONSTRAINT ck_customers_phone_verification_destination CHECK (phone_verified_at IS NULL OR (phone IS NOT NULL AND phone ~ '^\+[1-9][0-9]{1,14}$')),
 ADD CONSTRAINT ck_customers_home_address CHECK (home_address IS NULL OR (btrim(home_address) <> '' AND char_length(home_address) <= 1000));
CREATE INDEX ix_customers_login_name_birth ON public.customers ((normalize(btrim(display_name), NFC) COLLATE "C"), date_of_birth) WHERE date_of_birth IS NOT NULL;
CREATE INDEX ix_customers_phone_present ON public.customers (phone) WHERE phone IS NOT NULL;

SQL);
    }

    public function down(): void
    {
        DB::connection('pgsql')->unprepared(<<<'SQL'

DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM public.customers WHERE date_of_birth IS NOT NULL OR home_address IS NOT NULL OR phone_verified_at IS NOT NULL) THEN
 RAISE EXCEPTION 'Refusing lossy Customer amendment rollback; use a forward correction'; END IF;
END $$;
DROP INDEX public.ix_customers_login_name_birth;
DROP INDEX public.ix_customers_phone_present;
ALTER TABLE public.customers DROP COLUMN date_of_birth, DROP COLUMN home_address, DROP COLUMN phone_verified_at;

SQL);
    }
};
