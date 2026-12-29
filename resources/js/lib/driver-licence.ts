/** Mirrors `App\Domains\Document\Enums\DocumentExpiryStatus::EXPIRING_SOON_DAYS`. */
export const LICENCE_EXPIRING_SOON_DAYS = 30;

const DAY_MS = 24 * 60 * 60 * 1000;

export type LicenceExpiryStatus = {
    state: 'valid' | 'expiring_soon' | 'expired';
    /** Whole days from the reference date to the expiry date (negative once expired). */
    daysRemaining: number;
};

function localDay(value: string): number | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value.trim());
    if (!match) {
        return null;
    }

    return new Date(
        Number(match[1]),
        Number(match[2]) - 1,
        Number(match[3]),
    ).getTime();
}

function today(): number {
    return (
        localDay(
            new Intl.DateTimeFormat('en-CA', {
                timeZone: 'Asia/Kolkata',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
            }).format(new Date()),
        ) ?? 0
    );
}

/**
 * Driving licence validity on a reference date (defaults to today): expired before the expiry
 * date, expiring soon within {@link LICENCE_EXPIRING_SOON_DAYS} days. `null` when unknown.
 */
export function licenceExpiryStatus(
    expiry: string | null | undefined,
    referenceDate?: string | null,
): LicenceExpiryStatus | null {
    const expiresOn = localDay(expiry ?? '');
    if (expiresOn === null) {
        return null;
    }
    const reference = localDay(referenceDate ?? '') ?? today();
    const daysRemaining = Math.round((expiresOn - reference) / DAY_MS);

    return {
        state:
            daysRemaining < 0
                ? 'expired'
                : daysRemaining <= LICENCE_EXPIRING_SOON_DAYS
                  ? 'expiring_soon'
                  : 'valid',
        daysRemaining,
    };
}
