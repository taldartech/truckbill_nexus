# Select Option Preload Architecture

## Goals

1. Load initial authorized options during page/form mount — not on first dropdown open.
2. Opening a preloaded dropdown must not show Searching or re-fetch identical initial pages.
3. Large masters use server-side search with limited pages; never download the full master set.
4. Cache keys isolate user / company / branch / endpoint / filters.
5. Deduplicate in-flight requests; cancel stale searches; protect against stale responses.

## Module

`resources/js/lib/select-option-cache.ts`

- Initial-page cache TTL: 5 minutes.
- Search-result cache TTL: 90 seconds.
- `dedupeSelectFetch()` shares identical in-flight promises.
- `invalidateSelectOptionCaches({ companyId, branchId, endpoint })` after Quick Create.
- `clearAllSelectOptionCaches()` on logout (`user-menu-content.tsx`).

## SearchableCombobox lifecycle

1. **Mount:** if `searchUrl` + mappers exist, read cache or fetch empty-query page (includes `selected_id` on the wire so edit forms retain the persisted row).
2. **Open:** show `initialRemoteOptions` (or Inertia `options`) immediately; do not refetch when initial options already exist.
3. **Type:** debounce 200ms; prefer search cache; otherwise remote search. Keep prior list visible unless there are zero rows and a request is outstanding.
4. **Clear query:** restore initial options immediately.
5. **Close:** clear temporary query / search results; **retain** initial options and selection cache.

## Searching indicator

Shown only when a genuine request is outstanding **and** there are no usable options to display (empty list). Never: options → Searching → same options on mere open.

## Security

Cache identity includes authenticated user id, active company, active branch, endpoint, and stable params. Changing company/branch yields a different key. Logout clears all caches.
