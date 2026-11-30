<?php

namespace App\Enums;

enum SettingValueType: string
{
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Text = 'text';
    case Boolean = 'boolean';
}
