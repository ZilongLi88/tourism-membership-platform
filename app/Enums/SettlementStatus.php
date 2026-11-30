<?php

namespace App\Enums;

enum SettlementStatus: string
{
    case Pending = 'Pending';
    case Succeeded = 'Succeeded';
    case Failed = 'Failed';
    case NeedsReview = 'NeedsReview';
}
