<?php

namespace App\Enums;

enum NotificationDeliveryStatus: string
{
    case Pending = 'Pending';
    case Processing = 'Processing';
    case Delivered = 'Delivered';
    case Failed = 'Failed';
}
