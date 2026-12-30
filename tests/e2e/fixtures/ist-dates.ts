/**
 * Playwright business dates follow the TruckBill IST calendar, not UTC serialization.
 */

export function todayIsoDate(timeZone = 'Asia/Kolkata'): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
}

export function addDaysIsoDate(
    days: number,
    timeZone = 'Asia/Kolkata',
): string {
    const [year, month, day] = todayIsoDate(timeZone).split('-').map(Number);
    const shifted = new Date(Date.UTC(year, month - 1, day + days));

    return shifted.toISOString().slice(0, 10);
}

export function addYearsIsoDate(
    years: number,
    timeZone = 'Asia/Kolkata',
): string {
    const [year, month, day] = todayIsoDate(timeZone).split('-').map(Number);
    const shifted = new Date(Date.UTC(year + years, month - 1, day));

    return shifted.toISOString().slice(0, 10);
}
