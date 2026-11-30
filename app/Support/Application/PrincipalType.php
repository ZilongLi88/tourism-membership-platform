<?php

namespace App\Support\Application;

enum PrincipalType: string
{
    case Customer = 'customer';
    case Operator = 'operator';
}
