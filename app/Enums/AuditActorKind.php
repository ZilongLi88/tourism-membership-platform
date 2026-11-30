<?php

namespace App\Enums;

enum AuditActorKind: string
{
    case Operator = 'Operator';
    case System = 'System';
}
