import { useCallback, useEffect, useMemo, useState } from 'react';
import { categoryContainsActive } from '@/navigation/active';
import type { NavCategory, NavWorkspace } from '@/navigation/types';

/**
 * Single-level accordion expansion for Branch / Owner / Admin sidebars.
 *
 * - Categories are collapsed by default on Dashboard.
 * - Only one Level-1 category may be open at a time.
 * - The category containing the active route opens automatically.
 * - Workspace / company scope changes reset manual accordion state.
 */
export function useNavExpansion(options: {
    workspace: NavWorkspace;
    scopeId?: string | null;
    categories: NavCategory[];
    activeHref: string | null;
    pathname: string;
}): {
    isExpanded: (categoryId: string) => boolean;
    setExpanded: (categoryId: string, open: boolean) => void;
} {
    const scopeKey = `${options.workspace}:${options.scopeId ?? 'global'}`;

    const activeCategoryId = useMemo(() => {
        const match = options.categories.find(
            (category) =>
                !category.pinned &&
                categoryContainsActive(
                    category,
                    options.activeHref,
                    options.pathname,
                ),
        );

        return match?.id ?? null;
    }, [options.activeHref, options.categories, options.pathname]);

    const [openCategoryId, setOpenCategoryId] = useState<string | null>(
        activeCategoryId,
    );

    useEffect(() => {
        setOpenCategoryId(activeCategoryId);
    }, [scopeKey, activeCategoryId]);

    const isExpanded = useCallback(
        (categoryId: string): boolean => openCategoryId === categoryId,
        [openCategoryId],
    );

    const setExpanded = useCallback((categoryId: string, open: boolean) => {
        setOpenCategoryId((current) => {
            if (open) {
                return categoryId;
            }

            return current === categoryId ? null : current;
        });
    }, []);

    return { isExpanded, setExpanded };
}
