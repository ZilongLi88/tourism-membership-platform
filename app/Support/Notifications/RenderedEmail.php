<?php

namespace App\Support\Notifications;

final readonly class RenderedEmail
{
    public function __construct(public AuthorizedEmail $authority, public string $subject, public string $text, public string $html) {}
}
