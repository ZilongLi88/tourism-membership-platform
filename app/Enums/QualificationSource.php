<?php

namespace App\Enums;

enum QualificationSource: string
{
    case Rolling = 'rolling';
    case ManualGrant = 'manual_grant';
}
