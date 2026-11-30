<?php

namespace App\Services;

use App\Enums\AuditActorKind;
use App\Support\Services\ApplicationError;
use App\Support\Services\AuditWriter;
use App\Support\Services\BusinessDate;
use App\Support\Services\Clock;
use App\Support\Services\ExactNumbers;
use App\Support\Services\JsonObject;
use App\Support\Services\NotificationMessage;
use App\Support\Services\OperationContext;
use App\Support\Services\OperationIds;
use App\Support\Services\PostgresLocks;
use App\Support\Services\ServiceAccess;
use App\Support\Services\ServiceEvidence;
use App\Support\Services\SourceReference;
use App\Support\Services\SourceType;
use App\Support\Services\Transactions;
use App\Support\Services\TransactionScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/** S8 catalog and bounded registration administration. No external delivery. */
final readonly class ActivityService
{
    private const FIELDS = ['title', 'description', 'starts_at', 'ends_at', 'location', 'capacity'];

    public function __construct(private ServiceEvidence $evidence, private ServiceAccess $access, private PostgresLocks $locks,
        private AuditWriter $audit, private NotificationService $notifications, private MembershipService $membership) {}

    /** @param array<string, mixed> $fields Explicit instants are CarbonImmutable, never inferred dates. */
    public function createActivity(OperationContext $operation, string $id, array $fields): stdClass
    {
        $values = $this->fields($fields);
        if (array_diff(['title', 'starts_at', 'capacity'], array_keys($values)) !== []) {
            throw new InvalidArgumentException('Title, start instant and capacity are required.');
        }
        $values += ['description' => null, 'ends_at' => null, 'location' => null];
        $this->validateCatalog((object) $values);

        return $this->mutate($operation, $id, 'activity.created', $values, null, 'Explicit activity creation');
    }

    public function publishActivity(OperationContext $operation, string $id): stdClass
    {
        return $this->mutate($operation, $id, 'activity.published', [], null, 'Explicit activity publication');
    }

    /** @param array<string, mixed> $changes */
    public function amendActivity(OperationContext $operation, string $id, array $changes, JsonObject $expected, string $reason): stdClass
    {
        return $this->mutate($operation, $id, 'activity.amended', $this->fields($changes), $expected, $reason);
    }

    public function archiveActivity(OperationContext $operation, string $id, string $reason): stdClass
    {
        return $this->mutate($operation, $id, 'activity.archived', [], null, $reason);
    }

    /** Current eligibility is checked once under locks; the saved confirmation is permanent evidence. */
    public function confirmRegistration(OperationContext $operation, string $activityId, string $customerId): stdClass
    {
        if (! Str::isUuid($activityId) || ! Str::isUuid($customerId)) {
            throw new InvalidArgumentException('Activity and Customer identities must be UUIDs.');
        }
        $activityId = strtolower($activityId);
        $customerId = strtolower($customerId);
        $action = 'activity.registration-confirmed';
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['activity_id' => $activityId, 'customer_id' => $customerId]));
        // One post-lock instant per transaction attempt. Every joined reader/writer sees that same clock.
        $clock = new class($operation->clock) implements Clock
        {
            private ?CarbonImmutable $at = null;

            public function __construct(private readonly Clock $source) {}

            public function capture(): CarbonImmutable
            {
                return $this->at = $this->source->now()->utc();
            }

            public function now(): CarbonImmutable
            {
                return $this->at ?? throw new \LogicException('Capture the eligibility clock after locks.');
            }
        };
        $context = new OperationContext($operation->operationKey, $operation->actor, $operation->ruleVersion, $operation->command, $clock);

        return (new Transactions($this->evidence->db))->run($context, function (TransactionScope $scope) use ($activityId, $customerId, $action, $ids, $input, $clock): stdClass {
            $db = $scope->connection;
            $this->registrationAccess($scope, $customerId);
            $this->locks->operation($scope, $action, ['VipActivity:'.$activityId, 'VipActivityRegistration:'.$activityId.':'.$customerId]);
            $this->locks->customers($scope, [$customerId]);
            $scope->enterLockStage(3);
            $activity = $db->table('vip_activities')->where('id', $activityId)->lockForUpdate()->first() ?? throw new ApplicationError('activity_not_found');
            $registration = $db->table('vip_activity_registrations')->where('activity_id', $activityId)->where('customer_id', $customerId)->lockForUpdate()->first();
            $this->registrationAccess($scope, $customerId);
            if ($registration !== null && ! in_array($registration->registration_status, ['Pending', 'Confirmed'], true)) {
                throw new ApplicationError('registration_state_requires_review');
            }
            $actor = $scope->operation->actor;
            if ($replay = $this->evidence->replay($scope, SourceType::VipActivityRegistration, null, $action, $input,
                operatorScope: $actor->operatorId, customerScope: $actor->operatorId === null ? $customerId : null)) {
                return $replay;
            }
            // A fresh duplicate request also returns the canonical capture; it creates no second receipt or place.
            if ($registration?->registration_status === 'Confirmed') {
                return $this->confirmationResult($registration);
            }
            $at = $clock->capture();
            if ($activity->publication_status !== 'Published') {
                throw new ApplicationError('activity_not_accepting_registrations');
            }
            if (CarbonImmutable::parse($activity->starts_at) <= $at) {
                throw new ApplicationError('late_activity_admission_requires_review');
            }
            $customer = $db->table('customers')->where('id', $customerId)->firstOrFail();
            if ($customer->registered_at === null || CarbonImmutable::parse($customer->registered_at) > $at || $customer->member_status !== 'Active') {
                throw new ApplicationError('registered_active_customer_required');
            }
            if ($db->table('auth_accounts')->where('customer_id', $customerId)->whereNotNull('disabled_at')->exists()) {
                throw new ApplicationError('forbidden');
            }
            $decision = $this->membership->membershipAtDate($scope, $customerId, BusinessDate::fromInstant($at));
            if ($decision->level !== 'VIP') {
                throw new ApplicationError('activity_vip_required');
            }
            if ($activity->capacity === null || $activity->capacity < 0) {
                throw new ApplicationError('invalid_activity_capacity');
            }
            if ($db->table('vip_activity_registrations')->where('activity_id', $activityId)->where('registration_status', 'Confirmed')->count() >= $activity->capacity) {
                throw new ApplicationError('activity_full');
            }
            $snapshot = ['membership_level_snapshot' => 'VIP', 'qualification_source_snapshot' => $decision->grantId === null ? 'rolling' : 'manual_grant',
                'manual_grant_id_snapshot' => $decision->grantId, 'qualifying_days_snapshot' => $decision->actualDays + $decision->bonusDays,
                'qualification_rule_version' => $scope->operation->ruleVersion, 'confirmation_operation_key' => $scope->operation->operationKey];
            if ($registration !== null) {
                if ($registration->confirmed_at !== null || CarbonImmutable::parse($registration->registered_at) > $at) {
                    throw new ApplicationError('registration_evidence_requires_review');
                }
                foreach ($snapshot as $field => $value) {
                    if ($registration->$field !== null && $value !== $registration->$field) {
                        throw new ApplicationError('registration_evidence_requires_review');
                    }
                }
            }
            $id = $registration->id ?? $ids->for('activity.registration');
            $values = $snapshot + ['registration_status' => 'Confirmed', 'confirmed_at' => $at->format('Y-m-d H:i:s.uP'), 'updated_at' => $at];
            if ($registration === null) {
                $db->table('vip_activity_registrations')->insert($values + ['id' => $id, 'activity_id' => $activityId, 'customer_id' => $customerId,
                    'registered_at' => $at, 'created_at' => $at]);
            } else {
                $db->table('vip_activity_registrations')->where('id', $id)->update($values);
            }
            $result = $this->confirmationResult($db->table('vip_activity_registrations')->where('id', $id)->firstOrFail());
            $source = new SourceReference(SourceType::VipActivityRegistration, $id);
            $this->audit->recordInTransaction($scope, $ids->for('activity.confirmation.receipt'), $source, $action, 'Current dated VIP eligibility and confirmed place',
                before: $registration === null ? null : new JsonObject($registration),
                after: new JsonObject((object) ['request' => $input->object(), 'result' => $result,
                    'customer_state' => (object) ['registered_at' => $customer->registered_at, 'member_status' => $customer->member_status],
                    'membership_evidence' => $decision->json()->object()]));
            $this->notifications->recordInTransaction($scope, new NotificationMessage($source, 'confirmed', $customerId, $action,
                new JsonObject((object) ['channel' => 'in_app', 'activity_id' => $activityId, 'registration_id' => $id, 'eligibility_date' => $decision->date->value])));

            return $result;
        });
    }

    /** Explicit staff cancellation only; captured confirmation evidence is never rewritten. */
    public function cancelRegistration(OperationContext $operation, string $registrationId, string $reason): stdClass
    {
        if (! Str::isUuid($registrationId) || trim($reason) === '') {
            throw new InvalidArgumentException('Registration identity and cancellation reason are required.');
        }
        $registrationId = strtolower($registrationId);
        $action = 'activity.registration-cancelled';
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['registration_id' => $registrationId, 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($registrationId, $reason, $action, $ids, $input): stdClass {
            $db = $scope->connection;
            $admin = $this->access->admin($db, $scope->operation->actor);
            $discovered = $db->table('vip_activity_registrations')->where('id', $registrationId)->first()
                ?? throw new ApplicationError('registration_not_found');
            $this->locks->operation($scope, $action, ['VipActivity:'.$discovered->activity_id,
                'VipActivityRegistration:'.$discovered->activity_id.':'.$discovered->customer_id]);
            $this->locks->customers($scope, [$discovered->customer_id]);
            $scope->enterLockStage(3);
            $activity = $db->table('vip_activities')->where('id', $discovered->activity_id)->lockForUpdate()->firstOrFail();
            $before = $db->table('vip_activity_registrations')->where('id', $registrationId)->lockForUpdate()->first()
                ?? throw new ApplicationError('registration_not_found');
            if ($before->activity_id !== $discovered->activity_id || $before->customer_id !== $discovered->customer_id) {
                throw new ApplicationError('registration_evidence_requires_review');
            }
            $this->access->admin($db, $scope->operation->actor);
            // A committed receipt remains replayable after the cutoff; this performs no new cancellation.
            if ($replay = $this->evidence->replay($scope, SourceType::VipActivityRegistration, null, $action, $input, operatorScope: $admin)) {
                return $replay;
            }
            if (! in_array($before->registration_status, ['Pending', 'Confirmed'], true)) {
                throw new ApplicationError('registration_state_requires_review');
            }
            $at = $scope->operation->clock->now()->setTimezone('Pacific/Auckland');
            if ($at >= CarbonImmutable::parse($activity->starts_at)->setTimezone('Pacific/Auckland')) {
                throw new ApplicationError('activity_cancellation_cutoff');
            }
            if (CarbonImmutable::parse($before->registered_at) > $at
                || ($before->confirmed_at !== null && CarbonImmutable::parse($before->confirmed_at) > $at)
                || ($before->registration_status === 'Confirmed' && $before->confirmed_at === null)) {
                throw new ApplicationError('registration_evidence_requires_review');
            }
            if ($before->registration_status === 'Pending') {
                foreach (['confirmed_at', 'membership_level_snapshot', 'qualification_source_snapshot', 'manual_grant_id_snapshot',
                    'qualifying_days_snapshot', 'qualification_rule_version', 'confirmation_operation_key'] as $field) {
                    if ($before->$field !== null) {
                        throw new ApplicationError('registration_evidence_requires_review');
                    }
                }
            }
            // Archived is intentionally permitted. Only the registration status and housekeeping change.
            $db->table('vip_activity_registrations')->where('id', $registrationId)->update(['registration_status' => 'Cancelled', 'updated_at' => $at]);
            $result = (object) ['id' => $registrationId, 'activity_id' => $before->activity_id, 'customer_id' => $before->customer_id,
                'registration_status' => 'Cancelled', 'cancelled_at' => $at->utc()->format('Y-m-d H:i:s.uP')];
            $source = new SourceReference(SourceType::VipActivityRegistration, $registrationId);
            $this->audit->recordInTransaction($scope, $ids->for('activity.cancellation.receipt'), $source, $action, $reason,
                before: new JsonObject($before), after: new JsonObject((object) ['request' => $input->object(), 'result' => $result]));
            $this->notifications->recordInTransaction($scope, new NotificationMessage($source, 'cancelled', $before->customer_id, $action,
                new JsonObject((object) ['channel' => 'in_app', 'activity_id' => $before->activity_id, 'registration_id' => $registrationId])));

            return $result;
        });
    }

    private function registrationAccess(TransactionScope $scope, string $customerId): void
    {
        $actor = $scope->operation->actor;
        if ($actor->kind !== AuditActorKind::Operator && ($actor->initiatingCustomerId !== $customerId || $actor->initiatingAccountId === null)) {
            throw new ApplicationError('forbidden');
        }
        $this->access->customer($scope->connection, $actor, $customerId);
    }

    private function confirmationResult(stdClass $row): stdClass
    {
        $result = [];
        foreach (['id', 'activity_id', 'customer_id', 'registration_status', 'registered_at', 'confirmed_at', 'membership_level_snapshot',
            'qualification_source_snapshot', 'manual_grant_id_snapshot', 'qualifying_days_snapshot', 'qualification_rule_version', 'confirmation_operation_key'] as $field) {
            $result[$field] = in_array($field, ['registered_at', 'confirmed_at'], true)
                ? CarbonImmutable::parse($row->$field)->utc()->format('Y-m-d H:i:s.uP') : $row->$field;
        }
        $result['eligibility_date'] = BusinessDate::fromInstant(CarbonImmutable::parse($row->confirmed_at))->value;

        return (object) $result;
    }

    /** @param array<string, mixed> $values */
    private function mutate(OperationContext $operation, string $id, string $action, array $values, ?JsonObject $expected, string $reason): stdClass
    {
        if (! Str::isUuid($id) || trim($reason) === '') {
            throw new InvalidArgumentException('Stable activity identity and reason are required.');
        }
        $id = strtolower($id);
        $ids = new OperationIds;
        $input = $this->evidence->input($operation, new JsonObject((object) ['id' => $id, 'values' => (object) $values,
            'expected' => $expected?->object(), 'reason' => $reason]));

        return (new Transactions($this->evidence->db))->run($operation, function (TransactionScope $scope) use ($id, $action, $values, $expected, $reason, $ids, $input): stdClass {
            $db = $scope->connection;
            $admin = $this->access->admin($db, $scope->operation->actor);
            $this->locks->operation($scope, $action, ['VipActivity:'.$id]);
            $create = $action === 'activity.created';
            $before = null;
            $recipients = [];
            $registrations = [];
            if (! $create) {
                [$row, $registrations] = $this->lockActivity($scope, $id);
                $before = $this->catalog($row);
                foreach ($registrations as $registration) {
                    if ($registration->registration_status !== 'Cancelled') {
                        $recipients[] = $registration->customer_id;
                    }
                }
            }
            $this->access->admin($db, $scope->operation->actor);
            // Existing S0 evidence proves the request, including target UUID; no status mutation on replay.
            if ($replay = $this->evidence->replay($scope, SourceType::VipActivity, null, $action, $input, operatorScope: $admin)) {
                return $replay;
            }
            $now = $scope->operation->clock->now()->utc();
            if ($create) {
                if ($db->table('vip_activities')->where('id', $id)->exists()) {
                    throw new ApplicationError('idempotency_conflict');
                }
                $db->table('vip_activities')->insert(['id' => $id, 'publication_status' => 'Draft', 'created_by' => $admin,
                    'created_at' => $now, 'updated_at' => $now] + $values);
            } else {
                if (! in_array($before->publication_status, ['Draft', 'Published'], true)) {
                    throw new ApplicationError('invalid_activity_state');
                }
                if ($action === 'activity.published') {
                    if ($before->publication_status !== 'Draft') {
                        throw new ApplicationError('invalid_activity_state');
                    }
                    $this->validateCatalog($before);
                    if (CarbonImmutable::parse($before->starts_at) <= $now) {
                        throw new ApplicationError('activity_publication_requires_review');
                    }
                    $values = ['publication_status' => 'Published'];
                } elseif ($action === 'activity.archived') {
                    $values = ['publication_status' => 'Archived'];
                } else {
                    if ($expected === null || (new JsonObject($before))->json !== $expected->json) {
                        throw new ApplicationError('activity_catalog_conflict');
                    }
                    $after = (object) array_replace((array) $before, $values);
                    $this->validateCatalog($after);
                    $confirmed = count(array_filter($registrations, fn ($r) => $r->registration_status === 'Confirmed'));
                    if (array_key_exists('capacity', $values) && $after->capacity < $confirmed) {
                        throw new ApplicationError('capacity_below_confirmed_places');
                    }
                    foreach (['starts_at', 'ends_at', 'location'] as $field) {
                        if (array_key_exists($field, $values) && $after->$field !== $before->$field
                            && ($confirmed > 0 || CarbonImmutable::parse($before->starts_at) <= $now
                                || CarbonImmutable::parse($after->starts_at) <= $now)) {
                            throw new ApplicationError('activity_rescheduling_requires_review');
                        }
                    }
                }
                $db->table('vip_activities')->where('id', $id)->update($values + ['updated_at' => $now]);
            }
            $after = $this->catalog($db->table('vip_activities')->where('id', $id)->firstOrFail());
            $result = new JsonObject((object) ['id' => $id, 'publication_status' => $after->publication_status, 'catalog' => $after]);
            $source = new SourceReference(SourceType::VipActivity, $id);
            $this->audit->recordInTransaction($scope, $ids->for('activity.receipt'), $source, $action, $reason,
                before: $before === null ? null : new JsonObject($before),
                after: new JsonObject((object) ['request' => $input->object(), 'result' => $result->object()]));
            foreach (array_unique($recipients) as $customer) {
                $this->notifications->recordInTransaction($scope, new NotificationMessage($source,
                    $action.':'.hash('sha256', $admin.':'.$scope->operation->operationKey), $customer, $action,
                    new JsonObject((object) ['channel' => 'in_app', 'activity_id' => $id, 'publication_status' => $after->publication_status])));
            }

            return $result->object();
        });
    }

    /** Discover owners before activity/registration locks; retry expansion instead of inverting lock order.
     * @return array{stdClass, list<stdClass>} */
    private function lockActivity(TransactionScope $scope, string $id): array
    {
        $db = $scope->connection;
        $discover = fn () => $db->table('vip_activity_registrations')->where('activity_id', $id)->orderBy('id')->get();
        $initial = $discover();
        $this->locks->customers($scope, $initial->pluck('customer_id')->all());
        $scope->enterLockStage(3);
        $activity = $db->table('vip_activities')->where('id', $id)->lockForUpdate()->first() ?? throw new ApplicationError('activity_not_found');
        $rows = $db->table('vip_activity_registrations')->where('activity_id', $id)->orderBy('id')->lockForUpdate()->get();
        if ($initial->map(fn ($r) => [$r->id, $r->customer_id])->all() !== $rows->map(fn ($r) => [$r->id, $r->customer_id])->all()) {
            $db->statement("DO $$ BEGIN RAISE EXCEPTION 'Activity recipients changed during discovery' USING ERRCODE='40001'; END $$");
        }

        return [$activity, $rows->all()];
    }

    /** @param array<string, mixed> $values
     * @return array<string, mixed> */
    private function fields(array $values): array
    {
        if ($values === [] || array_diff(array_keys($values), self::FIELDS) !== []) {
            throw new InvalidArgumentException('Unsupported activity catalog fields.');
        }
        foreach ($values as $field => $value) {
            if (in_array($field, ['starts_at', 'ends_at'], true)) {
                if ($field === 'ends_at' && $value === null) {
                    continue;
                }
                if (! $value instanceof CarbonImmutable) {
                    throw new InvalidArgumentException('Explicit immutable activity instants are required.');
                }
                $values[$field] = $value->utc()->format('Y-m-d H:i:s.uP');
            } elseif ($field === 'capacity') {
                if (! is_int($value) || $value < 0) {
                    throw new InvalidArgumentException('Activity capacity is an explicit nonnegative integer.');
                }
                ExactNumbers::suns($value); // PostgreSQL integer range only; no Sun operation.
            } elseif (($value !== null && ! is_string($value)) || ($field === 'title' && (! is_string($value) || trim($value) === ''))) {
                throw new InvalidArgumentException('Valid activity catalog text is required.');
            }
        }

        return $values;
    }

    private function validateCatalog(stdClass $row): void
    {
        if (! isset($row->title, $row->starts_at, $row->capacity) || trim($row->title) === '' || ! is_int($row->capacity) || $row->capacity < 0
            || (isset($row->ends_at) && CarbonImmutable::parse($row->ends_at) < CarbonImmutable::parse($row->starts_at))) {
            throw new InvalidArgumentException('Invalid activity publication/catalog data.');
        }
    }

    private function catalog(stdClass $row): stdClass
    {
        $values = [];
        foreach ([...self::FIELDS, 'publication_status', 'created_by'] as $field) {
            $value = $row->$field;
            $values[$field] = in_array($field, ['starts_at', 'ends_at'], true) && $value !== null
                ? CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s.uP') : $value;
        }

        return (object) $values;
    }
}
