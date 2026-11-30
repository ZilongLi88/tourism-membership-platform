import type { Instant, ReadList, Departure } from './admin-catalog';
export type BookingSummary = {
    id: string;
    status: string;
    created_at: Instant;
    booker: { id: string; name: string; registered: boolean };
    departure: {
        id: string;
        tour_id: string;
        title: string;
        status: string;
        starts_at: Instant;
    };
    places: number;
    reserved: number;
    cancelled: number;
    captured_total: string;
    receipts: { count: number; received: string };
};
export type Participant = {
    id: string;
    customer_id: string;
    name: string;
    status: string;
    status_at: Instant;
    can_cancel: boolean;
    operation_key: string | null;
    price: {
        tour_fee: string;
        ticket: string;
        boat: string | null;
        membership: string | null;
        vip_rate: string | null;
        vip_version: number | null;
        discount: string | null;
        net_tour_fee: string | null;
        final: string;
        legacy_sun_discount: string;
        currency: string;
        captured_at: Instant | null;
    };
};
export type BookingDetail = {
    booking: BookingSummary & {
        completed_at: Instant | null;
        confirmed_at: Instant | null;
        cancelled_at: Instant | null;
        can_confirm: boolean;
        can_cancel: boolean;
    };
    participants: ReadList<Participant>;
    capacity: Departure['capacity'];
    payment: {
        currency: string;
        receipt_count: number;
        received: string;
        actual_refunded: string;
        reserved: string;
        refund_statuses: Record<string, number>;
    };
    operations: { confirm: string | null; cancel: string | null };
};
