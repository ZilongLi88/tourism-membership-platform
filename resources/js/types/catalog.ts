export type CatalogPeriod = 'upcoming' | 'past' | 'all';
export interface DepartureSummary {
    id: string;
    status: 'Published';
    start_date: string;
    end_date: string;
    starts_at: { iso: string; label: string };
    ends_at: { iso: string; label: string };
    indicative_prices: {
        kind: 'indicative';
        currency: 'NZD';
        tour_fee: string | null;
        ticket_fee: string | null;
    };
}
export interface TourListItem {
    id: string;
    title: string;
    departure: DepartureSummary | null;
}
export interface TourDetail {
    id: string;
    title: string;
    description: string | null;
}
export interface CatalogPage<T> {
    items: T[];
    pagination: {
        page: number;
        last_page: number;
        total: number;
        previous: string | null;
        next: string | null;
    };
}
