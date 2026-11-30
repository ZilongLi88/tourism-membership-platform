<?php

namespace App\Enums;

enum RegistrationState: string
{
    case Guest = 'Guest';
    case Member = 'Member';
}
