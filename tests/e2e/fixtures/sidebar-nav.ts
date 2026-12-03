import { expect, type Locator, type Page } from '@playwright/test';

export function sidebarRoot(page: Page): Locator {
    return page.locator('[data-sidebar="sidebar"]').first();
}

/**
 * Accordion categories start collapsed. Expand a Level-1 category
 * trigger when asserting or clicking its Level-2 child links.
 */
export async function ensureSidebarCategoryExpanded(
    sidebar: Locator,
    label: string,
): Promise<void> {
    const trigger = sidebar.getByRole('button', { name: label, exact: true });
    await expect(trigger).toBeVisible({ timeout: 10_000 });

    if ((await trigger.getAttribute('data-state')) !== 'open') {
        await trigger.click();
    }

    await expect(trigger).toHaveAttribute('data-state', 'open');
}

export async function expectSidebarLinkVisible(
    sidebar: Locator,
    categoryLabel: string,
    linkLabel: string,
): Promise<void> {
    await ensureSidebarCategoryExpanded(sidebar, categoryLabel);

    await expect(
        sidebar.getByRole('link', { name: linkLabel, exact: true }),
    ).toBeVisible();
}
