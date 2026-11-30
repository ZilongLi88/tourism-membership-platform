<?php

namespace App\Support\Application;

use App\Support\Application\Authentication\InvalidCustomerLogin;
use App\Support\Application\Authentication\InvalidOperatorLogin;
use App\Support\Services\ApplicationError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ErrorOutcomes
{
    private const REVIEW = [
        'activity_publication_requires_review', 'activity_rescheduling_requires_review',
        'cancellation_evidence_requires_review', 'existing_settlement_requires_review',
        'financial_source_requires_review', 'first_chronology_requires_review', 'guest_link_requires_review',
        'historical_evaluation_requires_review', 'identity_requires_review',
        'late_activity_admission_requires_review', 'late_referral_attribution_requires_review',
        'membership_evidence_requires_review', 'operation_evidence_requires_review', 'own_eligibility_requires_review',
        'prior_completion_requires_review', 'receipt_source_requires_review', 'referral_activation_requires_review',
        'referral_attribution_requires_review', 'referral_authority_requires_review', 'referral_continuity_requires_review',
        'referral_effective_evidence_requires_review', 'referral_eligibility_requires_review', 'referral_event_order_requires_review',
        'referral_first_requires_review', 'referral_history_requires_review', 'referral_settlement_requires_review',
        'referral_travel_requires_review', 'refund_authorization_requires_review', 'registration_evidence_requires_review',
        'registration_requires_review', 'registration_state_requires_review', 'sun_source_requires_review',
        'travel_evidence_changed_requires_review', 'travel_evidence_requires_review', 'travel_ownership_requires_review',
        'trip_start_requires_review',
    ];

    private const REFUSAL = [
        'invalid_trip_start_evidence', 'incomplete_departure_pricing', 'missing_effective_vip_discount',
        'setting_effective_time_conflict', 'initial_value_requires_baseline', 'historical_source_conflict',
        'participant_ownership_conflict', 'travel_fact_conflict',
        'activity_cancellation_cutoff', 'activity_catalog_conflict', 'activity_full', 'activity_not_accepting_registrations',
        'activity_vip_required', 'capacity_below_confirmed_places', 'capacity_below_reservations',
        'contradictory_finalization_evidence', 'contradictory_settlement_evidence', 'contradictory_travel_evidence',
        'departure_full', 'departure_not_bookable', 'grant_not_expired', 'guest_approval_expired',
        'insufficient_suns', 'invalid_activity_state', 'invalid_booking_state', 'invalid_departure_state',
        'invalid_departure_finalization', 'invalid_participant_state', 'new_booking_context_required',
        'invalid_execution_chronology', 'execution_identity_conflict', 'refund_ownership_conflict',
        'ordinary_refund_not_authorized', 'registered_active_customer_required', 'refund_exceeds_receipt',
        'sun_return_exceeds_allocation', 'tour_fee_exceeded', 'unconfirmed_booking',
        'unconfirmed_settlement_evidence', 'unconfirmed_travel_context',
        'notification_attempts_exhausted', 'notification_claim_expired', 'notification_claim_invalid', 'notification_not_claimable',
    ];

    public function from(Throwable $error): ApplicationOutcome
    {
        if ($error instanceof InvalidOperatorLogin || $error instanceof InvalidCustomerLogin) {
            return new ApplicationOutcome('invalid_credentials', '无法登录，请检查登录信息。', 422);
        }
        if ($error instanceof ValidationException) {
            return new ApplicationOutcome('validation_failed', 'Please check the submitted fields.', 422);
        }
        if ($error instanceof AuthenticationException) {
            return $this->status(401);
        }
        if ($error instanceof AuthorizationException) {
            return $this->status($error->status() === 404 ? 404 : 403);
        }
        if ($error instanceof ModelNotFoundException) {
            return $this->status(404);
        }
        if ($error instanceof TokenMismatchException) {
            return $this->status(419);
        }
        if ($error instanceof HttpExceptionInterface) {
            return $this->status($error->getStatusCode());
        }
        if ($error instanceof PDOException && in_array($error->errorInfo[0] ?? (string) $error->getCode(), ['40001', '40P01', '08000', '08001', '08003', '08006', '57P01', '57P03'], true)) {
            return new ApplicationOutcome('temporarily_unavailable', 'The request could not complete. Retry with the same form intent.', 503, true);
        }
        if ($error instanceof ApplicationError) {
            return $this->domain($error->reasonCode);
        }

        return $this->status(500);
    }

    /** Explicit adapter for a service result already persisted as NeedsReview, not a new mutation. */
    public function reviewRequired(): ApplicationOutcome
    {
        return new ApplicationOutcome('review_required', 'This action requires manual review.', 409);
    }

    private function domain(string $reason): ApplicationOutcome
    {
        if (in_array($reason, self::REVIEW, true)) {
            return $this->reviewRequired();
        }
        if (in_array($reason, self::REFUSAL, true)) {
            return new ApplicationOutcome('business_rule_refused', 'This action is not available in the current state.', 409);
        }

        return match ($reason) {
            'pricing_review_changed' => new ApplicationOutcome('pricing_review_changed', 'Pricing changed since review. Review the updated price before booking.', 409),
            'invalid_authentication_proof' => new ApplicationOutcome('verification_failed', 'Verification could not be completed. Check the code or restart verification.', 409),
            'invalid_guest_approval' => $this->reviewRequired(),
            'authentication_required' => $this->status(401),
            'forbidden' => $this->status(403),
            'record_not_found', 'booking_not_accessible', 'booking_not_found', 'customer_not_found',
            'departure_not_found', 'activity_not_found', 'registration_not_found', 'payment_not_found',
            'refund_not_found', 'grant_not_found', 'travel_fact_not_found' => $this->status(404),
            'idempotency_conflict' => new ApplicationOutcome('idempotency_conflict', 'This form was already used for a different request. Check its outcome before starting another action.', 409),
            'policy_pending', 'notification_policy_disabled' => new ApplicationOutcome('policy_unavailable', 'This action is not currently authorized.', 409),
            'positive_capacity_required', 'positive_capacity_draft_required', 'invalid_activity_capacity',
            'invalid_travel_chronology', 'future_travel_fact', 'future_receipt' => new ApplicationOutcome('business_rule_refused', 'The submitted values cannot be used for this action.', 422),
            default => $this->status(500),
        };
    }

    private function status(int $status): ApplicationOutcome
    {
        return match ($status) {
            400 => new ApplicationOutcome('invalid_request', 'The request could not be accepted.', 400),
            401 => new ApplicationOutcome('authentication_required', 'Please sign in to continue.', 401),
            403 => new ApplicationOutcome('forbidden', 'You cannot perform this action.', 403),
            404 => new ApplicationOutcome('not_found', 'The requested resource is unavailable.', 404),
            405 => new ApplicationOutcome('method_not_allowed', 'This request method is unavailable.', 405),
            419 => new ApplicationOutcome('session_expired', 'Your session expired. Refresh before continuing.', 419),
            429 => new ApplicationOutcome('too_many_requests', 'Too many requests. Please try again later.', 429, true),
            503 => new ApplicationOutcome('temporarily_unavailable', 'The service is temporarily unavailable.', 503, true),
            default => new ApplicationOutcome('internal_error', 'The request could not be completed. Please contact support with the request reference.', 500),
        };
    }
}
