<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        if (DB::connection('pgsql')->table('booking_participants')->where('own_reward_rule_version', 'own-daily-v1')->exists()
            || DB::connection('pgsql')->table('membership_history')->where('rule_version', 'own-daily-v1')->exists()) {
            throw new RuntimeException('Reserved daily reward version already exists; review before amendment.');
        }
        if (DB::connection('pgsql')->selectOne(<<<'SQL'
SELECT EXISTS (
 SELECT 1 FROM public.sun_transactions s JOIN public.booking_participants p ON p.id=s.source_participant_id
 WHERE s.transaction_type='own_travel_reward' AND
 (p.own_eligibility_outcome IS DISTINCT FROM 'Eligible' OR s.customer_id IS DISTINCT FROM p.customer_id
 OR s.source_booking_id IS DISTINCT FROM p.booking_id OR s.signed_suns IS DISTINCT FROM p.own_calculated_suns
 OR s.reward_rate IS DISTINCT FROM p.own_reward_rate)
 UNION ALL
 SELECT 1 FROM public.booking_participants p WHERE p.own_settled_at IS NOT NULL AND p.own_eligibility_outcome='Eligible'
 AND (SELECT count(*) FROM public.sun_transactions s WHERE s.source_participant_id=p.id AND s.transaction_type='own_travel_reward')<>1
) AS invalid
SQL)->invalid) {
            throw new RuntimeException('Inconsistent legacy Own evidence requires review before amendment.');
        }
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.sun_transactions ADD COLUMN source_travel_day_fact_id uuid, ADD COLUMN membership_history_id uuid;
ALTER TABLE public.travel_day_facts ADD CONSTRAINT uq_travel_fact_id_customer UNIQUE (id,customer_id);
ALTER TABLE public.membership_history ADD CONSTRAINT uq_membership_history_id_customer UNIQUE (id,customer_id);
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_daily_fact_owner FOREIGN KEY (source_travel_day_fact_id,customer_id) REFERENCES public.travel_day_facts(id,customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT fk_sun_daily_history_owner FOREIGN KEY (membership_history_id,customer_id) REFERENCES public.membership_history(id,customer_id) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_daily_links CHECK ((source_travel_day_fact_id IS NULL AND membership_history_id IS NULL) OR (source_travel_day_fact_id IS NOT NULL AND membership_history_id IS NOT NULL AND transaction_type='own_travel_reward'));
ALTER TABLE public.sun_transactions ADD CONSTRAINT ck_sun_daily_rate CHECK (source_travel_day_fact_id IS NULL OR (reward_rule_version IS NOT DISTINCT FROM 'own-daily-v1' AND ((membership_level_snapshot IS NOT DISTINCT FROM 'Normal' AND reward_rate IS NOT DISTINCT FROM 2) OR (membership_level_snapshot IS NOT DISTINCT FROM 'VIP' AND reward_rate IS NOT DISTINCT FROM 4)) AND signed_suns=reward_rate));
CREATE UNIQUE INDEX ux_sun_own_fact_once ON public.sun_transactions(source_travel_day_fact_id) WHERE source_travel_day_fact_id IS NOT NULL;
CREATE UNIQUE INDEX ux_sun_own_participant_day ON public.sun_transactions(source_participant_id,business_date) WHERE transaction_type='own_travel_reward' AND source_travel_day_fact_id IS NOT NULL;
CREATE INDEX ix_sun_membership_history ON public.sun_transactions(membership_history_id) WHERE membership_history_id IS NOT NULL;
ALTER TABLE public.membership_history DROP CONSTRAINT ck_membership_history_change_type;
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_change_type CHECK (change_type IN ('registration_status','level','qualification_source','daily_evaluation'));
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_daily_date CHECK (change_type<>'daily_evaluation' OR (evaluated_on IS NOT NULL AND evaluated_at IS NOT NULL AND window_end_date IS NOT NULL AND window_start_date IS NOT NULL AND evaluated_on=window_end_date AND window_start_date=(evaluated_on-interval '12 months')::date AND effective_at=(evaluated_on::timestamp AT TIME ZONE 'Pacific/Auckland') AND rule_version IS NOT DISTINCT FROM 'own-daily-v1' AND boundary_rule_version IS NOT DISTINCT FROM 'auckland-calendar-v1'));

SQL);
    }

    public function down(): void
    {
        if (DB::connection('pgsql')->table('membership_history')->where('change_type', 'daily_evaluation')->exists()
            || DB::connection('pgsql')->table('booking_participants')->where('own_reward_rule_version', 'own-daily-v1')->exists()
            || DB::connection('pgsql')->table('sun_transactions')->whereNotNull('source_travel_day_fact_id')->exists()) {
            throw new RuntimeException('Refusing populated daily reward rollback; use a forward correction.');
        }
        DB::connection('pgsql')->unprepared(<<<'SQL'
ALTER TABLE public.membership_history DROP CONSTRAINT ck_membership_history_daily_date;
ALTER TABLE public.membership_history DROP CONSTRAINT ck_membership_history_change_type;
ALTER TABLE public.membership_history ADD CONSTRAINT ck_membership_history_change_type CHECK (change_type IN ('registration_status','level','qualification_source'));
DROP INDEX public.ix_sun_membership_history;
DROP INDEX public.ux_sun_own_participant_day;
DROP INDEX public.ux_sun_own_fact_once;
ALTER TABLE public.sun_transactions DROP CONSTRAINT ck_sun_daily_rate, DROP CONSTRAINT ck_sun_daily_links, DROP CONSTRAINT fk_sun_daily_fact_owner, DROP CONSTRAINT fk_sun_daily_history_owner;
ALTER TABLE public.sun_transactions DROP COLUMN membership_history_id, DROP COLUMN source_travel_day_fact_id;
ALTER TABLE public.membership_history DROP CONSTRAINT uq_membership_history_id_customer;
ALTER TABLE public.travel_day_facts DROP CONSTRAINT uq_travel_fact_id_customer;

SQL);
    }
};
