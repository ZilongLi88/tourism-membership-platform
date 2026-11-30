<?php

namespace App\Enums;

enum ParticipantTravelStatus: string
{
    case Booked = 'Booked';
    case Cancelled = 'Cancelled';
    case Travelled = 'Travelled';
    case NoShow = 'NoShow';
}
