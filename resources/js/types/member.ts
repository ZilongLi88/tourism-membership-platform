import type { CatalogPage } from './catalog';
export interface AucklandInstant {
    iso: string;
    label: string;
}
export interface MembershipSummary {
    as_of_date: string;
    member_status: 'Active' | 'Inactive' | null;
    effective_level: 'Normal' | 'VIP';
    rolling_level: 'Normal' | 'VIP';
    qualification_source: 'rolling' | 'manual_grant';
    actual_days: number;
    bonus_days: number;
    qualifying_days: number;
    window_start_exclusive: string;
    window_end_inclusive: string;
}
export interface TripSummary {
    reference: string;
    id: string;
    is_booker: boolean;
    is_participant: boolean;
    booking_status: string;
    booked_at: AucklandInstant;
    tour_title: string;
    departure_status: string;
    start_date: string;
    end_date: string;
    starts_at: AucklandInstant;
    ends_at: AucklandInstant;
    own_participants: {
        travel_status: string;
        actual_completed_on: string | null;
    }[];
}
export interface TripDetail extends TripSummary {
    own_saved_prices: {
        tour_fee: string;
        ticket_fee: string;
        boat_fee: string | null;
        vip_discount: string | null;
        cash: string;
        suns_used: string;
        sun_discount: string;
        currency: string;
        settlement_status: string;
    }[];
    booking_total: string | null;
    participant_count: number | null;
    payments: {
        currency: string;
        received: string;
        actual_refunded: string;
    } | null;
}
export interface MemberDashboard {
    membership: MembershipSummary;
    suns: { balance: string };
    upcoming_trip_count: number;
    next_trip: TripSummary | null;
    unread_notification_count: number;
}
export interface SunHistoryItem {
    id: string;
    type: string;
    signed_suns: string;
    business_date: string;
    posted_at: AucklandInstant;
    label: string;
}
export type SunHistory = CatalogPage<SunHistoryItem> & { balance: string };
export type TripPage = CatalogPage<TripSummary>;
export type TripGroup = 'upcoming' | 'past' | 'cancelled';
