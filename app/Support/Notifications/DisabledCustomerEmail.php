<?php

namespace App\Support\Notifications;

use App\Support\Services\ApplicationError;

final class DisabledCustomerEmail implements ExternalEmailAuthority
{
    public function authorize(string $notificationId): AuthorizedEmail
    {
        throw new ApplicationError('notification_policy_disabled');
    }
}
