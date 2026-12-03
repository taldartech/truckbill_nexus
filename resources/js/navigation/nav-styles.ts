/**
 * Central two-level hierarchy styles for Branch / Owner / Admin sidebars.
 * Maximum depth: Level 1 (Category or Pinned Direct Link) -> Level 2 (Child Link).
 */
export const navStyles = {
    categoryTrigger:
        'flex h-9 w-full items-center gap-2.5 rounded-md px-2.5 text-[14px] leading-none font-semibold text-sidebar-foreground/80 outline-none transition-colors hover:bg-sidebar-accent/70 hover:text-sidebar-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring',
    categoryTriggerActive:
        'text-sidebar-foreground font-semibold hover:text-sidebar-foreground',
    categoryIcon: 'size-[18px] shrink-0 opacity-90',
    categoryChevron: 'size-4 shrink-0 opacity-55',

    /** Direct Level-1 link (e.g. pinned Dashboard). */
    primaryLink:
        'flex h-9 w-full items-center gap-2.5 rounded-md px-2.5 text-[14px] leading-none font-semibold text-sidebar-foreground outline-none transition-colors hover:bg-sidebar-accent hover:text-sidebar-accent-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring data-[active=true]:bg-sidebar-accent data-[active=true]:font-semibold data-[active=true]:text-sidebar-accent-foreground data-[active=true]:shadow-[inset_3px_0_0_0_var(--sidebar-primary)]',
    primaryIcon: 'size-[18px] shrink-0',

    /** Indented Level-2 child list under a Level-1 category (guide line). */
    childList:
        'ml-3 flex min-w-0 flex-col gap-0.5 border-l border-sidebar-border py-0.5 pl-3',

    childLink:
        'relative flex h-7 w-full items-center gap-2 rounded-md px-2 text-[13px] leading-none font-medium text-sidebar-foreground/85 outline-none transition-colors hover:bg-sidebar-accent/80 hover:text-sidebar-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring data-[active=true]:bg-sidebar-accent data-[active=true]:font-semibold data-[active=true]:text-sidebar-accent-foreground data-[active=true]:shadow-[inset_3px_0_0_0_var(--sidebar-primary)]',
    childIcon: 'size-4 shrink-0 opacity-80',
} as const;
