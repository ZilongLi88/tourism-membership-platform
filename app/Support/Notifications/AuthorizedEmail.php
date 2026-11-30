<?php

namespace App\Support\Notifications;

/** Trusted authorizer output, not an HTTP DTO, Eloquent model or selectable delivery policy. */
final readonly class AuthorizedEmail
{
    public function __construct(
        public string $notificationId,
        public string $authorizationReference,
        public string $recipient,
        public string $subject,
        public string $text,
    ) {}
}
