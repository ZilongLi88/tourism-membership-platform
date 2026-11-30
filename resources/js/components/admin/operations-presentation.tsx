import { bookingStatus } from '@/lib/booking-status';

export const operationCard = 'space-y-4 rounded-xl border bg-card p-4 sm:p-6';
export const operationLink =
    'inline-flex min-h-11 items-center justify-center rounded-lg border bg-background px-4 py-2 text-sm font-medium text-primary hover:bg-accent focus-visible:outline-2 focus-visible:outline-ring';
export const operationPrimaryLink =
    'inline-flex min-h-11 items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-medium text-primary-foreground hover:opacity-90 focus-visible:outline-2 focus-visible:outline-ring';
export const operationTable =
    'block w-full text-left text-sm md:table [&_thead]:sr-only md:[&_thead]:not-sr-only md:[&_thead]:table-header-group [&_thead]:bg-muted [&_th]:p-4 [&_tbody]:block md:[&_tbody]:table-row-group [&_tbody_tr]:grid [&_tbody_tr]:gap-3 [&_tbody_tr]:border-t [&_tbody_tr]:p-4 md:[&_tbody_tr]:table-row md:[&_tbody_tr]:p-0 [&_td]:block [&_td]:min-w-0 [&_td]:align-top md:[&_td]:table-cell md:[&_td]:p-4 [&_td]:break-words';

export function BookingStatusBadge({ status }: { status: string }) {
    const tone =
        status === 'Pending'
            ? 'bg-amber-50 text-amber-900'
            : status === 'Cancelled' || status === 'NoShow'
              ? 'bg-stone-100 text-stone-700'
              : 'bg-teal-50 text-teal-900';
    return (
        <span
            className={`inline-flex rounded-md px-2.5 py-1 text-sm font-semibold ${tone}`}
        >
            {bookingStatus[status] ?? status}
        </span>
    );
}
