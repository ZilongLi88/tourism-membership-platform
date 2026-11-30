<?php

namespace App\Enums;

enum EligibilityOutcome: string
{
    case Eligible = 'Eligible';
    case Ineligible = 'Ineligible';
    case PendingDecision = 'PendingDecision';
}
