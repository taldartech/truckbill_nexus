import { router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { cn, toUrl } from '@/lib/utils';
import { useAppNavigation } from '@/navigation/use-app-navigation';
import type { NavCategory } from '@/navigation/types';

type PaletteEntry = {
    key: string;
    label: string;
    group: string;
    href: string;
};

function flattenNavigation(categories: NavCategory[]): PaletteEntry[] {
    const entries: PaletteEntry[] = [];

    categories.forEach((category) => {
        category.items.forEach((link, index) => {
            const href = toUrl(link.href);
            entries.push({
                key: `${category.id}:${index}:${href}`,
                label: link.title,
                group: category.label,
                href,
            });
        });
    });

    return entries;
}

function isPaletteShortcut(event: KeyboardEvent): boolean {
    if (event.repeat || event.altKey || event.key.toLowerCase() !== 'k') {
        return false;
    }

    return event.metaKey || event.ctrlKey;
}

/**
 * Sidebar search for the current portal.
 * Lists only items `useAppNavigation` already filtered for this user.
 */
export function NavCommandPalette() {
    const { categories } = useAppNavigation();
    const items = useMemo(() => flattenNavigation(categories), [categories]);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const listId = useId();
    const inputRef = useRef<HTMLInputElement>(null);
    const optionRefs = useRef<Array<HTMLButtonElement | null>>([]);
    const openRef = useRef(false);
    const restoreFocusRef = useRef<HTMLElement | null>(null);
    openRef.current = open;

    const filtered = useMemo(() => {
        const needle = query.trim().toLowerCase();

        if (needle === '') {
            return items;
        }

        return items.filter((item) =>
            item.label.toLowerCase().includes(needle),
        );
    }, [items, query]);

    const selectedIndex =
        filtered.length === 0 ? 0 : Math.min(activeIndex, filtered.length - 1);
    const activeOptionId =
        filtered.length > 0 ? `${listId}-option-${selectedIndex}` : undefined;

    useEffect(() => {
        function onKeyDown(event: KeyboardEvent) {
            if (!isPaletteShortcut(event)) {
                return;
            }

            event.preventDefault();

            if (openRef.current) {
                setOpen(false);
                setQuery('');
                setActiveIndex(0);

                return;
            }

            const active = document.activeElement;
            restoreFocusRef.current =
                active instanceof HTMLElement ? active : null;
            setQuery('');
            setActiveIndex(0);
            setOpen(true);
        }

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    useEffect(() => {
        if (!open) {
            return;
        }

        optionRefs.current[selectedIndex]?.scrollIntoView({
            block: 'nearest',
        });
    }, [open, selectedIndex]);

    function close() {
        setOpen(false);
        setQuery('');
        setActiveIndex(0);
    }

    function visit(href: string) {
        close();
        router.visit(href);
    }

    function move(delta: number) {
        if (filtered.length === 0) {
            return;
        }

        setActiveIndex((current) => {
            const bounded = Math.min(current, filtered.length - 1);
            const next = bounded + delta;

            if (next < 0) {
                return filtered.length - 1;
            }

            if (next >= filtered.length) {
                return 0;
            }

            return next;
        });
    }

    return (
        <>
            <button
                type="button"
                className="inline-flex items-center gap-2 rounded-md border border-border bg-background px-2.5 py-1.5 text-sm text-muted-foreground outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                aria-label="Search navigation"
                aria-keyshortcuts="Control+K Meta+K"
                aria-haspopup="dialog"
                data-testid="nav-command-search"
                onClick={(event) => {
                    restoreFocusRef.current = event.currentTarget;
                    setQuery('');
                    setActiveIndex(0);
                    setOpen(true);
                }}
            >
                <Search className="size-4" aria-hidden />
                <span className="hidden sm:inline">Search</span>
                <kbd className="hidden rounded border bg-muted px-1.5 py-0.5 font-mono text-[10px] leading-none text-muted-foreground md:inline">
                    ⌘K
                </kbd>
            </button>

            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (next) {
                        setOpen(true);
                        return;
                    }

                    close();
                }}
            >
                <DialogContent
                    className="gap-3 p-3 sm:max-w-lg sm:p-4"
                    data-testid="nav-command-palette"
                    onOpenAutoFocus={(event) => {
                        event.preventDefault();
                        inputRef.current?.focus();
                    }}
                    onCloseAutoFocus={(event) => {
                        const node = restoreFocusRef.current;
                        restoreFocusRef.current = null;

                        if (!node?.isConnected) {
                            return;
                        }

                        event.preventDefault();
                        node.focus();
                    }}
                >
                    <DialogHeader className="pr-8">
                        <DialogTitle>Search navigation</DialogTitle>
                        <DialogDescription>
                            Pages already in this portal menu.
                        </DialogDescription>
                    </DialogHeader>

                    <Input
                        ref={inputRef}
                        value={query}
                        role="combobox"
                        aria-expanded={open}
                        aria-controls={listId}
                        aria-activedescendant={activeOptionId}
                        aria-autocomplete="list"
                        placeholder="Filter by name"
                        onChange={(event) => {
                            setQuery(event.target.value);
                            setActiveIndex(0);
                        }}
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowDown') {
                                event.preventDefault();
                                move(1);
                            } else if (event.key === 'ArrowUp') {
                                event.preventDefault();
                                move(-1);
                            } else if (event.key === 'Enter') {
                                event.preventDefault();
                                const selected = filtered[selectedIndex];

                                if (selected) {
                                    visit(selected.href);
                                }
                            }
                        }}
                    />

                    <ul
                        id={listId}
                        role="listbox"
                        aria-label="Navigation pages"
                        className="max-h-80 overflow-y-auto rounded-md border border-border"
                    >
                        {filtered.length === 0 ? (
                            <li className="px-3 py-6 text-center text-sm text-muted-foreground">
                                No matching menu items.
                            </li>
                        ) : (
                            filtered.map((item, index) => {
                                const selected = index === selectedIndex;

                                return (
                                    <li key={item.key} role="presentation">
                                        <button
                                            type="button"
                                            id={`${listId}-option-${index}`}
                                            role="option"
                                            aria-selected={selected}
                                            tabIndex={-1}
                                            ref={(node) => {
                                                optionRefs.current[index] =
                                                    node;
                                            }}
                                            className={cn(
                                                'flex w-full items-baseline gap-2 px-3 py-2 text-left text-sm outline-none',
                                                selected
                                                    ? 'bg-muted text-foreground'
                                                    : 'hover:bg-muted/60',
                                            )}
                                            onMouseEnter={() =>
                                                setActiveIndex(index)
                                            }
                                            onClick={() => visit(item.href)}
                                        >
                                            <span className="min-w-0 flex-1 truncate font-medium">
                                                {item.label}
                                            </span>
                                            <span className="shrink-0 text-xs text-muted-foreground">
                                                {item.group}
                                            </span>
                                        </button>
                                    </li>
                                );
                            })
                        )}
                    </ul>

                    <p className="text-xs text-muted-foreground">
                        ↑↓ move · Enter open · Esc close
                    </p>
                </DialogContent>
            </Dialog>
        </>
    );
}
