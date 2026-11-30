<?php

namespace App\Enums;

enum BonusDayOutcome: string
{
    case Awarded = 'Awarded';
    case NotFirst = 'NotFirst';
    case Ineligible = 'Ineligible';
    case PendingDecision = 'PendingDecision';
}
