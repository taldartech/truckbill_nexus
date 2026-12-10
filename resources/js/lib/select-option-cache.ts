export type CachedSelectOption = {
    id: string;
    label: string;
    description?: string | null;
    keywords?: string[];
};

export type SelectOptionCacheScope = {
    userId?: string | null;
    ownerId?: string | null;
    companyId?: string | null;
    branchId?: string | null;
    endpoint: string;
    paramsKey: string;
};

type CacheEntry = {
    options: CachedSelectOption[];
    fetchedAt: number;
};

const INITIAL_TTL_MS = 5 * 60 * 1000;
const SEARCH_TTL_MS = 90 * 1000;

const initialCache = new Map<string, CacheEntry>();
const searchCache = new Map<string, CacheEntry>();
const inflight = new Map<string, Promise<CachedSelectOption[]>>();

function scopeKey(scope: SelectOptionCacheScope): string {
    return [
        scope.userId ?? '',
        scope.ownerId ?? '',
        scope.companyId ?? '',
        scope.branchId ?? '',
        scope.endpoint,
        scope.paramsKey,
    ].join('|');
}

function isFresh(entry: CacheEntry | undefined, ttlMs: number): boolean {
    if (!entry) {
        return false;
    }

    return Date.now() - entry.fetchedAt < ttlMs;
}

export function buildSelectParamsKey(
    params: URLSearchParams | Record<string, string>,
): string {
    if (params instanceof URLSearchParams) {
        const entries = [...params.entries()].sort(([a], [b]) =>
            a.localeCompare(b),
        );
        return entries.map(([key, value]) => `${key}=${value}`).join('&');
    }

    return Object.keys(params)
        .sort()
        .map((key) => `${key}=${params[key]}`)
        .join('&');
}

export function readInitialSelectOptions(
    scope: SelectOptionCacheScope,
): CachedSelectOption[] | null {
    const entry = initialCache.get(scopeKey(scope));
    return isFresh(entry, INITIAL_TTL_MS) ? (entry?.options ?? null) : null;
}

export function writeInitialSelectOptions(
    scope: SelectOptionCacheScope,
    options: CachedSelectOption[],
): void {
    initialCache.set(scopeKey(scope), {
        options,
        fetchedAt: Date.now(),
    });
}

export function readSearchSelectOptions(
    scope: SelectOptionCacheScope,
    query: string,
): CachedSelectOption[] | null {
    const key = `${scopeKey(scope)}::q=${query.trim().toLowerCase()}`;
    const entry = searchCache.get(key);
    return isFresh(entry, SEARCH_TTL_MS) ? (entry?.options ?? null) : null;
}

export function writeSearchSelectOptions(
    scope: SelectOptionCacheScope,
    query: string,
    options: CachedSelectOption[],
): void {
    const key = `${scopeKey(scope)}::q=${query.trim().toLowerCase()}`;
    searchCache.set(key, {
        options,
        fetchedAt: Date.now(),
    });
}

export function dedupeSelectFetch(
    key: string,
    factory: () => Promise<CachedSelectOption[]>,
): Promise<CachedSelectOption[]> {
    const existing = inflight.get(key);
    if (existing) {
        return existing;
    }

    const pending = factory().finally(() => {
        inflight.delete(key);
    });
    inflight.set(key, pending);
    return pending;
}

export function invalidateSelectOptionCaches(match?: {
    companyId?: string | null;
    branchId?: string | null;
    endpoint?: string | null;
}): void {
    const shouldDelete = (key: string): boolean => {
        if (!match) {
            return true;
        }

        const parts = key.split('|');
        const companyId = parts[2] ?? '';
        const branchId = parts[3] ?? '';
        const endpoint = parts[4] ?? '';

        if (match.companyId != null && companyId !== match.companyId) {
            return false;
        }
        if (match.branchId != null && branchId !== match.branchId) {
            return false;
        }
        if (match.endpoint != null && endpoint !== match.endpoint) {
            return false;
        }

        return true;
    };

    for (const key of initialCache.keys()) {
        if (shouldDelete(key)) {
            initialCache.delete(key);
        }
    }

    for (const key of searchCache.keys()) {
        const baseKey = key.split('::q=')[0] ?? key;
        if (shouldDelete(baseKey)) {
            searchCache.delete(key);
        }
    }
}

export function clearAllSelectOptionCaches(): void {
    initialCache.clear();
    searchCache.clear();
    inflight.clear();
}
