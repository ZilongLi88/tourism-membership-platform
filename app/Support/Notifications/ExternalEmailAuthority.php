<?php

namespace App\Support\Notifications;

interface ExternalEmailAuthority
{
    /** Server-established authority only. Never derive permission from contact data. */
    public function authorize(string $notificationId): AuthorizedEmail;
}
