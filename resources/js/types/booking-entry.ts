export interface EntryProps {
    mode: 'guest' | 'member';
    departure: {
        id: string;
        title: string;
        starts_at: { iso: string; label: string };
        ends_at: { iso: string; label: string };
        available: number;
    };
    booker: { name: string; phone: string | null } | null;
}
export interface PeopleInput {
    name?: string;
    phone?: string;
    booker_travels: boolean;
    travelers: { name: string; phone: string }[];
}
