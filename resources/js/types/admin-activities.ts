import type { AucklandInstant } from './member';
export interface AdminActivity {
    id: string;
    title: string;
    description: string | null;
    location: string | null;
    status: string;
    starts_at: AucklandInstant;
    ends_at: AucklandInstant | null;
    capacity: number;
    confirmed: number;
    remaining: number;
}
export interface ActivityCustomer {
    id: string;
    name: string;
    registered: boolean;
    status: string | null;
    level?: string;
    as_of_date?: string;
}
export interface ActivityRegistration {
    id: string;
    customer_id: string;
    name: string;
    status: string;
    registered_at: AucklandInstant;
    confirmed_at: AucklandInstant | null;
    confirmed_membership: string | null;
}
