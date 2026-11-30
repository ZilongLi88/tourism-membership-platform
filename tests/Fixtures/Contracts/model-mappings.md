# Static model-mapping expectations

Cast and foreign-key contract fixtures only; no client requirements or operational report.

### 5.1. Customer → `customers`

| `string (no cast)` | `id`, `display_name`, `phone?`, `email?`, `registration_source?`, `first_qualifying_participant_id?`, `first_qualifying_source_reference?`, `first_qualifying_evidence_note?`, `first_qualifying_verified_by?` |
| `immutable_datetime` | `created_at`, `registered_at?`, `first_qualifying_completed_at?`, `first_qualifying_verified_at?`, `updated_at` |
| `MemberStatus::class` | `member_status?` |
| `FirstQualifyingState::class` | `first_qualifying_state?` |
| `immutable_date:Y-m-d` | `first_qualifying_completed_on?` |
- `firstQualifyingParticipant()` → `BookingParticipant` via `first_qualifying_participant_id`
- `firstQualifyingVerifier()` → `Operator` via `first_qualifying_verified_by`

### 5.2. Operator → `operators`

| `string (no cast)` | `id`, `customer_id?`, `display_name`, `role_reference` |
| `immutable_datetime` | `created_at`, `updated_at` |
- `customer()` → `Customer` via `customer_id`

### 5.3. MembershipHistory → `membership_history`

| `string (no cast)` | `id`, `customer_id`, `manual_grant_id?`, `rule_version?`, `boundary_rule_version?`, `source_reference?`, `changed_by?`, `reason`, `operation_key` |
| `MembershipChangeType::class` | `change_type` |
| `MemberStatus::class` | `old_member_status?`, `new_member_status?` |
| `MembershipLevel::class` | `old_level?`, `new_level?`, `rolling_level?` |
| `immutable_datetime` | `effective_at`, `recorded_at`, `evaluated_at?` |
| `immutable_date:Y-m-d` | `evaluated_on?`, `window_start_date?`, `window_end_date?` |
| `integer` | `actual_travel_days?`, `referral_bonus_days?`, `qualifying_days?` |
| `QualificationSource::class` | `qualification_source?` |
- `customer()` → `Customer` via `customer_id`
- `manualGrant()` → `ManualVipGrant` via `manual_grant_id`
- `changedBy()` → `Operator` via `changed_by`

### 5.4. ManualVipGrant → `manual_vip_grants`

| `string (no cast)` | `id`, `customer_id`, `granted_by`, `reason`, `note?`, `revoked_by?`, `revocation_reason?`, `source_key` |
| `immutable_datetime` | `granted_at`, `effective_from`, `expires_at`, `revoked_at?` |
- `customer()` → `Customer` via `customer_id`
- `grantedBy()` → `Operator` via `granted_by`
- `revokedBy()` → `Operator` via `revoked_by`

### 5.5. AuditLog → `audit_logs`

| `string (no cast)` | `id`, `entity_type`, `entity_id`, `action`, `performed_by?`, `reason`, `operation_key` |
| `object` | `before_values?`, `after_values?` |
| `AuditActorKind::class` | `actor_kind` |
| `immutable_datetime` | `performed_at`, `effective_at?` |
- `performedBy()` → `Operator` via `performed_by`

### 5.6. Tour → `tours`

| `string (no cast)` | `id`, `title`, `description?` |
| `immutable_datetime` | `created_at`, `updated_at` |

### 5.7. Departure → `departures`

| `string (no cast)` | `id`, `tour_id`, `completed_confirmed_by?`, `completion_operation_key?` |
| `immutable_datetime` | `starts_at`, `ends_at`, `completed_confirmed_at?`, `created_at`, `updated_at` |
| `immutable_date:Y-m-d` | `start_date`, `end_date` |
| `integer` | `capacity?` |
| `decimal:2` | `tour_fee_amount?`, `ticket_fee_amount?` |
| `DepartureStatus::class` | `status` |
- `tour()` → `Tour` via `tour_id`
- `completionConfirmer()` → `Operator` via `completed_confirmed_by`

### 5.8. Booking → `bookings`

| `string (no cast)` | `id`, `departure_id`, `booker_customer_id` |
| `BookingStatus::class` | `status` |
| `immutable_datetime` | `created_at`, `confirmed_at?`, `completed_at?`, `cancelled_at?`, `updated_at` |
- `departure()` → `Departure` via `departure_id`
- `booker()` → `Customer` via `booker_customer_id`

### 5.9. BookingParticipant → `booking_participants`

| `string (no cast)` | `id`, `booking_id`, `customer_id`, `participant_identity_snapshot`, `status_recorded_by?`, `completion_confirmed_by?`, `completion_source_key?`, `completion_source_note?`, `snapshot_manual_grant_id?`, `own_outcome_reason?`, `own_reward_rule_version?`, `last_settlement_error?`, `currency` |
| `ParticipantTravelStatus::class` | `travel_status` |
| `immutable_datetime` | `status_recorded_at`, `actual_completed_at?`, `completion_confirmed_at?`, `membership_snapshot_at?`, `own_settled_at?`, `price_snapshot_at`, `created_at`, `updated_at` |
| `immutable_date:Y-m-d` | `actual_completed_on?` |
| `RegistrationState::class` | `registration_state_snapshot?` |
| `MemberStatus::class` | `member_status_snapshot?` |
| `MembershipLevel::class` | `membership_level_snapshot?` |
| `QualificationSource::class` | `snapshot_qualification_source?` |
| `integer` | `own_reward_rate?`, `own_qualifying_travel_days?`, `own_calculated_suns?`, `suns_used_total` |
| `EligibilityOutcome::class` | `own_eligibility_outcome?` |
| `SettlementStatus::class` | `settlement_status?` |
| `decimal:2` | `tour_fee_amount`, `ticket_fee_amount`, `cash_amount`, `sun_discount_amount_total` |
- `booking()` → `Booking` via `booking_id`
- `customer()` → `Customer` via `customer_id`
- `statusRecorder()` → `Operator` via `status_recorded_by`
- `completionConfirmer()` → `Operator` via `completion_confirmed_by`
- `snapshotManualGrant()` → `ManualVipGrant` via `snapshot_manual_grant_id`

### 5.10. TravelDayFact → `travel_day_facts`

| `string (no cast)` | `id`, `customer_id`, `participant_id?`, `source_reference`, `source_key`, `verified_by`, `source_note?`, `evidence_note?`, `correction_reference?` |
| `immutable_date:Y-m-d` | `travel_date` |
| `TravelSourceType::class` | `source_type` |
| `immutable_datetime` | `verified_at`, `imported_at?`, `created_at` |
| `ValidityStatus::class` | `validity_status` |
- `customer()` → `Customer` via `customer_id`
- `participant()` → `BookingParticipant` via `participant_id`
- `verifiedBy()` → `Operator` via `verified_by`

### 5.11. ReferralRelationship → `referral_relationships`

| `string (no cast)` | `id`, `referred_customer_id` |
| `immutable_datetime` | `created_at` |
- `referredCustomer()` → `Customer` via `referred_customer_id`

### 5.12. ReferralRelationshipHistory → `referral_relationship_history`

| `string (no cast)` | `id`, `relationship_id`, `old_referrer_customer_id?`, `new_referrer_customer_id`, `source_booking_id?`, `source_reference?`, `source_note`, `submitted_by_customer_id?`, `confirmed_by?`, `changed_by?`, `reason` |
| `integer` | `version` |
| `ReferralRelationshipStatus::class` | `relationship_status` |
| `ReferralSourceType::class` | `source_type` |
| `immutable_datetime` | `submitted_at?`, `confirmed_at?`, `effective_from?`, `changed_at` |
- `relationship()` → `ReferralRelationship` via `relationship_id`
- `oldReferrer()` → `Customer` via `old_referrer_customer_id`
- `newReferrer()` → `Customer` via `new_referrer_customer_id`
- `sourceBooking()` → `Booking` via `source_booking_id`
- `submittedByCustomer()` → `Customer` via `submitted_by_customer_id`
- `confirmedBy()` → `Operator` via `confirmed_by`
- `changedBy()` → `Operator` via `changed_by`

### 5.13. ReferralRewardEvent → `referral_reward_events`

| `string (no cast)` | `id`, `relationship_history_id`, `participant_id`, `referrer_customer_id_snapshot`, `referred_customer_id_snapshot`, `first_completion_source_snapshot?`, `source_key`, `manual_grant_id_snapshot?`, `outcome_reason`, `reward_rule_version`, `last_error?` |
| `FirstQualifyingState::class` | `first_qualifying_state_snapshot` |
| `boolean` | `is_first_qualifying_completion?` |
| `immutable_date:Y-m-d` | `event_business_date` |
| `immutable_datetime` | `eligibility_snapshot_at`, `settled_at?` |
| `RegistrationState::class` | `registration_state_snapshot` |
| `MemberStatus::class` | `member_status_snapshot?` |
| `MembershipLevel::class` | `membership_level_snapshot?` |
| `integer` | `pre_event_qualifying_days?`, `qualifying_travel_days`, `reward_rate?`, `calculated_suns?` |
| `QualificationSource::class` | `qualification_source_snapshot?` |
| `EligibilityOutcome::class` | `eligibility_outcome` |
| `BonusDayOutcome::class` | `bonus_day_outcome` |
| `ProcessingStatus::class` | `processing_status` |
- `relationshipHistory()` → `ReferralRelationshipHistory` via `relationship_history_id`
- `participant()` → `BookingParticipant` via `participant_id`
- `referrer()` → `Customer` via `referrer_customer_id_snapshot`
- `referredCustomer()` → `Customer` via `referred_customer_id_snapshot`
- `snapshotManualGrant()` → `ManualVipGrant` via `manual_grant_id_snapshot`

### 5.14. ReferralBonusDay → `referral_bonus_days`

| `string (no cast)` | `id`, `beneficiary_customer_id`, `referred_customer_id_snapshot`, `relationship_history_id`, `referral_reward_event_id`, `source_key` |
| `immutable_date:Y-m-d` | `effective_date` |
| `immutable_datetime` | `created_at` |
| `ValidityStatus::class` | `validity_status` |
- `beneficiary()` → `Customer` via `beneficiary_customer_id`
- `referredCustomer()` → `Customer` via `referred_customer_id_snapshot`
- `relationshipHistory()` → `ReferralRelationshipHistory` via `relationship_history_id`
- `referralRewardEvent()` → `ReferralRewardEvent` via `referral_reward_event_id`

### 5.15. Payment → `payments`

| `string (no cast)` | `id`, `booking_id`, `payer_customer_id?`, `payer_description?`, `currency`, `method?`, `receipt_reference?`, `confirmed_by`, `operation_key`, `source_key` |
| `decimal:2` | `amount_received` |
| `immutable_datetime` | `received_at`, `confirmed_at` |
- `booking()` → `Booking` via `booking_id`
- `payer()` → `Customer` via `payer_customer_id`
- `confirmedBy()` → `Operator` via `confirmed_by`

### 5.16. Refund → `refunds`

| `string (no cast)` | `id`, `booking_id`, `payment_id`, `participant_id`, `confirmed_by`, `reason`, `execution_reference?`, `failure_information?`, `operation_key`, `source_key` |
| `decimal:2` | `suggested_cash_refund_amount?`, `confirmed_cash_refund_amount`, `actual_cash_refund_amount?` |
| `immutable_datetime` | `confirmed_at`, `executed_at?` |
| `ProcessingStatus::class` | `status` |
- `booking()` → `Booking` via `booking_id`
- `payment()` → `Payment` via `payment_id`
- `participant()` → `BookingParticipant` via `participant_id`
- `confirmedBy()` → `Operator` via `confirmed_by`

### 5.17. SunTransaction → `sun_transactions`

| `string (no cast)` | `id`, `customer_id`, `operation_key`, `source_booking_id?`, `source_participant_id?`, `referral_reward_event_id?`, `original_redemption_id?`, `sun_return_id?`, `correction_of_transaction_id?`, `reward_rule_version?`, `setting_version_id?`, `performed_by?`, `reason?`, `source_key` |
| `SunTransactionType::class` | `transaction_type` |
| `integer` | `signed_suns`, `reward_rate?` |
| `MembershipLevel::class` | `membership_level_snapshot?` |
| `decimal:6` | `sun_value_snapshot?` |
| `decimal:2` | `nzd_amount_snapshot?` |
| `immutable_date:Y-m-d` | `business_date` |
| `immutable_datetime` | `posted_at` |
- `customer()` → `Customer` via `customer_id`
- `sourceBooking()` → `Booking` via `source_booking_id`
- `sourceParticipant()` → `BookingParticipant` via `source_participant_id`
- `referralRewardEvent()` → `ReferralRewardEvent` via `referral_reward_event_id`
- `originalRedemption()` → `SunTransaction` via `original_redemption_id`
- `sunReturn()` → `SunReturn` via `sun_return_id`
- `correctedTransaction()` → `SunTransaction` via `correction_of_transaction_id`
- `settingVersion()` → `SystemSetting` via `setting_version_id`
- `performedBy()` → `Operator` via `performed_by`

### 5.18. SunRedemptionAllocation → `sun_redemption_allocations`

| `string (no cast)` | `id`, `redemption_transaction_id`, `participant_id`, `setting_version_id`, `allocation_source_key` |
| `integer` | `suns_used` |
| `decimal:6` | `sun_value_snapshot` |
| `decimal:2` | `sun_discount_amount` |
| `immutable_datetime` | `allocated_at` |
- `redemptionTransaction()` → `SunTransaction` via `redemption_transaction_id`
- `participant()` → `BookingParticipant` via `participant_id`
- `settingVersion()` → `SystemSetting` via `setting_version_id`

### 5.19. SunReturn → `sun_returns`

| `string (no cast)` | `id`, `original_allocation_id`, `refund_id?`, `cancellation_audit_id`, `operation_key`, `confirmed_by`, `reason`, `failure_information?` |
| `integer` | `return_suns` |
| `immutable_datetime` | `confirmed_at`, `executed_at?` |
| `ProcessingStatus::class` | `status` |
- `originalAllocation()` → `SunRedemptionAllocation` via `original_allocation_id`
- `refund()` → `Refund` via `refund_id`
- `cancellationAudit()` → `AuditLog` via `cancellation_audit_id`
- `confirmedBy()` → `Operator` via `confirmed_by`

### 5.20. VipActivity → `vip_activities`

| `string (no cast)` | `id`, `title`, `description?`, `location?`, `created_by` |
| `immutable_datetime` | `starts_at`, `ends_at?`, `created_at`, `updated_at` |
| `integer` | `capacity` |
| `ActivityPublicationStatus::class` | `publication_status` |
- `createdBy()` → `Operator` via `created_by`

### 5.21. VipActivityRegistration → `vip_activity_registrations`

| `string (no cast)` | `id`, `activity_id`, `customer_id`, `manual_grant_id_snapshot?`, `qualification_rule_version?`, `confirmation_operation_key?` |
| `ActivityRegistrationStatus::class` | `registration_status` |
| `immutable_datetime` | `registered_at`, `confirmed_at?`, `created_at`, `updated_at` |
| `MembershipLevel::class` | `membership_level_snapshot?` |
| `QualificationSource::class` | `qualification_source_snapshot?` |
| `integer` | `qualifying_days_snapshot?` |
- `activity()` → `VipActivity` via `activity_id`
- `customer()` → `Customer` via `customer_id`
- `snapshotManualGrant()` → `ManualVipGrant` via `manual_grant_id_snapshot`

### 5.22. SystemSetting → `system_settings`

| `string (no cast)` | `id`, `setting_key`, `value`, `changed_by`, `reason` |
| `integer` | `version` |
| `SettingValueType::class` | `value_type` |
| `immutable_datetime` | `effective_from`, `changed_at` |
- `changedBy()` → `Operator` via `changed_by`

### 5.23. NotificationRecord → `notifications`

| `string (no cast)` | `id`, `source_type`, `source_id`, `source_key`, `recipient_customer_id`, `notification_type`, `last_error?`, `claim_token?` |
| `object` | `payload` |
| `immutable_datetime` | `created_at`, `delivered_at?`, `read_at?`, `locked_at?`, `lease_expires_at?` |
| `NotificationDeliveryStatus::class` | `delivery_status` |
| `integer` | `attempt_count` |
- `recipient()` → `Customer` via `recipient_customer_id`

## End
