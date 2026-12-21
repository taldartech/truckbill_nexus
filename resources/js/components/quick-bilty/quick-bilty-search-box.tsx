import { Search, X } from 'lucide-react';
import {
    useEffect,
    useId,
    useRef,
    useState,
    type FormEvent,
    type KeyboardEvent,
} from 'react';
import { router } from '@inertiajs/react';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { QuickBiltyHit } from '@/components/quick-bilty/types';

type Props = {
    initialQuery?: string;
    resultsUrl: string;
    indexUrl: string;
    autofocus?: boolean;
    shownLrNumber?: string;
    onQueryChange?: (query: string) => void;
};

const SEARCH_CACHE_LIMIT = 20;
const SEARCH_DEBOUNCE_MS = 250;

function hitMatchesQuery(hit: QuickBiltyHit, query: string): boolean {
    const needle = query.toLowerCase();

    return (
        hit.lr_number.toLowerCase().includes(needle) ||
        (hit.match_hint ?? '').toLowerCase().includes(needle)
    );
}

function autoOpenHit(
    hits: QuickBiltyHit[],
    query: string,
): QuickBiltyHit | null {
    const exact = hits.find(
        (hit) => hit.lr_number.toLowerCase() === query.toLowerCase(),
    );
    if (exact) {
        return exact;
    }

    return hits.length === 1 ? hits[0] : null;
}

function rememberHits(
    cache: Map<string, QuickBiltyHit[]>,
    query: string,
    hits: QuickBiltyHit[],
): void {
    cache.delete(query);
    cache.set(query, hits);
    if (cache.size > SEARCH_CACHE_LIMIT) {
        const oldest = cache.keys().next().value;
        if (oldest !== undefined) {
            cache.delete(oldest);
        }
    }
}

export function QuickBiltySearchBox({
    initialQuery = '',
    resultsUrl,
    indexUrl,
    autofocus = false,
    shownLrNumber,
    onQueryChange,
}: Props) {
    const [query, setQuery] = useState(initialQuery);
    const [error, setError] = useState<string | null>(null);
    const [hits, setHits] = useState<QuickBiltyHit[]>([]);
    const [open, setOpen] = useState(false);
    const [focused, setFocused] = useState(false);
    const [searching, setSearching] = useState(false);
    const [searched, setSearched] = useState(false);
    const [activeIndex, setActiveIndex] = useState(0);
    const inputRef = useRef<HTMLInputElement>(null);
    const focusedRef = useRef(false);
    const blurCloseTimerRef = useRef<number | null>(null);
    const debounceTimerRef = useRef<number | null>(null);
    const listId = useId();
    const abortRef = useRef<AbortController | null>(null);
    const requestIdRef = useRef(0);
    const hitsRef = useRef<QuickBiltyHit[]>([]);
    const appliedQueryRef = useRef('');
    const cacheRef = useRef(new Map<string, QuickBiltyHit[]>());

    hitsRef.current = hits;

    useEffect(() => {
        setQuery(initialQuery);
    }, [initialQuery]);

    useEffect(() => {
        onQueryChange?.(query);
    }, [onQueryChange, query]);

    useEffect(() => {
        if (autofocus) {
            inputRef.current?.focus();
        }
    }, [autofocus]);

    useEffect(() => {
        return () => {
            if (blurCloseTimerRef.current) {
                window.clearTimeout(blurCloseTimerRef.current);
            }
            if (debounceTimerRef.current) {
                window.clearTimeout(debounceTimerRef.current);
            }
            abortRef.current?.abort();
        };
    }, []);

    useEffect(() => {
        const q = query.trim();
        if (q.length < 1) {
            if (debounceTimerRef.current) {
                window.clearTimeout(debounceTimerRef.current);
                debounceTimerRef.current = null;
            }
            abortRef.current?.abort();
            requestIdRef.current += 1;
            appliedQueryRef.current = '';
            setHits([]);
            setOpen(false);
            setError(null);
            setSearching(false);
            setSearched(false);

            return;
        }

        const cached = cacheRef.current.get(q);
        if (cached) {
            appliedQueryRef.current = q;
            setHits(cached);
            setOpen(cached.length > 0 && focusedRef.current);
            setActiveIndex(0);
        } else if (
            appliedQueryRef.current !== '' &&
            q.toLowerCase().includes(appliedQueryRef.current.toLowerCase())
        ) {
            const narrowed = hitsRef.current.filter((hit) =>
                hitMatchesQuery(hit, q),
            );
            if (narrowed.length > 0) {
                setHits(narrowed);
                setOpen(focusedRef.current);
                setActiveIndex(0);
            }
        }

        if (debounceTimerRef.current) {
            window.clearTimeout(debounceTimerRef.current);
        }
        setSearching(true);
        debounceTimerRef.current = window.setTimeout(() => {
            debounceTimerRef.current = null;
            void runSearch(q);
        }, SEARCH_DEBOUNCE_MS);

        return () => {
            if (debounceTimerRef.current) {
                window.clearTimeout(debounceTimerRef.current);
                debounceTimerRef.current = null;
            }
        };
        // Debounce live search; stale responses are ignored.
        // eslint-disable-next-line react-hooks/exhaustive-deps -- query-driven live search
    }, [query]);

    function maybeAutoOpen(nextHits: QuickBiltyHit[], q: string): boolean {
        const hit = autoOpenHit(nextHits, q);
        if (
            hit &&
            hit.lr_number.toLowerCase() !== (shownLrNumber ?? '').toLowerCase()
        ) {
            visitOverview(hit);

            return true;
        }

        return false;
    }

    async function runSearch(q: string) {
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        const requestId = requestIdRef.current + 1;
        requestIdRef.current = requestId;
        setError(null);
        setSearching(true);

        try {
            const url = new URL(resultsUrl, window.location.origin);
            url.searchParams.set('q', q);
            const response = await fetch(url.toString(), {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal: controller.signal,
            });

            if (!response.ok) {
                throw new Error('Search failed');
            }

            const payload = (await response.json()) as {
                results?: QuickBiltyHit[];
            };
            if (requestIdRef.current !== requestId) {
                return;
            }

            const nextHits = payload.results ?? [];
            rememberHits(cacheRef.current, q, nextHits);
            appliedQueryRef.current = q;
            setHits(nextHits);
            setActiveIndex(0);
            setSearched(true);

            if (maybeAutoOpen(nextHits, q)) {
                return;
            }

            setOpen(focusedRef.current);
        } catch (err) {
            if (
                (err as Error).name === 'AbortError' ||
                requestIdRef.current !== requestId
            ) {
                return;
            }
            setError('Unable to search bilties.');
            setHits([]);
            setOpen(false);
            setSearched(true);
        } finally {
            if (requestIdRef.current === requestId) {
                setSearching(false);
            }
        }
    }

    function visitOverview(hit: QuickBiltyHit) {
        if (blurCloseTimerRef.current) {
            window.clearTimeout(blurCloseTimerRef.current);
            blurCloseTimerRef.current = null;
        }
        setOpen(false);
        focusedRef.current = false;
        setFocused(false);
        inputRef.current?.blur();
        router.visit(hit.overview_url);
    }

    function submitSearch(event?: FormEvent) {
        event?.preventDefault();
        const q = query.trim();
        if (q === '') {
            return;
        }

        if (maybeAutoOpen(hits, q)) {
            return;
        }

        setOpen(false);
        router.get(indexUrl, { q }, { preserveState: false });
    }

    function onKeyDown(event: KeyboardEvent<HTMLInputElement>) {
        if (!open || hits.length === 0) {
            if (event.key === 'Enter') {
                submitSearch();
            }

            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActiveIndex((index) => (index + 1) % hits.length);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex((index) => (index - 1 + hits.length) % hits.length);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            visitOverview(hits[activeIndex] ?? hits[0]);
        } else if (event.key === 'Escape') {
            setOpen(false);
        }
    }

    return (
        <div className="relative w-full">
            <form onSubmit={submitSearch} className="relative">
                <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                    ref={inputRef}
                    id="quick-bilty-search-input"
                    data-testid="quick-bilty-search-input"
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    onKeyDown={onKeyDown}
                    onFocus={() => {
                        if (blurCloseTimerRef.current) {
                            window.clearTimeout(blurCloseTimerRef.current);
                            blurCloseTimerRef.current = null;
                        }
                        focusedRef.current = true;
                        setFocused(true);
                        if (hits.length > 0) {
                            setOpen(true);
                        }
                    }}
                    onBlur={() => {
                        blurCloseTimerRef.current = window.setTimeout(() => {
                            focusedRef.current = false;
                            setFocused(false);
                            setOpen(false);
                            blurCloseTimerRef.current = null;
                        }, 120);
                    }}
                    placeholder="Search bilty, vehicle, party, invoice or challan"
                    maxLength={100}
                    className="h-10 pr-10 pl-9"
                    aria-autocomplete="list"
                    aria-controls={listId}
                    aria-expanded={open && focused}
                    autoComplete="off"
                />
                {query ? (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="absolute top-1/2 right-1.5 size-7 -translate-y-1/2"
                        aria-label="Clear search"
                        onClick={() => {
                            setQuery('');
                            setHits([]);
                            setOpen(false);
                            inputRef.current?.focus();
                        }}
                    >
                        <X className="size-3.5" />
                    </Button>
                ) : null}
            </form>

            {error ? (
                <p className="mt-1 text-sm text-red-700" role="alert">
                    {error}
                </p>
            ) : null}

            {searching ? (
                <p className="mt-1 text-sm text-muted-foreground" role="status">
                    Searching…
                </p>
            ) : null}

            {open && focused && hits.length > 0 ? (
                <ul
                    id={listId}
                    role="listbox"
                    className="absolute z-40 mt-1 max-h-72 w-full overflow-auto rounded-md border border-border bg-card shadow-md"
                >
                    {hits.map((hit, index) => (
                        <li
                            key={hit.id}
                            role="option"
                            aria-selected={index === activeIndex}
                        >
                            <button
                                type="button"
                                className={cn(
                                    'flex w-full flex-col gap-0.5 px-3 py-2 text-left text-base hover:bg-muted/60',
                                    index === activeIndex &&
                                        'bg-[color-mix(in_srgb,var(--brand-blue)_10%,white)]',
                                )}
                                onMouseEnter={() => setActiveIndex(index)}
                                onClick={() => visitOverview(hit)}
                            >
                                <span className="font-semibold text-foreground">
                                    {hit.lr_number}
                                    <span className="ml-2 text-sm font-medium text-muted-foreground">
                                        {hit.business_model}
                                    </span>
                                </span>
                                <span className="text-sm text-muted-foreground">
                                    {hit.company.name} · {hit.branch.name} ·{' '}
                                    {hit.status_label}
                                    {hit.lr_date ? ` · ${hit.lr_date}` : ''}
                                    {hit.match_hint
                                        ? ` · ${hit.match_hint}`
                                        : ''}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}

            {open && focused && searched && !searching && hits.length === 0 ? (
                <p
                    className="absolute z-40 mt-1 w-full rounded-md border border-border bg-card px-3 py-2 text-sm text-muted-foreground shadow-md"
                    role="status"
                >
                    No matching bilties.
                </p>
            ) : null}
        </div>
    );
}
