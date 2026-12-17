
export function formatPostalAddressLine(
    address?: string | null,
    city?: string | null,
    state?: string | null,
    pin?: string | null,
): string {
    let line = (address ?? '').trim();

    for (const part of [city, state, pin]) {
        const trimmed = (part ?? '').trim();
        if (trimmed === '') {
            continue;
        }

        if (line === '') {
            line = trimmed;
            continue;
        }

        if (alreadyContains(line, trimmed)) {
            continue;
        }

        line = `${line}, ${trimmed}`;
    }

    return line;
}

function alreadyContains(haystack: string, needle: string): boolean {
    if (haystack.toLowerCase().includes(needle.toLowerCase())) {
        return true;
    }

    const escaped = needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const pattern = new RegExp(
        `(^|[\\s,;/\\-])${escaped}($|[\\s,;/\\-])`,
        'iu',
    );

    return pattern.test(haystack);
}
