<?php

namespace App\Enums;

enum FirstQualifyingState: string
{
    case Unknown = 'Unknown';
    case NoneConfirmed = 'NoneConfirmed';
    case FirstConfirmed = 'FirstConfirmed';
}
