<?php

namespace App\Enums;

enum MembershipChangeType: string
{
    case RegistrationStatus = 'registration_status';
    case Level = 'level';
    case QualificationSource = 'qualification_source';
    case DailyEvaluation = 'daily_evaluation';
}
