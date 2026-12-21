import { toUrl } from '@/lib/utils';
import type { NavCategory, NavLink } from '@/navigation/types';

type ParsedHref = {
    path: string;
    query: Record<string, string>;
};

function parseHref(href: NavLink['href']): ParsedHref {
    const urlString = toUrl(href);
    const absolute = urlString.startsWith('http')
        ? urlString
        : `http://local.invalid${urlString.startsWith('/') ? '' : '/'}${urlString}`;

    try {
        const url = new URL(absolute);
        const query: Record<string, string> = {};

        url.searchParams.forEach((value, key) => {
            query[key] = value;
        });

        return { path: url.pathname, query };
    } catch {
        const [pathPart, queryPart = ''] = urlString.split('?');
        const query: Record<string, string> = {};

        for (const pair of queryPart.split('&')) {
            if (!pair) {
                continue;
            }

            const [key, value = ''] = pair.split('=');
            query[decodeURIComponent(key)] = decodeURIComponent(value);
        }

        return { path: pathPart || '/', query };
    }
}

function queryMatches(
    required: Record<string, string | string[]>,
    currentSearch: string,
): boolean {
    const params = new URLSearchParams(
        currentSearch.startsWith('?') ? currentSearch.slice(1) : currentSearch,
    );

    return Object.entries(required).every(([key, value]) => {
        const actual = params.get(key);

        return Array.isArray(value)
            ? actual !== null && value.includes(actual)
            : actual === value;
    });
}

/**
 * Score how well a nav link matches the current location. Higher wins so only
 * the most specific item stays highlighted.
 */
export function linkMatchScore(
    link: NavLink,
    pathname: string,
    search = '',
): number {
    const parsed = parseHref(link.href);
    const requiredQuery = {
        ...parsed.query,
        ...link.matchQuery,
    };
    const hasRequiredQuery = Object.keys(requiredQuery).length > 0;
    const queryOk = hasRequiredQuery
        ? queryMatches(requiredQuery, search)
        : true;

    if (hasRequiredQuery && !queryOk) {
        return 0;
    }

    if (pathname === parsed.path) {
        return (hasRequiredQuery ? 20_000 : 10_000) + parsed.path.length;
    }

    const prefixes = [parsed.path, ...(link.match ?? [])].filter(
        (prefix, index, all) => all.indexOf(prefix) === index,
    );
    let best = 0;

    for (const prefix of prefixes) {
        if (pathname === prefix) {
            if (hasRequiredQuery && !queryOk) {
                continue;
            }

            best = Math.max(
                best,
                (hasRequiredQuery ? 5_000 : 10_000) + prefix.length,
            );
            continue;
        }

        if (prefix !== '/' && pathname.startsWith(`${prefix}/`)) {
            if (hasRequiredQuery && !queryOk) {
                continue;
            }

            best = Math.max(
                best,
                (hasRequiredQuery ? 5_000 : 0) + prefix.length,
            );
        }
    }

    return best;
}

export function isLinkActive(
    link: NavLink,
    pathname: string,
    activeHref: string | null,
): boolean {
    if (activeHref === null) {
        return false;
    }

    return parseHref(link.href).path + serializeQueryKey(link) === activeHref;
}

function serializeQueryKey(link: NavLink): string {
    const parsed = parseHref(link.href);
    const required = {
        ...parsed.query,
        ...link.matchQuery,
    };
    const keys = Object.keys(required).sort();

    if (keys.length === 0) {
        return '';
    }

    return (
        '?' +
        keys
            .map(
                (key) =>
                    `${key}=${Array.isArray(required[key]) ? required[key].join(',') : required[key]}`,
            )
            .join('&')
    );
}

export function resolveActiveHref(
    categories: NavCategory[],
    pathname: string,
    search = '',
): string | null {
    let bestScore = 0;
    let bestKey: string | null = null;

    const consider = (link: NavLink): void => {
        const score = linkMatchScore(link, pathname, search);

        if (score > bestScore) {
            bestScore = score;
            bestKey = parseHref(link.href).path + serializeQueryKey(link);
        }
    };

    for (const category of categories) {
        for (const link of category.items) {
            consider(link);
        }
    }

    return bestKey;
}

export function categoryContainsActive(
    category: NavCategory,
    activeHref: string | null,
    pathname: string,
): boolean {
    if (activeHref === null) {
        return false;
    }

    return category.items.some((link) =>
        isLinkActive(link, pathname, activeHref),
    );
}
