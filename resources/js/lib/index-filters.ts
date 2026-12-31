/**
 * Registers default to the current month when no filter is sent. `all_dates`
 * tells the server that both dates were left blank on purpose.
 */
export function allDatesFlag(
    fromDate: string,
    toDate: string,
): '1' | undefined {
    return fromDate === '' && toDate === '' ? '1' : undefined;
}
