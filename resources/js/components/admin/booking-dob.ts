/** Admin Booking search transport only: DOB is a calendar date, never an instant. */
export function bookingDobForSearch(raw: string): string | null {
    if (raw === '') return '';
    const match = /^(\d{4})\/(\d{2})\/(\d{2})$/.exec(raw);
    if (!match) return null;
    const [, yyyy, mm, dd] = match;
    const year = Number(yyyy);
    const month = Number(mm);
    const day = Number(dd);
    if (year === 0 || month < 1 || month > 12 || day < 1) return null;
    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
    const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    if (day > days[month - 1]) return null;
    return `${yyyy}-${mm}-${dd}`;
}
