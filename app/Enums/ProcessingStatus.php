<?php

namespace App\Enums;

enum ProcessingStatus: string
{
    case Pending = 'Pending';
    case Processing = 'Processing';
    case Succeeded = 'Succeeded';
    case Failed = 'Failed';
    case NeedsReview = 'NeedsReview';
}
