import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    isOverlayLayerNode,
    useAnchoredPanel,
} from '@/hooks/use-anchored-panel';
import {
    buildSelectParamsKey,
    dedupeSelectFetch,
    readInitialSelectOptions,
    readSearchSelectOptions,
    writeInitialSelectOptions,
    writeSearchSelectOptions,
    type SelectOptionCacheScope,
} from '@/lib/select-option-cache';
import { cn } from '@/lib/utils';
import { usePage } from '@inertiajs/react';
import { ChevronDown, Plus, X } from 'lucide-react';
import {
    useCallback,
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent,
} from 'react';
import { createPortal } from 'react-dom';

export type ComboboxOption = {
    id: string;
    label: string;
    description?: string | null;
    /** Extra searchable terms (e.g. a short name) that are not part of the label. */
    keywords?: string[];
};

function searchableTexts(option: ComboboxOption): string[] {
    return [option.label ?? '', ...(option.keywords ?? [])].map((text) =>
        text.toLowerCase(),
    );
}

type AddAction = {
    label: string;
    onClick?: () => void;
    href?: string;
};

type Props = {
    id: string;
    name: string;
    label: string;
    options: ComboboxOption[];
    value?: string;
    defaultValue?: string;
    onValueChange?: (id: string, option: ComboboxOption | null) => void;
    searchUrl?: string;
    buildSearchParams?: (query: string, selectedId: string) => URLSearchParams;
    mapResponse?: (json: unknown) => ComboboxOption[];
    required?: boolean;
    disabled?: boolean;
    clearable?: boolean;
    emptyMessage?: string;
    placeholder?: string;
    error?: string;
    className?: string;
    addAction?: AddAction;
    /** When true, render only the empty dashed panel (no combobox). */
    showEmptyState?: boolean;
    /**
     * Opt-in free-text option ("Use custom value").
     * Disabled by default — Master forms must never enable this.
     * CRM Lead geography is the approved exception: custom text is offered
     * only after a settled search returns zero Master matches.
     */
    allowCustomValue?: boolean;
};

const CUSTOM_ID_PREFIX = 'custom:';
const PANEL_MAX_HEIGHT = 300;

function findOption(
    options: ComboboxOption[],
    id: string,
): ComboboxOption | null {
    return options.find((option) => option.id === id) ?? null;
}

function isCustomOptionId(id: string): boolean {
    return id.startsWith(CUSTOM_ID_PREFIX);
}

function rankOptions(
    options: ComboboxOption[],
    query: string,
): ComboboxOption[] {
    const q = query.trim().toLowerCase();
    if (q === '') {
        return options;
    }

    const score = (option: ComboboxOption): number =>
        Math.min(
            ...searchableTexts(option).map((value) => {
                if (value === q) {
                    return 0;
                }
                if (value.startsWith(q)) {
                    return 1;
                }
                if (value.includes(q)) {
                    return 2;
                }
                return 3;
            }),
        );

    return [...options].sort((a, b) => {
        const delta = score(a) - score(b);
        if (delta !== 0) {
            return delta;
        }
        return (a.label ?? '').localeCompare(b.label ?? '');
    });
}

function filterOptionsLocally(
    options: ComboboxOption[],
    query: string,
): ComboboxOption[] {
    const q = query.trim().toLowerCase();
    if (q === '') {
        return options;
    }

    return options.filter((option) =>
        searchableTexts(option).some((value) => value.includes(q)),
    );
}

function normalizeAddLabel(label: string): string {
    const trimmed = label.trim();
    if (trimmed === '' || trimmed === '+') {
        return '+ Add';
    }
    if (trimmed.startsWith('+')) {
        return trimmed;
    }
    return `+ ${trimmed}`;
}

function isAbortError(error: unknown): boolean {
    return (
        typeof error === 'object' &&
        error !== null &&
        'name' in error &&
        error.name === 'AbortError'
    );
}

async function fetchSelectOptions(
    searchUrl: string,
    params: URLSearchParams,
    mapResponse: (json: unknown) => ComboboxOption[],
): Promise<ComboboxOption[]> {
    const response = await fetch(`${searchUrl}?${params.toString()}`, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });
    if (!response.ok) {
        throw new Error('Search failed.');
    }
    const json: unknown = await response.json();
    return mapResponse(json);
}

export function SearchableCombobox({
    id,
    name,
    label,
    options,
    value,
    defaultValue = '',
    onValueChange,
    searchUrl,
    buildSearchParams,
    mapResponse,
    required = false,
    disabled = false,
    clearable = true,
    emptyMessage = 'No options available.',
    placeholder,
    error,
    className,
    addAction,
    showEmptyState = false,
    allowCustomValue = false,
}: Props) {
    const page = usePage();
    const listboxId = useId();
    const panelSearchId = useId();
    const rootRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const anchorRef = useRef<HTMLDivElement>(null);
    const labelRowRef = useRef<HTMLDivElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const listRef = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);
    const requestSeqRef = useRef(0);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [internalValue, setInternalValue] = useState(defaultValue);
    const [initialRemoteOptions, setInitialRemoteOptions] = useState<
        ComboboxOption[] | null
    >(null);
    const [searchRemoteOptions, setSearchRemoteOptions] = useState<
        ComboboxOption[] | null
    >(null);
    const [loading, setLoading] = useState(false);
    const [searchError, setSearchError] = useState<string | null>(null);
    /** Last query that completed a successful remote search (null while unsettled). */
    const [settledQuery, setSettledQuery] = useState<string | null>(null);
    const [highlightedIndex, setHighlightedIndex] = useState(0);
    const [optionCache, setOptionCache] = useState<
        Record<string, ComboboxOption>
    >({});
    const [preloadNonce, setPreloadNonce] = useState(0);
    const retriedOpenPreloadRef = useRef(false);
    const { container: panelContainer, position: panelPosition } =
        useAnchoredPanel({
            open,
            anchorRef,
            aboveBoundaryRef: labelRowRef,
            panelRef,
            scrollRegionRef: listRef,
            maxHeight: PANEL_MAX_HEIGHT,
        });

    const selected = value ?? internalValue;
    const selectedRef = useRef(selected);
    selectedRef.current = selected;
    const fieldNoun = (label ?? 'option').toLowerCase();
    const resolvedPlaceholder =
        placeholder ?? `Search and select ${fieldNoun}...`;

    const workspace = page.props.workspace;
    const authUserId =
        page.props.auth.user?.id !== undefined &&
        page.props.auth.user?.id !== null
            ? String(page.props.auth.user.id)
            : null;

    const cacheScopeBase = useMemo(
        (): Omit<SelectOptionCacheScope, 'paramsKey'> => ({
            userId: authUserId,
            companyId: workspace?.active_company_id ?? null,
            branchId: workspace?.active_branch_id ?? null,
            endpoint: searchUrl ?? '',
        }),
        [
            authUserId,
            searchUrl,
            workspace?.active_branch_id,
            workspace?.active_company_id,
        ],
    );

    const remoteOptions =
        query.trim() === ''
            ? (initialRemoteOptions ?? searchRemoteOptions)
            : (searchRemoteOptions ?? initialRemoteOptions);

    const sourceOptions = remoteOptions ?? options;

    const filtered = useMemo(() => {
        let list = filterOptionsLocally(sourceOptions, query);
        list = rankOptions(list, query);
        // Master records only — never keep stale custom rows in the candidate set.
        list = list.filter((option) => !isCustomOptionId(option.id));

        const trimmed = query.trim();
        const masterMatchesExist = list.length > 0;
        const remoteSearchSettled =
            searchUrl !== undefined &&
            !loading &&
            searchError === null &&
            settledQuery === trimmed;
        const localSearchSettled =
            searchUrl === undefined && !loading && searchError === null;
        const canOfferCustom =
            allowCustomValue &&
            trimmed.length >= 2 &&
            !masterMatchesExist &&
            (searchUrl !== undefined
                ? remoteSearchSettled
                : localSearchSettled);

        if (canOfferCustom) {
            list = [
                {
                    id: `${CUSTOM_ID_PREFIX}${trimmed}`,
                    label: trimmed,
                    description: 'Use custom value',
                },
            ];
        }

        return list;
    }, [
        allowCustomValue,
        loading,
        query,
        searchError,
        searchUrl,
        settledQuery,
        sourceOptions,
    ]);

    const selectedOption = useMemo(() => {
        const fromLists =
            findOption(filtered, selected) ??
            findOption(sourceOptions, selected) ??
            findOption(options, selected) ??
            optionCache[selected] ??
            null;
        return fromLists;
    }, [filtered, sourceOptions, options, selected, optionCache]);

    const selectedLabel = selectedOption?.label ?? resolvedPlaceholder;

    const mergeCache = useCallback(
        (next: ComboboxOption[]) => {
            setOptionCache((prev) => {
                const merged = { ...prev };
                for (const option of next) {
                    if (!isCustomOptionId(option.id) || allowCustomValue) {
                        merged[option.id] = option;
                    }
                }
                const currentSelected = selectedRef.current;
                if (currentSelected !== '') {
                    const current = findOption(next, currentSelected);
                    if (current) {
                        merged[currentSelected] = current;
                    }
                }
                return merged;
            });
        },
        [allowCustomValue],
    );

    useEffect(() => {
        mergeCache(options);
    }, [options, mergeCache]);

    // Preload authorized initial options while the page/form mounts.
    useEffect(() => {
        if (!searchUrl || !buildSearchParams || !mapResponse) {
            return;
        }

        // Keep the initial-page cache stable across selection changes; still
        // request selected_id so edit forms include the persisted value.
        const params = buildSearchParams('', selected);
        const stableParams = buildSearchParams('', '');
        const paramsKey = buildSelectParamsKey(stableParams);
        const scope: SelectOptionCacheScope = {
            ...cacheScopeBase,
            paramsKey,
        };
        const cached = readInitialSelectOptions(scope);
        if (cached) {
            setInitialRemoteOptions(cached);
            mergeCache(cached);
            setSettledQuery('');
            return;
        }

        let cancelled = false;
        const seq = ++requestSeqRef.current;
        const dedupeKey = `${scopeKeyForFetch(scope)}::preload`;

        // Avoid Searching flicker when static Inertia options already exist.
        if (options.length === 0) {
            setLoading(true);
        }
        setSearchError(null);

        // Keep shared preloads alive across remounts; aborting one waiter
        // would fail the others and surface a false search error.
        void dedupeSelectFetch(dedupeKey, () =>
            fetchSelectOptions(searchUrl, params, mapResponse),
        )
            .then((next) => {
                writeInitialSelectOptions(scope, next);
                if (cancelled || seq !== requestSeqRef.current) {
                    return;
                }
                setInitialRemoteOptions(next);
                mergeCache(next);
                setSettledQuery('');
            })
            .catch((fetchError: unknown) => {
                if (cancelled || isAbortError(fetchError)) {
                    return;
                }
                if (seq !== requestSeqRef.current) {
                    return;
                }
                setSearchError('Unable to search.');
                setSettledQuery(null);
            })
            .finally(() => {
                if (!cancelled && seq === requestSeqRef.current) {
                    setLoading(false);
                }
            });

        return () => {
            cancelled = true;
        };
        // selected is intentionally omitted from deps so selection changes do
        // not re-issue the initial page request.
        // eslint-disable-next-line react-hooks/exhaustive-deps -- preload once per endpoint/scope
    }, [
        buildSearchParams,
        cacheScopeBase,
        mapResponse,
        mergeCache,
        preloadNonce,
        searchUrl,
    ]);

    useEffect(() => {
        if (!open) {
            retriedOpenPreloadRef.current = false;
            return;
        }

        if (
            !searchUrl ||
            initialRemoteOptions !== null ||
            loading ||
            retriedOpenPreloadRef.current
        ) {
            return;
        }

        retriedOpenPreloadRef.current = true;
        setPreloadNonce((current) => current + 1);
    }, [initialRemoteOptions, loading, open, searchUrl]);

    // Debounced remote search only when the user types a query.
    useEffect(() => {
        if (!open || !searchUrl || !buildSearchParams || !mapResponse) {
            return;
        }

        const trimmed = query.trim();
        if (trimmed === '') {
            setSearchRemoteOptions(null);
            setSettledQuery('');
            setSearchError(null);
            return;
        }

        const params = buildSearchParams(query, selected);
        const paramsKey = buildSelectParamsKey(buildSearchParams('', selected));
        const scope: SelectOptionCacheScope = {
            ...cacheScopeBase,
            paramsKey,
        };
        const cached = readSearchSelectOptions(scope, trimmed);
        if (cached) {
            setSearchRemoteOptions(cached);
            mergeCache(cached);
            setSettledQuery(trimmed);
            setSearchError(null);
            setLoading(false);
            return;
        }

        let cancelled = false;
        const seq = ++requestSeqRef.current;
        const timer = window.setTimeout(() => {
            setLoading(true);
            setSearchError(null);
            setSettledQuery(null);

            const dedupeKey = `${scopeKeyForFetch(scope)}::q=${trimmed}`;
            void dedupeSelectFetch(dedupeKey, () =>
                fetchSelectOptions(searchUrl, params, mapResponse),
            )
                .then((next) => {
                    writeSearchSelectOptions(scope, trimmed, next);
                    if (cancelled || seq !== requestSeqRef.current) {
                        return;
                    }
                    setSearchRemoteOptions(next);
                    mergeCache(next);
                    setSettledQuery(trimmed);
                })
                .catch((fetchError: unknown) => {
                    if (cancelled || isAbortError(fetchError)) {
                        return;
                    }
                    if (seq !== requestSeqRef.current) {
                        return;
                    }
                    setSearchError('Unable to search.');
                    setSettledQuery(null);
                })
                .finally(() => {
                    if (!cancelled && seq === requestSeqRef.current) {
                        setLoading(false);
                    }
                });
        }, 200);

        return () => {
            cancelled = true;
            window.clearTimeout(timer);
        };
    }, [
        buildSearchParams,
        cacheScopeBase,
        mapResponse,
        mergeCache,
        open,
        query,
        searchUrl,
        selected,
    ]);

    useEffect(() => {
        if (!open) {
            setQuery('');
            setSearchRemoteOptions(null);
            setSearchError(null);
            setSettledQuery(initialRemoteOptions ? '' : null);
            // Keep reusable initial options; do not clear the workspace cache.
        }
    }, [open, initialRemoteOptions]);

    useEffect(() => {
        if (!open) {
            return;
        }
        setHighlightedIndex(0);
        const timer = window.setTimeout(() => {
            searchRef.current?.focus();
        }, 0);
        return () => window.clearTimeout(timer);
    }, [open]);

    useEffect(() => {
        if (highlightedIndex >= filtered.length) {
            setHighlightedIndex(filtered.length > 0 ? filtered.length - 1 : 0);
        }
    }, [filtered.length, highlightedIndex]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const isInside = (target: EventTarget | null): boolean =>
            target instanceof Node &&
            (rootRef.current?.contains(target) === true ||
                panelRef.current?.contains(target) === true);
        const close = () => {
            setOpen(false);
            setQuery('');
        };
        const handlePointer = (event: MouseEvent) => {
            if (!isInside(event.target)) {
                close();
            }
        };
        const handleFocusIn = (event: FocusEvent) => {
            if (!isInside(event.target)) {
                close();
            }
        };
        const handleEscape = (event: globalThis.KeyboardEvent) => {
            if (event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            close();
            triggerRef.current?.focus();
        };
        const layerObserver = new MutationObserver((mutations) => {
            const overlayOpened = mutations.some((mutation) =>
                Array.from(mutation.addedNodes).some(
                    (node) =>
                        isOverlayLayerNode(node) &&
                        !node.contains(rootRef.current),
                ),
            );
            if (overlayOpened) {
                close();
            }
        });
        layerObserver.observe(document.body, { childList: true });
        document.addEventListener('mousedown', handlePointer);
        document.addEventListener('focusin', handleFocusIn);
        window.addEventListener('keydown', handleEscape, true);
        return () => {
            layerObserver.disconnect();
            document.removeEventListener('mousedown', handlePointer);
            document.removeEventListener('focusin', handleFocusIn);
            window.removeEventListener('keydown', handleEscape, true);
        };
    }, [open]);

    const applySelection = useCallback(
        (nextId: string, option: ComboboxOption | null) => {
            if (
                nextId !== '' &&
                !allowCustomValue &&
                (isCustomOptionId(nextId) ||
                    option?.description === 'Use custom value')
            ) {
                return;
            }

            if (value === undefined) {
                setInternalValue(nextId);
            }
            if (option && (!isCustomOptionId(option.id) || allowCustomValue)) {
                setOptionCache((prev) => ({
                    ...prev,
                    [option.id]: option,
                }));
            }
            onValueChange?.(nextId, option);
            setOpen(false);
            setQuery('');
        },
        [allowCustomValue, onValueChange, value],
    );

    const handleNativeSelectChange = (
        event: React.ChangeEvent<HTMLSelectElement>,
    ) => {
        const nextId = event.target.value;
        if (nextId !== '' && !allowCustomValue && isCustomOptionId(nextId)) {
            return;
        }
        const option =
            findOption(filtered, nextId) ??
            findOption(sourceOptions, nextId) ??
            findOption(options, nextId) ??
            optionCache[nextId] ??
            null;
        if (value === undefined) {
            setInternalValue(nextId);
        }
        onValueChange?.(nextId, option);
    };

    const selectOptions = useMemo(() => {
        const byId = new Map<string, ComboboxOption>();
        for (const option of options) {
            if (!isCustomOptionId(option.id) || allowCustomValue) {
                byId.set(option.id, option);
            }
        }
        for (const option of sourceOptions) {
            if (!isCustomOptionId(option.id) || allowCustomValue) {
                byId.set(option.id, option);
            }
        }
        for (const cached of Object.values(optionCache)) {
            if (!isCustomOptionId(cached.id) || allowCustomValue) {
                byId.set(cached.id, cached);
            }
        }
        if (selected !== '' && !byId.has(selected) && selectedOption) {
            if (!isCustomOptionId(selected) || allowCustomValue) {
                byId.set(selected, selectedOption);
            }
        }
        return [...byId.values()];
    }, [
        allowCustomValue,
        optionCache,
        options,
        selected,
        selectedOption,
        sourceOptions,
    ]);

    const onTriggerKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
        if (disabled) {
            return;
        }
        if (
            event.key === 'ArrowDown' ||
            event.key === 'Enter' ||
            event.key === ' '
        ) {
            event.preventDefault();
            setOpen(true);
        }
    };

    const onPanelKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (
            event.key.length === 1 &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.altKey &&
            event.target !== searchRef.current
        ) {
            event.preventDefault();
            searchRef.current?.focus();
            setQuery((current) => current + event.key);
            return;
        }
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setHighlightedIndex((index) =>
                filtered.length === 0
                    ? 0
                    : Math.min(index + 1, filtered.length - 1),
            );
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setHighlightedIndex((index) => Math.max(index - 1, 0));
            return;
        }
        if (event.key === 'Enter' || event.key === 'Tab') {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
            const option = filtered[highlightedIndex];
            if (!option) {
                return;
            }
            if (event.key === 'Tab') {
                event.preventDefault();
            }
            applySelection(option.id, option);
        }
    };

    const runAddAction = () => {
        setOpen(false);
        setQuery('');
        triggerRef.current?.focus();
        addAction?.onClick?.();
    };

    const addActionControl =
        addAction && (addAction.href || addAction.onClick) ? (
            addAction.href ? (
                <a
                    href={addAction.href}
                    data-quick-add-action=""
                    aria-label={`Add ${label}`}
                    className="inline-flex shrink-0 items-center gap-1 text-sm font-medium text-brand-green hover:underline focus-visible:rounded-sm focus-visible:ring-2 focus-visible:ring-brand-green/40 focus-visible:outline-none"
                >
                    <Plus className="size-3.5" aria-hidden="true" />
                    <span>
                        {normalizeAddLabel(addAction.label).replace(
                            /^\+\s*/,
                            '',
                        )}
                    </span>
                </a>
            ) : (
                <button
                    type="button"
                    data-quick-add-action=""
                    aria-label={`Add ${label}`}
                    className="inline-flex shrink-0 items-center gap-1 text-sm font-medium text-brand-green hover:underline focus-visible:rounded-sm focus-visible:ring-2 focus-visible:ring-brand-green/40 focus-visible:outline-none"
                    onClick={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        runAddAction();
                    }}
                >
                    <Plus className="size-3.5" aria-hidden="true" />
                    <span>
                        {normalizeAddLabel(addAction.label).replace(
                            /^\+\s*/,
                            '',
                        )}
                    </span>
                </button>
            )
        ) : null;

    const showSearchingIndicator =
        filtered.length === 0 &&
        ((loading && (query.trim() !== '' || initialRemoteOptions === null)) ||
            (Boolean(searchUrl) &&
                query.trim() === '' &&
                initialRemoteOptions === null &&
                searchError === null));

    const panel =
        open && panelContainer !== null
            ? createPortal(
                  <div
                      ref={panelRef}
                      data-searchable-combobox-panel=""
                      data-placement={panelPosition?.placement}
                      className="pointer-events-auto z-50 flex flex-col overflow-hidden rounded-md border border-input bg-popover text-popover-foreground shadow-md"
                      style={{
                          position: panelPosition?.strategy ?? 'fixed',
                          top: panelPosition?.top ?? 0,
                          left: panelPosition?.left ?? 0,
                          width: panelPosition?.width,
                          maxHeight: panelPosition?.maxHeight,
                          visibility:
                              panelPosition === null || panelPosition.hidden
                                  ? 'hidden'
                                  : undefined,
                      }}
                      onPointerDown={(event) => event.stopPropagation()}
                      onMouseDown={(event) => event.stopPropagation()}
                      onKeyDown={onPanelKeyDown}
                  >
                      <div className="shrink-0 border-b border-input p-2">
                          <Input
                              ref={searchRef}
                              id={panelSearchId}
                              type="search"
                              value={query}
                              onChange={(event) => setQuery(event.target.value)}
                              placeholder={`Search ${fieldNoun}…`}
                              autoComplete="off"
                              disabled={disabled}
                              aria-controls={listboxId}
                              aria-autocomplete="list"
                          />
                      </div>
                      <div
                          id={listboxId}
                          role="listbox"
                          aria-labelledby={`${id}-label`}
                          ref={listRef}
                          className="min-h-0 flex-1 overflow-y-auto overscroll-contain p-1"
                      >
                          {showSearchingIndicator ? (
                              <p className="px-2 py-3 text-sm text-muted-foreground">
                                  Searching…
                              </p>
                          ) : null}
                          {!showSearchingIndicator && filtered.length === 0 ? (
                              <p className="px-2 py-3 text-sm text-muted-foreground">
                                  {emptyMessage}
                              </p>
                          ) : null}
                          {!showSearchingIndicator
                              ? filtered.map((option, index) => (
                                    <div
                                        key={option.id}
                                        role="option"
                                        aria-selected={option.id === selected}
                                        id={`${listboxId}-option-${option.id}`}
                                        className={cn(
                                            'cursor-pointer rounded-sm px-2 py-1.5 text-sm outline-none',
                                            index === highlightedIndex &&
                                                'bg-accent text-accent-foreground',
                                            option.id === selected &&
                                                'font-medium',
                                        )}
                                        onMouseEnter={() =>
                                            setHighlightedIndex(index)
                                        }
                                        onMouseDown={(event) => {
                                            event.preventDefault();
                                        }}
                                        onClick={() =>
                                            applySelection(option.id, option)
                                        }
                                    >
                                        <span className="block truncate">
                                            {option.label}
                                        </span>
                                        {option.description ? (
                                            <span className="block truncate text-xs text-muted-foreground">
                                                {option.description}
                                            </span>
                                        ) : null}
                                    </div>
                                ))
                              : null}
                      </div>
                      {searchError && filtered.length === 0 ? (
                          <p
                              className="shrink-0 border-t border-input px-2 py-2 text-xs text-destructive"
                              role="alert"
                          >
                              {searchError}
                          </p>
                      ) : null}
                  </div>,
                  panelContainer,
              )
            : null;

    const labelRow = (
        <div
            ref={labelRowRef}
            className="flex min-h-5 items-center justify-between gap-2"
            data-searchable-combobox-label-row={id}
        >
            <Label
                htmlFor={id}
                required={required}
                className="min-w-0 truncate"
            >
                {label}
            </Label>
            {addActionControl}
        </div>
    );

    if (showEmptyState) {
        return (
            <div className={cn('space-y-2', className)}>
                {labelRow}
                <div className="min-w-0 space-y-2 rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                    <p>{emptyMessage}</p>
                </div>
                <select
                    id={id}
                    name={name}
                    required={required}
                    disabled
                    className="sr-only"
                    value=""
                    tabIndex={-1}
                    aria-hidden="true"
                >
                    <option value="">{resolvedPlaceholder}</option>
                </select>
                {error ? (
                    <p className="text-sm text-destructive" role="alert">
                        {error}
                    </p>
                ) : null}
            </div>
        );
    }

    return (
        <div className={cn('space-y-2', className)} ref={rootRef}>
            {labelRow}
            <div className="relative min-w-0" ref={anchorRef}>
                <div className="flex gap-1">
                    <button
                        type="button"
                        ref={triggerRef}
                        role="combobox"
                        id={`${id}-trigger`}
                        disabled={disabled}
                        aria-expanded={open}
                        aria-controls={listboxId}
                        aria-haspopup="listbox"
                        aria-labelledby={`${id}-label`}
                        aria-required={required ? 'true' : undefined}
                        aria-invalid={error ? 'true' : undefined}
                        aria-describedby={error ? `${id}-error` : undefined}
                        className={cn(
                            'flex h-9 min-w-0 flex-1 items-center justify-between gap-2 rounded-md border border-input bg-background px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive aria-invalid:ring-destructive/20',
                            !selectedOption && 'text-muted-foreground',
                        )}
                        onClick={() => {
                            if (!disabled) {
                                setOpen((wasOpen) => !wasOpen);
                            }
                        }}
                        onKeyDown={onTriggerKeyDown}
                    >
                        <span className="truncate text-left">
                            {selected !== ''
                                ? selectedLabel
                                : resolvedPlaceholder}
                        </span>
                        <ChevronDown
                            className={cn(
                                'size-4 shrink-0 opacity-50 transition-transform',
                                open && 'rotate-180',
                            )}
                        />
                    </button>
                    {clearable && selected !== '' && !disabled ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="size-9 shrink-0"
                            aria-label={`Clear ${label}`}
                            onClick={() => {
                                applySelection('', null);
                            }}
                        >
                            <X className="size-4" />
                        </Button>
                    ) : null}
                </div>

                {panel}

                <select
                    id={id}
                    name={name}
                    required={required}
                    disabled={disabled}
                    className="sr-only"
                    tabIndex={-1}
                    aria-hidden="true"
                    value={selected}
                    onChange={handleNativeSelectChange}
                >
                    <option value="" disabled={required}>
                        {resolvedPlaceholder}
                    </option>
                    {selectOptions.map((option) => (
                        <option key={option.id} value={option.id}>
                            {option.label}
                        </option>
                    ))}
                </select>
            </div>
            <span id={`${id}-label`} className="sr-only">
                {label}
            </span>
            {error ? (
                <p
                    id={`${id}-error`}
                    className="text-sm text-destructive"
                    role="alert"
                >
                    {error}
                </p>
            ) : null}
        </div>
    );
}

function scopeKeyForFetch(scope: SelectOptionCacheScope): string {
    return [
        scope.userId ?? '',
        scope.ownerId ?? '',
        scope.companyId ?? '',
        scope.branchId ?? '',
        scope.endpoint,
        scope.paramsKey,
    ].join('|');
}
