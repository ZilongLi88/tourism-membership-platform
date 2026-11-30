<?php

namespace App\Support\Presentation;

/** Display reference only. It is not a lookup key, account proof or receipt authority. */
final class BookingReference
{
    public static function display(string $booking): string
    {
        return 'RT-'.strtoupper(substr(hash_hmac('sha256', 'booking-reference:'.$booking, (string) config('app.key')), 0, 20));
    }
}
