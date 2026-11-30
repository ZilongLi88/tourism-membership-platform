import type { CatalogPage } from './catalog';
export type Instant = { iso: string; label: string };
export type Tour = {
    id: string;
    title: string;
    description: string | null;
    created_at: Instant;
    updated_at: Instant;
};
export type TourItem = {
    id: string;
    title: string;
    departure_count: number;
    published_count: number;
    upcoming_count: number;
    next_at: Instant | null;
};
export type Departure = {
    id: string;
    tour: { id: string; title: string };
    status: string;
    starts_at: Instant;
    ends_at: Instant;
    start_date: string;
    end_date: string;
    capacity: {
        total: number | null;
        reserved: number;
        available: number | null;
        review_required: boolean;
        cancelled: number;
        travelled: number;
        no_show: number;
    };
    catalog_prices: {
        tour_fee: string | null;
        ticket_fee: string | null;
        boat_ferry: string | null;
        currency: 'NZD';
    };
    created_at: Instant;
    updated_at: Instant;
    can_amend: boolean;
    can_publish: boolean;
    can_cancel: boolean;
};
export type ReadList<T> = {
    items: T[];
    pagination: CatalogPage<never>['pagination'];
};
