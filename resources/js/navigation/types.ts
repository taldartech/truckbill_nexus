import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type NavLink = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    /**
     * Path prefixes that keep this item active on create/edit/show/print
     * and related operational subpages. Exact href path is always matched.
     */
    match?: string[];
    /**
     * When set, the link only wins active scoring when these query params
     * are present on the current URL (e.g. voucher_type, report).
     */
    matchQuery?: Record<string, string | string[]>;
};

/**
 * Maximum sidebar depth is strictly two levels:
 * - Level 1: Category (or pinned direct link)
 * - Level 2: Direct child links (`items`)
 */
export type NavCategory = {
    id: string;
    label: string;
    icon?: LucideIcon | null;
    items: NavLink[];
    /** When true, items render directly without a collapsible heading. */
    pinned?: boolean;
};

export type NavWorkspace = 'branch' | 'owner' | 'admin';
