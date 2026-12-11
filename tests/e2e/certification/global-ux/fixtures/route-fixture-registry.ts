import type { RouteFixtureEntry } from './load-route-fixtures';

/** Dynamic sweep modules (matches route-inventory `module` for tier=dynamic). */
export const DYNAMIC_SWEEP_MODULES = [
    'branch',
    'broker',
    'partload',
    'accounting',
    'owner',
    'admin',
    'auth',
] as const;

export type DynamicSweepModule = (typeof DYNAMIC_SWEEP_MODULES)[number];

export function groupFixturesByModule(
    entries: RouteFixtureEntry[],
): Map<string, RouteFixtureEntry[]> {
    const map = new Map<string, RouteFixtureEntry[]>();
    for (const entry of entries) {
        const list = map.get(entry.module) ?? [];
        list.push(entry);
        map.set(entry.module, list);
    }

    return map;
}

export function filterSweepModules(
    modules: readonly string[] | undefined,
): Set<DynamicSweepModule> | null {
    if (!modules || modules.length === 0) {
        return null;
    }

    const allowed = new Set<DynamicSweepModule>();
    for (const raw of modules) {
        const normalized = raw.trim().toLowerCase();
        if (
            (DYNAMIC_SWEEP_MODULES as readonly string[]).includes(normalized)
        ) {
            allowed.add(normalized as DynamicSweepModule);
        }
    }

    return allowed;
}