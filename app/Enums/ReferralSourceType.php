<?php

namespace App\Enums;

enum ReferralSourceType: string
{
    case ExplicitEntry = 'explicit_entry';
    case AdminConfirmation = 'admin_confirmation';
    case OtherLegitimateSource = 'other_legitimate_source';
}
