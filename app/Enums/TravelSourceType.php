<?php

namespace App\Enums;

enum TravelSourceType: string
{
    case SystemTrip = 'system_trip';
    case HistoricalImport = 'historical_import';
    case ManualVerifiedHistory = 'manual_verified_history';
}
