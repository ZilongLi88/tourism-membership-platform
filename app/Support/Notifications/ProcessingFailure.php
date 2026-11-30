<?php

namespace App\Support\Notifications;

/** Safe internal codes only: never accept an exception message or transport payload. */
enum ProcessingFailure: string
{
    case InvalidPayload = 'invalid_payload';
    case ProcessingFailed = 'processing_failed';
}
