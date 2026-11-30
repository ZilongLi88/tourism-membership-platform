<?php

namespace Tests\Support;

use App\Enums\AuditActorKind;
use App\Services\GuestMatchingService;
use App\Support\Customers\RegistrationData;
use App\Support\Services\ActorContext;
use App\Support\Services\JsonObject;
use App\Support\Services\OperationContext;
use App\Support\Services\SystemClock;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RegistrationFoundation
{
    /** Test-only stand-in for A6 issuance following actual persisted Admin approval.
     * @return array{customer: string, operator: string, handoff: string}
     */
    public static function guest(): array
    {
        $id = (string) Str::uuid();
        $operator = (string) Str::uuid();
        DB::table('customers')->insert(['id' => $id, 'display_name' => 'New Member', 'phone' => '+64211234567']);
        DB::table('operators')->insert(['id' => $operator, 'display_name' => 'Reviewer', 'role_reference' => 'Admin']);
        $operation = new OperationContext((string) Str::uuid(), new ActorContext(AuditActorKind::Operator, $operator),
            'fixture-review-v1', new JsonObject((object) []), new SystemClock);
        $identity = app(GuestMatchingService::class)->approveRegistration($operation, $id, (string) Str::uuid(),
            new RegistrationData('New Member', '0211234567', '1958-12-04'), 'Trusted test-only same-person review');

        return ['customer' => $id, 'operator' => $operator,
            'handoff' => Crypt::encryptString(json_encode(['purpose' => 'guest-enrollment-v1', 'approval' => $identity->guestApprovalId], JSON_THROW_ON_ERROR))];
    }
}
