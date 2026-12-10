import { expect, type Locator, type Page } from '@playwright/test';

export type LayoutBox = {
    x: number;
    y: number;
    width: number;
    height: number;
};

export function boxesIntersect(a: LayoutBox, b: LayoutBox): boolean {
    return !(
        a.x + a.width <= b.x ||
        b.x + b.width <= a.x ||
        a.y + a.height <= b.y ||
        b.y + b.height <= a.y
    );
}

export async function boundingBoxOf(locator: Locator): Promise<LayoutBox> {
    const box = await locator.boundingBox();
    if (!box) {
        throw new Error('Expected element to have a bounding box');
    }

    return box;
}

/** Document-level horizontal overflow (PageShell must not clip this away). */
export async function assertNoDocumentHorizontalOverflow(
    page: Page,
    tolerancePx = 2,
): Promise<void> {
    const overflow = await page.evaluate(() => {
        const root = document.documentElement;
        const body = document.body;

        return {
            scrollWidth: Math.max(root.scrollWidth, body.scrollWidth),
            clientWidth: root.clientWidth,
        };
    });

    expect(
        overflow.scrollWidth,
        'document must not have unintended horizontal overflow',
    ).toBeLessThanOrEqual(overflow.clientWidth + tolerancePx);
}

export async function assertPrimaryActionsInViewport(
    page: Page,
    primaryAction: Locator,
): Promise<void> {
    const viewport = page.viewportSize();
    if (!viewport) {
        throw new Error('Missing viewport');
    }

    if ((await primaryAction.count()) === 0) {
        return;
    }

    const action = primaryAction.first();
    await expect(action).toBeVisible();
    await action.scrollIntoViewIfNeeded();
    const box = await boundingBoxOf(action);
    expect(box.y + box.height).toBeLessThanOrEqual(viewport.height + 2);
    expect(box.x + box.width).toBeLessThanOrEqual(viewport.width + 2);
}

export async function assertVisibleLabelsForControls(
    page: Page,
    controlSelector: string,
    minVisible = 1,
): Promise<void> {
    const controls = page.locator(controlSelector);
    const count = await controls.count();
    if (count === 0) {
        return;
    }

    const sample = Math.min(count, minVisible);
    for (let index = 0; index < sample; index++) {
        const control = controls.nth(index);
        await expect(control).toBeVisible();
        const id = await control.getAttribute('id');
        if (id) {
            const labelRow = page.locator(
                `[data-searchable-combobox-label-row="${id}"]`,
            );
            if ((await labelRow.count()) > 0) {
                await expect(labelRow.first()).toBeVisible();
            } else {
                const label = page.locator(`label[for="${id}"]`);
                if ((await label.count()) > 0) {
                    await expect(label.first()).toBeVisible();
                }
            }
        }
    }
}

export async function assertInputsDoNotOverlap(
    page: Page,
    selector: string,
): Promise<void> {
    const fields = page.locator(selector);
    const count = await fields.count();
    if (count < 2) {
        return;
    }

    const boxes: LayoutBox[] = [];
    for (let index = 0; index < count; index++) {
        const field = fields.nth(index);
        if (!(await field.isVisible())) {
            continue;
        }
        boxes.push(await boundingBoxOf(field));
    }

    for (let a = 0; a < boxes.length; a++) {
        for (let b = a + 1; b < boxes.length; b++) {
            const first = boxes[a];
            const second = boxes[b];
            const verticalGap =
                first.y + first.height <= second.y
                    ? second.y - (first.y + first.height)
                    : second.y + second.height <= first.y
                      ? first.y - (second.y + second.height)
                      : 0;
            if (verticalGap < 4 && boxesIntersect(first, second)) {
                expect(
                    boxesIntersect(first, second),
                    'visible inputs should not overlap',
                ).toBe(false);
            }
        }
    }
}

export async function assertQuickAddAccessible(
    page: Page,
    fieldId: string,
): Promise<void> {
    const labelRow = page.locator(
        `[data-searchable-combobox-label-row="${fieldId}"]`,
    );
    const rowAdd = labelRow.locator('[data-quick-add-action]');
    if ((await rowAdd.count()) > 0) {
        const add = rowAdd.first();
        await expect(add).toBeVisible();
        await expect(add).toBeEnabled();
        const trigger = page.locator(`#${fieldId}-trigger`);
        if ((await trigger.count()) > 0) {
            const addBox = await boundingBoxOf(add);
            const triggerBox = await boundingBoxOf(trigger);
            expect(boxesIntersect(addBox, triggerBox)).toBe(false);
        }

        return;
    }

    const groupAdd = page
        .locator(`#${fieldId}-trigger`)
        .locator(
            'xpath=ancestor::*[@data-quick-add-control][1]//button[@data-quick-add-action]',
        );
    if ((await groupAdd.count()) === 0) {
        return;
    }
    await expect(groupAdd.first()).toBeVisible();
    await expect(groupAdd.first()).toBeEnabled();
}

export async function assertTablesScrollInContainers(
    page: Page,
): Promise<void> {
    const regions = page.locator(
        '[role="region"][aria-label], .app-index-list-card__body, [data-responsive-table-scroll]',
    );
    const count = await regions.count();
    for (let index = 0; index < Math.min(count, 6); index++) {
        const region = regions.nth(index);
        if (!(await region.isVisible())) {
            continue;
        }
        const hasTable = (await region.locator('table').count()) > 0;
        if (!hasTable) {
            continue;
        }
        const scrollMetrics = await region.evaluate((element) => {
            const style = window.getComputedStyle(element);
            return {
                overflowX: style.overflowX,
                scrollWidth: element.scrollWidth,
                clientWidth: element.clientWidth,
            };
        });
        const allowsScroll =
            scrollMetrics.overflowX === 'auto' ||
            scrollMetrics.overflowX === 'scroll' ||
            scrollMetrics.scrollWidth <= scrollMetrics.clientWidth + 2;
        expect(
            allowsScroll,
            'wide tables should scroll inside a container, not expand the page',
        ).toBe(true);
    }
}

export async function assertNavigationUsable(page: Page): Promise<void> {
    const topbar = page.getByTestId('app-topbar');
    await expect(topbar).toBeVisible();
    const viewport = page.viewportSize();
    if (!viewport) {
        return;
    }
    const box = await boundingBoxOf(topbar);
    expect(box.width).toBeGreaterThan(viewport.width * 0.5);
    if (viewport.width < 768) {
        const menu = page.getByRole('button', { name: /menu|navigation/i });
        if ((await menu.count()) > 0) {
            await expect(menu.first()).toBeVisible();
        }
    }
}

export async function assertNoObviousLayoutFaults(
    page: Page,
    options?: {
        primaryAction?: Locator;
        quickAddFieldIds?: string[];
        inputOverlapSelector?: string;
        skipDocumentOverflow?: boolean;
    },
): Promise<void> {
    if (options?.skipDocumentOverflow !== true) {
        await assertNoDocumentHorizontalOverflow(page);
    }
    if (options?.primaryAction) {
        await assertPrimaryActionsInViewport(page, options.primaryAction);
    }
    await assertNavigationUsable(page);
    await assertTablesScrollInContainers(page);
    if (options?.quickAddFieldIds) {
        for (const fieldId of options.quickAddFieldIds) {
            await assertQuickAddAccessible(page, fieldId);
        }
    }
    if (options?.inputOverlapSelector) {
        await assertInputsDoNotOverlap(page, options.inputOverlapSelector);
    }
}
