<?php

namespace App\Data\Member;

final readonly class MemberDashboard
{
    public function __construct(private MembershipSummary $membership, private SunBalance $suns,
        private int $upcomingCount, private ?TripSummary $nextTrip, private int $unreadCount) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['membership' => $this->membership->toArray(), 'suns' => $this->suns->toArray(),
            'upcoming_trip_count' => $this->upcomingCount, 'next_trip' => $this->nextTrip?->toArray(),
            'unread_notification_count' => $this->unreadCount];
    }
}
