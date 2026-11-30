<?php

namespace App\Support\Services;

use Carbon\CarbonImmutable;

interface Clock
{
    public function now(): CarbonImmutable;
}
