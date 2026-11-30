# Static physical-column expectations

Historical migration-prefix expectations; later amendments are tested separately.

### `customers`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `display_name` | `text` | No | — | Explicit value; no implicit business default |
| `phone` | `text` | Yes | — | NULL |
| `email` | `text` | Yes | — | NULL |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `registered_at` | `timestamptz(6)` | Yes | — | NULL |
| `member_status` | `text` | Yes | — | NULL |
| `registration_source` | `text` | Yes | — | NULL |
| `first_qualifying_state` | `text` | Yes | — | NULL |
| `first_qualifying_participant_id` | `uuid` | Yes | — | NULL |
| `first_qualifying_completed_at` | `timestamptz(6)` | Yes | — | NULL |
| `first_qualifying_completed_on` | `date` | Yes | — | NULL |
| `first_qualifying_source_reference` | `text` | Yes | — | NULL |
| `first_qualifying_evidence_note` | `text` | Yes | — | NULL |
| `first_qualifying_verified_by` | `uuid` | Yes | — | NULL |
| `first_qualifying_verified_at` | `timestamptz(6)` | Yes | — | NULL |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `operators`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `customer_id` | `uuid` | Yes | — | NULL |
| `display_name` | `text` | No | — | Explicit value; no implicit business default |
| `role_reference` | `text` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `membership_history`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `change_type` | `text` | No | — | Explicit value; no implicit business default |
| `old_member_status` | `text` | Yes | — | NULL |
| `new_member_status` | `text` | Yes | — | NULL |
| `old_level` | `text` | Yes | — | NULL |
| `new_level` | `text` | Yes | — | NULL |
| `effective_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `recorded_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `evaluated_on` | `date` | Yes | — | NULL |
| `evaluated_at` | `timestamptz(6)` | Yes | — | NULL |
| `window_start_date` | `date` | Yes | — | NULL |
| `window_end_date` | `date` | Yes | — | NULL |
| `actual_travel_days` | `integer` | Yes | — | NULL |
| `referral_bonus_days` | `integer` | Yes | — | NULL |
| `qualifying_days` | `integer` | Yes | — | NULL |
| `rolling_level` | `text` | Yes | — | NULL |
| `qualification_source` | `text` | Yes | — | NULL |
| `manual_grant_id` | `uuid` | Yes | — | NULL |
| `rule_version` | `text` | Yes | — | NULL |
| `boundary_rule_version` | `text` | Yes | — | NULL |
| `source_reference` | `text` | Yes | — | NULL |
| `changed_by` | `uuid` | Yes | — | NULL |
| `reason` | `text` | No | — | Explicit value; no implicit business default |
| `operation_key` | `text` | No | — | Explicit value; no implicit business default |

### `manual_vip_grants`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `granted_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `effective_from` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `expires_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `granted_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `reason` | `text` | No | — | Explicit value; no implicit business default |
| `note` | `text` | Yes | — | NULL |
| `revoked_at` | `timestamptz(6)` | Yes | — | NULL |
| `revoked_by` | `uuid` | Yes | — | NULL |
| `revocation_reason` | `text` | Yes | — | NULL |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |

### `audit_logs`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `entity_type` | `text` | No | — | Explicit value; no implicit business default |
| `entity_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `action` | `text` | No | — | Explicit value; no implicit business default |
| `before_values` | `jsonb` | Yes | — | NULL |
| `after_values` | `jsonb` | Yes | — | NULL |
| `performed_by` | `uuid` | Yes | — | NULL |
| `actor_kind` | `text` | No | — | Explicit value; no implicit business default |
| `performed_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `effective_at` | `timestamptz(6)` | Yes | — | NULL |
| `reason` | `text` | No | — | Explicit value; no implicit business default |
| `operation_key` | `text` | No | — | Explicit value; no implicit business default |

### `tours`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `title` | `text` | No | — | Explicit value; no implicit business default |
| `description` | `text` | Yes | — | NULL |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `departures`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `tour_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `starts_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `ends_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `start_date` | `date` | No | — | Explicit value; no implicit business default |
| `end_date` | `date` | No | — | Explicit value; no implicit business default |
| `capacity` | `integer` | Yes | — | NULL |
| `tour_fee_amount` | `numeric(14,2)` | Yes | — | NULL |
| `ticket_fee_amount` | `numeric(14,2)` | Yes | — | NULL |
| `status` | `text` | No | — | Explicit value; no implicit business default |
| `completed_confirmed_by` | `uuid` | Yes | — | NULL |
| `completed_confirmed_at` | `timestamptz(6)` | Yes | — | NULL |
| `completion_operation_key` | `text` | Yes | — | NULL |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `bookings`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `departure_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `booker_customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `status` | `text` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `confirmed_at` | `timestamptz(6)` | Yes | — | NULL |
| `completed_at` | `timestamptz(6)` | Yes | — | NULL |
| `cancelled_at` | `timestamptz(6)` | Yes | — | NULL |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `booking_participants`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `booking_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `participant_identity_snapshot` | `text` | No | — | Explicit value; no implicit business default |
| `travel_status` | `text` | No | — | Explicit value; no implicit business default |
| `status_recorded_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `status_recorded_by` | `uuid` | Yes | — | NULL |
| `actual_completed_at` | `timestamptz(6)` | Yes | — | NULL |
| `actual_completed_on` | `date` | Yes | — | NULL |
| `completion_confirmed_at` | `timestamptz(6)` | Yes | — | NULL |
| `completion_confirmed_by` | `uuid` | Yes | — | NULL |
| `completion_source_key` | `text` | Yes | — | NULL |
| `completion_source_note` | `text` | Yes | — | NULL |
| `registration_state_snapshot` | `text` | Yes | — | NULL |
| `member_status_snapshot` | `text` | Yes | — | NULL |
| `membership_level_snapshot` | `text` | Yes | — | NULL |
| `membership_snapshot_at` | `timestamptz(6)` | Yes | — | NULL |
| `snapshot_qualification_source` | `text` | Yes | — | NULL |
| `snapshot_manual_grant_id` | `uuid` | Yes | — | NULL |
| `own_reward_rate` | `integer` | Yes | — | NULL |
| `own_qualifying_travel_days` | `integer` | Yes | — | NULL |
| `own_calculated_suns` | `integer` | Yes | — | NULL |
| `own_eligibility_outcome` | `text` | Yes | — | NULL |
| `own_outcome_reason` | `text` | Yes | — | NULL |
| `own_reward_rule_version` | `text` | Yes | — | NULL |
| `own_settled_at` | `timestamptz(6)` | Yes | — | NULL |
| `settlement_status` | `text` | Yes | — | NULL |
| `last_settlement_error` | `text` | Yes | — | NULL |
| `tour_fee_amount` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `ticket_fee_amount` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `cash_amount` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `suns_used_total` | `integer` | No | — | Explicit value; no implicit business default |
| `sun_discount_amount_total` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `price_snapshot_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `currency` | `text` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `travel_day_facts`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `travel_date` | `date` | No | — | Explicit value; no implicit business default |
| `participant_id` | `uuid` | Yes | — | NULL |
| `source_type` | `text` | No | — | Explicit value; no implicit business default |
| `source_reference` | `text` | No | — | Explicit value; no implicit business default |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |
| `verified_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `verified_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `imported_at` | `timestamptz(6)` | Yes | — | NULL |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `source_note` | `text` | Yes | — | NULL |
| `evidence_note` | `text` | Yes | — | NULL |
| `validity_status` | `text` | No | — | Explicit value; no implicit business default |
| `correction_reference` | `text` | Yes | — | NULL |

### `referral_relationships`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `referred_customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `referral_relationship_history`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `relationship_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `version` | `integer` | No | — | Explicit value; no implicit business default |
| `old_referrer_customer_id` | `uuid` | Yes | — | NULL |
| `new_referrer_customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `relationship_status` | `text` | No | — | Explicit value; no implicit business default |
| `source_type` | `text` | No | — | Explicit value; no implicit business default |
| `source_booking_id` | `uuid` | Yes | — | NULL |
| `source_reference` | `text` | Yes | — | NULL |
| `source_note` | `text` | No | — | Explicit value; no implicit business default |
| `submitted_at` | `timestamptz(6)` | Yes | — | NULL |
| `submitted_by_customer_id` | `uuid` | Yes | — | NULL |
| `confirmed_at` | `timestamptz(6)` | Yes | — | NULL |
| `confirmed_by` | `uuid` | Yes | — | NULL |
| `effective_from` | `timestamptz(6)` | Yes | — | NULL |
| `changed_by` | `uuid` | Yes | — | NULL |
| `changed_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `reason` | `text` | No | — | Explicit value; no implicit business default |

### `referral_reward_events`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `relationship_history_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `participant_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `referrer_customer_id_snapshot` | `uuid` | No | — | Explicit value; no implicit business default |
| `referred_customer_id_snapshot` | `uuid` | No | — | Explicit value; no implicit business default |
| `first_qualifying_state_snapshot` | `text` | No | — | Explicit value; no implicit business default |
| `is_first_qualifying_completion` | `boolean` | Yes | — | NULL |
| `first_completion_source_snapshot` | `text` | Yes | — | NULL |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |
| `event_business_date` | `date` | No | — | Explicit value; no implicit business default |
| `eligibility_snapshot_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `registration_state_snapshot` | `text` | No | — | Explicit value; no implicit business default |
| `member_status_snapshot` | `text` | Yes | — | NULL |
| `membership_level_snapshot` | `text` | Yes | — | NULL |
| `pre_event_qualifying_days` | `integer` | Yes | — | NULL |
| `qualification_source_snapshot` | `text` | Yes | — | NULL |
| `manual_grant_id_snapshot` | `uuid` | Yes | — | NULL |
| `qualifying_travel_days` | `integer` | No | — | Explicit value; no implicit business default |
| `reward_rate` | `integer` | Yes | — | NULL |
| `calculated_suns` | `integer` | Yes | — | NULL |
| `eligibility_outcome` | `text` | No | — | Explicit value; no implicit business default |
| `bonus_day_outcome` | `text` | No | — | Explicit value; no implicit business default |
| `outcome_reason` | `text` | No | — | Explicit value; no implicit business default |
| `reward_rule_version` | `text` | No | — | Explicit value; no implicit business default |
| `processing_status` | `text` | No | — | Explicit value; no implicit business default |
| `settled_at` | `timestamptz(6)` | Yes | — | NULL |
| `last_error` | `text` | Yes | — | NULL |

### `referral_bonus_days`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `beneficiary_customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `referred_customer_id_snapshot` | `uuid` | No | — | Explicit value; no implicit business default |
| `relationship_history_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `referral_reward_event_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `effective_date` | `date` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `validity_status` | `text` | No | — | Explicit value; no implicit business default |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |

### `payments`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `booking_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `payer_customer_id` | `uuid` | Yes | — | NULL |
| `payer_description` | `text` | Yes | — | NULL |
| `amount_received` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `currency` | `text` | No | — | Explicit value; no implicit business default |
| `method` | `text` | Yes | — | NULL |
| `receipt_reference` | `text` | Yes | — | NULL |
| `received_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `confirmed_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `confirmed_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `operation_key` | `text` | No | — | Explicit value; no implicit business default |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |

### `refunds`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `booking_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `payment_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `participant_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `suggested_cash_refund_amount` | `numeric(14,2)` | Yes | — | NULL |
| `confirmed_cash_refund_amount` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `actual_cash_refund_amount` | `numeric(14,2)` | Yes | — | NULL |
| `confirmed_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `confirmed_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `reason` | `text` | No | — | Explicit value; no implicit business default |
| `status` | `text` | No | — | Explicit value; no implicit business default |
| `executed_at` | `timestamptz(6)` | Yes | — | NULL |
| `execution_reference` | `text` | Yes | — | NULL |
| `failure_information` | `text` | Yes | — | NULL |
| `operation_key` | `text` | No | — | Explicit value; no implicit business default |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |

### `sun_transactions`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `transaction_type` | `text` | No | — | Explicit value; no implicit business default |
| `signed_suns` | `integer` | No | — | Explicit value; no implicit business default |
| `operation_key` | `text` | No | — | Explicit value; no implicit business default |
| `source_booking_id` | `uuid` | Yes | — | NULL |
| `source_participant_id` | `uuid` | Yes | — | NULL |
| `referral_reward_event_id` | `uuid` | Yes | — | NULL |
| `original_redemption_id` | `uuid` | Yes | — | NULL |
| `sun_return_id` | `uuid` | Yes | — | NULL |
| `correction_of_transaction_id` | `uuid` | Yes | — | NULL |
| `membership_level_snapshot` | `text` | Yes | — | NULL |
| `reward_rate` | `integer` | Yes | — | NULL |
| `reward_rule_version` | `text` | Yes | — | NULL |
| `sun_value_snapshot` | `numeric(12,6)` | Yes | — | NULL |
| `nzd_amount_snapshot` | `numeric(14,2)` | Yes | — | NULL |
| `setting_version_id` | `uuid` | Yes | — | NULL |
| `business_date` | `date` | No | — | Explicit value; no implicit business default |
| `posted_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `performed_by` | `uuid` | Yes | — | NULL |
| `reason` | `text` | Yes | — | NULL |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |

### `sun_redemption_allocations`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `redemption_transaction_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `participant_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `suns_used` | `integer` | No | — | Explicit value; no implicit business default |
| `sun_value_snapshot` | `numeric(12,6)` | No | — | Explicit value; no implicit business default |
| `sun_discount_amount` | `numeric(14,2)` | No | — | Explicit value; no implicit business default |
| `setting_version_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `allocated_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `allocation_source_key` | `text` | No | — | Explicit value; no implicit business default |

### `sun_returns`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `original_allocation_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `refund_id` | `uuid` | Yes | — | NULL |
| `cancellation_audit_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `operation_key` | `text` | No | — | Explicit value; no implicit business default |
| `return_suns` | `integer` | No | — | Explicit value; no implicit business default |
| `confirmed_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `confirmed_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `reason` | `text` | No | — | Explicit value; no implicit business default |
| `status` | `text` | No | — | Explicit value; no implicit business default |
| `executed_at` | `timestamptz(6)` | Yes | — | NULL |
| `failure_information` | `text` | Yes | — | NULL |

### `vip_activities`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `title` | `text` | No | — | Explicit value; no implicit business default |
| `description` | `text` | Yes | — | NULL |
| `starts_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `ends_at` | `timestamptz(6)` | Yes | — | NULL |
| `location` | `text` | Yes | — | NULL |
| `capacity` | `integer` | No | — | Explicit value; no implicit business default |
| `publication_status` | `text` | No | — | Explicit value; no implicit business default |
| `created_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `vip_activity_registrations`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `activity_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `registration_status` | `text` | No | — | Explicit value; no implicit business default |
| `registered_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `confirmed_at` | `timestamptz(6)` | Yes | — | NULL |
| `membership_level_snapshot` | `text` | Yes | — | NULL |
| `qualification_source_snapshot` | `text` | Yes | — | NULL |
| `manual_grant_id_snapshot` | `uuid` | Yes | — | NULL |
| `qualifying_days_snapshot` | `integer` | Yes | — | NULL |
| `qualification_rule_version` | `text` | Yes | — | NULL |
| `confirmation_operation_key` | `text` | Yes | — | NULL |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `updated_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |

### `system_settings`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `setting_key` | `text` | No | — | Explicit value; no implicit business default |
| `version` | `integer` | No | — | Explicit value; no implicit business default |
| `value_type` | `text` | No | — | Explicit value; no implicit business default |
| `value` | `text` | No | — | Explicit value; no implicit business default |
| `effective_from` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `changed_by` | `uuid` | No | — | Explicit value; no implicit business default |
| `changed_at` | `timestamptz(6)` | No | — | Explicit value; no implicit business default |
| `reason` | `text` | No | — | Explicit value; no implicit business default |

### `notifications`

| Field | Type | Nullable | Note | Default |
|---|---|---|---|---|
| `id` | `uuid` | No | — | Caller-generated UUID; reuse on retry |
| `source_type` | `text` | No | — | Explicit value; no implicit business default |
| `source_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `source_key` | `text` | No | — | Explicit value; no implicit business default |
| `recipient_customer_id` | `uuid` | No | — | Explicit value; no implicit business default |
| `notification_type` | `text` | No | — | Explicit value; no implicit business default |
| `payload` | `jsonb` | No | — | Explicit value; no implicit business default |
| `created_at` | `timestamptz(6)` | No | — | now() on initial insert; see timestamp policy |
| `delivery_status` | `text` | No | — | Explicit value; no implicit business default |
| `attempt_count` | `integer` | No | — | 0 |
| `delivered_at` | `timestamptz(6)` | Yes | — | NULL |
| `read_at` | `timestamptz(6)` | Yes | — | NULL |
| `last_error` | `text` | Yes | — | NULL |
| `locked_at` | `timestamptz(6)` | Yes | — | NULL |
| `lease_expires_at` | `timestamptz(6)` | Yes | — | NULL |
| `claim_token` | `uuid` | Yes | — | NULL |

## End
