import type { AucklandInstant } from './member';
export interface ActivitySummary {
    id: string;
    title: string;
    description: string | null;
    location: string | null;
    starts_at: AucklandInstant;
    ends_at: AucklandInstant | null;
    capacity: { total: number; confirmed: number; remaining: number };
    accepting_registrations: boolean;
    publication_status: 'Draft' | 'Published' | 'Cancelled' | 'Archived';
    own_registration: {
        status: 'Pending' | 'Confirmed' | 'Cancelled';
        confirmed_at: AucklandInstant | null;
        confirmed_membership_level: 'Normal' | 'VIP' | null;
    } | null;
}
export interface InboxItem {
    id: string;
    title: string;
    message: string;
    created_at: AucklandInstant;
    read_at: AucklandInstant | null;
}
