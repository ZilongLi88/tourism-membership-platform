<?php

namespace App\Enums;

enum DepartureStatus: string
{
    case Draft = 'Draft';
    case Published = 'Published';
    case InProgress = 'InProgress';
    case Completed = 'Completed';
    case Cancelled = 'Cancelled';
}
