import type { Locator, Page } from '@playwright/test';

/**
 * Combobox Quick Add sits on the field label row. The accessible name is
 * `Add {field label}` because the control exposes `aria-label="Add ${label}"`.
 */
export function quickAddAction(
    scope: Page | Locator,
    fieldId: string,
): Locator {
    return scope
        .locator(`[data-searchable-combobox-label-row="${fieldId}"]`)
        .locator('[data-quick-add-action]');
}
