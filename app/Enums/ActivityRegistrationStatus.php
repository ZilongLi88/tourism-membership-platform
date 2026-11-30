<?php

namespace App\Enums;

enum ActivityRegistrationStatus: string
{
    case Pending = 'Pending';
    case Confirmed = 'Confirmed';
    case Cancelled = 'Cancelled';
}
