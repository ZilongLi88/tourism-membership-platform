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
        Schema::connection('pgsql')->create('referral_reward_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('relationship_history_id');
            $table->uuid('participant_id');
            $table->uuid('referrer_customer_id_snapshot');
            $table->uuid('referred_customer_id_snapshot');
            $table->text('first_qualifying_state_snapshot');
            $table->boolean('is_first_qualifying_completion')->nullable();
            $table->text('first_completion_source_snapshot')->nullable();
            $table->text('source_key');
            $table->date('event_business_date');
            $table->timestampTz('eligibility_snapshot_at', 6);
            $table->text('registration_state_snapshot');
            $table->text('member_status_snapshot')->nullable();
            $table->text('membership_level_snapshot')->nullable();
            $table->integer('pre_event_qualifying_days')->nullable();
            $table->text('qualification_source_snapshot')->nullable();
            $table->uuid('manual_grant_id_snapshot')->nullable();
            $table->integer('qualifying_travel_days');
            $table->integer('reward_rate')->nullable();
            $table->integer('calculated_suns')->nullable();
            $table->text('eligibility_outcome');
            $table->text('bonus_day_outcome');
            $table->text('outcome_reason');
            $table->text('reward_rule_version');
            $table->text('processing_status');
            $table->timestampTz('settled_at', 6)->nullable();
            $table->text('last_error')->nullable();
        });
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events RENAME CONSTRAINT referral_reward_events_pkey TO pk_referral_reward_events
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT fk_referral_reward_events_relationship_history_id FOREIGN KEY (relationship_history_id) REFERENCES public.referral_relationship_history (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT fk_referral_reward_events_referrer_customer_id_snapshot FOREIGN KEY (referrer_customer_id_snapshot) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT fk_referral_reward_events_referred_customer_id_snapshot FOREIGN KEY (referred_customer_id_snapshot) REFERENCES public.customers (id) ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT fk_referral_reward_participant_owner FOREIGN KEY (participant_id, referred_customer_id_snapshot) REFERENCES public.booking_participants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT fk_referral_reward_grant_owner FOREIGN KEY (manual_grant_id_snapshot, referrer_customer_id_snapshot) REFERENCES public.manual_vip_grants (id, customer_id) MATCH SIMPLE ON DELETE RESTRICT ON UPDATE RESTRICT
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_first_state CHECK (first_qualifying_state_snapshot IN ('Unknown', 'NoneConfirmed', 'FirstConfirmed'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_registration CHECK (registration_state_snapshot IN ('Guest', 'Member'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_member_status CHECK (member_status_snapshot IN ('Active', 'Inactive'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_level CHECK (membership_level_snapshot IN ('Normal', 'VIP'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_qualification_source CHECK (qualification_source_snapshot IN ('rolling', 'manual_grant'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_eligibility CHECK (eligibility_outcome IN ('Eligible', 'Ineligible', 'PendingDecision'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_bonus_outcome CHECK (bonus_day_outcome IN ('Awarded', 'NotFirst', 'Ineligible', 'PendingDecision'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_processing CHECK (processing_status IN ('Pending', 'Processing', 'Succeeded', 'Failed', 'NeedsReview'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_snapshot_bundle CHECK ((registration_state_snapshot = 'Guest' AND member_status_snapshot IS NULL AND membership_level_snapshot IS NULL) OR (registration_state_snapshot = 'Member' AND member_status_snapshot IS NOT NULL AND membership_level_snapshot IS NOT NULL))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_eligible_evidence CHECK (eligibility_outcome <> 'Eligible' OR (registration_state_snapshot = 'Member' AND member_status_snapshot IS NOT NULL AND member_status_snapshot = 'Active' AND membership_level_snapshot IS NOT NULL AND reward_rate IS NOT NULL AND qualifying_travel_days > 0 AND calculated_suns IS NOT NULL AND calculated_suns > 0))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_ineligible_evidence CHECK (eligibility_outcome <> 'Ineligible' OR (calculated_suns IS NOT NULL AND calculated_suns = 0))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_awarded_evidence CHECK (bonus_day_outcome <> 'Awarded' OR (eligibility_outcome = 'Eligible' AND is_first_qualifying_completion IS TRUE))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_not_first_evidence CHECK (bonus_day_outcome <> 'NotFirst' OR is_first_qualifying_completion IS FALSE)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_unknown_first CHECK (first_qualifying_state_snapshot <> 'Unknown' OR is_first_qualifying_completion IS NOT TRUE)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_first_source CHECK (is_first_qualifying_completion IS NOT TRUE OR first_completion_source_snapshot IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_manual_grant CHECK (qualification_source_snapshot IS DISTINCT FROM 'manual_grant' OR manual_grant_id_snapshot IS NOT NULL)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_succeeded CHECK (processing_status <> 'Succeeded' OR (settled_at IS NOT NULL AND eligibility_outcome <> 'PendingDecision' AND bonus_day_outcome <> 'PendingDecision'))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonblank_first_completion_so_815ad2ad CHECK (btrim(first_completion_source_snapshot) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonblank_source_key CHECK (btrim(source_key) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_bounded_source_key CHECK (octet_length(source_key) <= 512)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_finite_event_business_date CHECK (isfinite(event_business_date))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_finite_eligibility_snapshot_at CHECK (isfinite(eligibility_snapshot_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonnegative_pre_event_qualifying_days CHECK (pre_event_qualifying_days >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonnegative_qualifying_travel_days CHECK (qualifying_travel_days >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonnegative_reward_rate CHECK (reward_rate >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonnegative_calculated_suns CHECK (calculated_suns >= 0)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonblank_outcome_reason CHECK (btrim(outcome_reason) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_nonblank_reward_rule_version CHECK (btrim(reward_rule_version) <> '')
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT ck_referral_reward_events_finite_settled_at CHECK (isfinite(settled_at))
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT uq_referral_reward_source_key UNIQUE (source_key)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
ALTER TABLE public.referral_reward_events ADD CONSTRAINT uq_referral_reward_beneficiary_trip UNIQUE (referrer_customer_id_snapshot, participant_id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_referral_reward_participant ON public.referral_reward_events (participant_id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_referral_reward_history ON public.referral_reward_events (relationship_history_id)
SQL);
        DB::connection('pgsql')->statement(<<<'SQL'
CREATE INDEX ix_referral_reward_processing ON public.referral_reward_events (processing_status, event_business_date, id) WHERE processing_status IN ('Pending','Failed','NeedsReview')
SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('referral_reward_events');
    }
};
