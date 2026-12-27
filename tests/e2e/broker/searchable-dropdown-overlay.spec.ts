import { expect, test, type Locator, type Page } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../fixtures/broker-workflow';
import { quickAddAction } from '../fixtures/quick-add';

const SCREENSHOTS = 'storage/visual-certification/searchable-dropdown-overlay';
const LAPTOP_WIDTHS = [1280, 1366, 1440] as const;
const PANEL = '[data-searchable-combobox-panel]';

type Geometry = {
    field: { top: number; bottom: number; left: number; width: number };
    /** Top of the label row (label + Add action); upward panels end above it. */
    labelTop: number;
    panel: {
        top: number;
        bottom: number;
        left: number;
        right: number;
        width: number;
    };
    placement: string | null;
    viewport: { width: number; height: number };
};

async function panelGeometry(page: Page, fieldId: string): Promise<Geometry> {
    return page.evaluate(
        ({ id, selector }) => {
            const trigger = document.getElementById(`${id}-trigger`);
            const field = trigger?.parentElement?.getBoundingClientRect();
            const labelRow = document
                .querySelector(`[data-searchable-combobox-label-row="${id}"]`)
                ?.getBoundingClientRect();
            const panelElement = document.querySelector<HTMLElement>(selector);
            const panel = panelElement?.getBoundingClientRect();
            if (!field || !panel) {
                throw new Error(`Missing field or panel for ${id}`);
            }

            return {
                field: {
                    top: field.top,
                    bottom: field.bottom,
                    left: field.left,
                    width: field.width,
                },
                labelTop: Math.min(labelRow?.top ?? field.top, field.top),
                panel: {
                    top: panel.top,
                    bottom: panel.bottom,
                    left: panel.left,
                    right: panel.right,
                    width: panel.width,
                },
                placement: panelElement?.dataset.placement ?? null,
                viewport: {
                    width: document.documentElement.clientWidth,
                    height: window.innerHeight,
                },
            };
        },
        { id: fieldId, selector: PANEL },
    );
}

/** The open panel is attached to its field: same left edge and width, directly below or above (clear of the label row), on screen. */
async function expectAnchored(
    page: Page,
    fieldId: string,
    placement?: 'below' | 'above',
): Promise<void> {
    await expect(page.locator(PANEL)).toHaveCount(1);
    await expect(page.locator(PANEL)).toBeVisible();

    // Positioning settles on the next animation frame after a scroll or resize.
    await expect(async () => {
        const geometry = await panelGeometry(page, fieldId);
        const { field, panel, viewport } = geometry;

        expect(Math.abs(panel.left - field.left)).toBeLessThanOrEqual(1);
        expect(Math.abs(panel.width - field.width)).toBeLessThanOrEqual(1);
        if (placement) {
            expect(geometry.placement).toBe(placement);
        }
        if (geometry.placement === 'above') {
            expect(
                Math.abs(geometry.labelTop - panel.bottom - 4),
            ).toBeLessThanOrEqual(2);
        } else {
            expect(Math.abs(panel.top - field.bottom - 4)).toBeLessThanOrEqual(
                2,
            );
        }
        expect(panel.top).toBeGreaterThanOrEqual(0);
        expect(panel.bottom).toBeLessThanOrEqual(viewport.height);
        expect(panel.left).toBeGreaterThanOrEqual(0);
        expect(panel.right).toBeLessThanOrEqual(viewport.width);
    }).toPass({ timeout: 3_000 });
}

function addButtonFor(scope: Page | Locator, fieldId: string): Locator {
    return quickAddAction(scope, fieldId);
}

async function expectFocusInsideTopDialog(page: Page): Promise<void> {
    const focusInTopDialog = await page.evaluate(() => {
        const dialogs = Array.from(
            document.querySelectorAll<HTMLElement>('[role="dialog"]'),
        );
        const top = dialogs.at(-1);

        return Boolean(top && top.contains(document.activeElement));
    });
    expect(focusInTopDialog).toBe(true);
}

test.describe('Searchable dropdown anchoring and overlay lifecycle', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    for (const width of LAPTOP_WIDTHS) {
        test(`page dropdown stays anchored through scroll, resize and viewport edges at ${width}px`, async ({
            page,
        }) => {
            test.setTimeout(120_000);
            await page.setViewportSize({ width, height: 800 });
            await loginAndEnterBrokerBranch(page);
            await page.goto('/lorry-receipts/create');
            const trigger = page.locator('#vehicle_id-trigger');
            await expect(trigger).toBeVisible();

            // Select an initial vehicle so the full scrollable Bilty form expands (Truck-First §5),
            // then test #vehicle_id dropdown anchoring across window scroll, resize, and edge flip.
            await trigger.click();
            await page.locator(`${PANEL} [role="option"]`).first().click();
            await expect(page.locator('#lr_number')).toBeVisible();

            await trigger.click();
            await expectAnchored(page, 'vehicle_id', 'below');
            await page.screenshot({
                path: `${SCREENSHOTS}/bilty-open-${width}.png`,
            });

            const before = await panelGeometry(page, 'vehicle_id');
            await page.mouse.move(Math.round(width / 2), 700);
            await page.mouse.wheel(0, 160);
            await expect
                .poll(
                    async () =>
                        (await panelGeometry(page, 'vehicle_id')).field.top,
                )
                .toBeLessThan(before.field.top - 50);
            await expectAnchored(page, 'vehicle_id');

            await page.setViewportSize({ width: width - 120, height: 800 });
            await expectAnchored(page, 'vehicle_id');
            await page.setViewportSize({ width, height: 800 });

            // Scrolling the long option list stays inside the panel.
            const list = page.locator(`${PANEL} [role="listbox"]`);
            const scrollable = await list.evaluate(
                (element) => element.scrollHeight > element.clientHeight,
            );
            if (scrollable) {
                await list.hover();
                await page.mouse.wheel(0, 120);
                await expect
                    .poll(() => list.evaluate((element) => element.scrollTop))
                    .toBeGreaterThan(0);
                await expectAnchored(page, 'vehicle_id');
            }

            await page.keyboard.press('Escape');
            await expect(page.locator(PANEL)).toHaveCount(0);

            // Near the bottom edge the panel flips above and stays on screen.
            await page.evaluate(() => window.scrollTo(0, 0));
            const box = (await trigger.boundingBox())!;
            await page.setViewportSize({
                width,
                height: Math.round(box.y + box.height + 60),
            });
            await trigger.click();
            await expectAnchored(page, 'vehicle_id', 'above');
            // The upward panel never covers its own field's Add action.
            const add = addButtonFor(page, 'vehicle_id');
            const addBox = (await add.boundingBox())!;
            const topElementIsAdd = await page.evaluate(
                ({ x, y }) =>
                    document
                        .elementFromPoint(x, y)
                        ?.closest('button')
                        ?.textContent?.trim() === 'Add',
                {
                    x: addBox.x + addBox.width / 2,
                    y: addBox.y + addBox.height / 2,
                },
            );
            expect(topElementIsAdd).toBe(true);
            await page.screenshot({
                path: `${SCREENSHOTS}/bilty-flip-above-${width}.png`,
            });
        });

        test(`quick add sheets close the originating dropdown and keep their own anchored at ${width}px`, async ({
            page,
        }) => {
            test.setTimeout(120_000);
            await page.setViewportSize({ width, height: 800 });
            await loginAndEnterBrokerBranch(page);
            await page.goto('/lorry-receipts/create');
            await page.locator('#vehicle_id-trigger').click();
            await expect(page.locator(PANEL)).toHaveCount(1);

            await addButtonFor(page, 'vehicle_id').click();
            const truckSheet = page.getByRole('dialog', { name: 'Add Truck' });
            await expect(truckSheet).toBeVisible();
            await expect(page.locator(PANEL)).toHaveCount(0);
            await expect(page.locator('#vehicle_id-trigger')).toHaveAttribute(
                'aria-expanded',
                'false',
            );
            await expect(
                truckSheet.locator('#quick-vehicle-reg'),
            ).toBeFocused();

            await truckSheet.locator('#quick-vehicle-owner-trigger').click();
            await expectAnchored(page, 'quick-vehicle-owner');
            await page.screenshot({
                path: `${SCREENSHOTS}/truck-sheet-owner-${width}.png`,
            });

            await addButtonFor(truckSheet, 'quick-vehicle-owner').click();
            const ownerSheet = page.getByRole('dialog', {
                name: /Add .*(?:Truck Owner|Transporter)/i,
            });
            await expect(ownerSheet).toBeVisible();
            await expect(page.locator(PANEL)).toHaveCount(0);
            await expectFocusInsideTopDialog(page);

            const stateTrigger = ownerSheet.locator('[id$="state_id-trigger"]');
            if ((await stateTrigger.count()) > 0) {
                await stateTrigger.click();
                const stateId = (await stateTrigger.getAttribute(
                    'id',
                ))!.replace(/-trigger$/, '');
                await expectAnchored(page, stateId);
                await page.screenshot({
                    path: `${SCREENSHOTS}/nested-owner-sheet-state-${width}.png`,
                });
                await page.keyboard.press('Escape');
                await expect(page.locator(PANEL)).toHaveCount(0);
            }

            // Cancelling the nested sheet returns to the truck sheet without stale dropdowns.
            await ownerSheet.getByRole('button', { name: 'Cancel' }).click();
            await expect(ownerSheet).toHaveCount(0);
            await expect(truckSheet).toBeVisible();
            await expect(page.locator(PANEL)).toHaveCount(0);

            await truckSheet.getByRole('button', { name: 'Cancel' }).click();
            await expect(truckSheet).toHaveCount(0);
            await expect(page.locator(PANEL)).toHaveCount(0);
            await expect(page.locator('#vehicle_id-trigger')).toHaveAttribute(
                'aria-expanded',
                'false',
            );
        });
    }

    test('nested quick add selects the new records and preserves parent values', async ({
        page,
    }) => {
        test.setTimeout(150_000);
        await page.setViewportSize({ width: 1366, height: 800 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/lorry-receipts/create');

        const suffix = Date.now().toString().slice(-4);
        const ownerName = `E2E Overlay Owner ${suffix}`;
        const truckNumber = `MH12OV${suffix}`;
        const biltyNumber = `OV-${suffix}`;

        // Truck-First (§5): pick an initial truck to reveal common Bilty fields (#lr_number),
        // then quick-add a new Truck + Truck Owner and verify #lr_number is preserved.
        await page.locator('#vehicle_id-trigger').click();
        await page.locator(`${PANEL} [role="option"]`).first().click();
        await expect(page.locator('#lr_number')).toBeVisible();
        await page.locator('#lr_number').fill(biltyNumber);

        await page.locator('#vehicle_id-trigger').click();
        await addButtonFor(page, 'vehicle_id').click();
        const truckSheet = page.getByRole('dialog', { name: 'Add Truck' });
        await truckSheet.locator('#quick-vehicle-reg').fill(truckNumber);

        await addButtonFor(truckSheet, 'quick-vehicle-owner').click();
        const ownerSheet = page.getByRole('dialog', {
            name: /Add .*(?:Truck Owner|Transporter)/i,
        });
        await ownerSheet.locator('#quick-party-name').fill(ownerName);
        await ownerSheet
            .locator('#quick-party-contact_number')
            .fill(`90000${suffix}1`.slice(0, 10));
        await ownerSheet
            .locator('#quick-party-transporter_pan')
            .fill(`ABCPO${suffix}F`);
        await ownerSheet
            .getByRole('radiogroup', { name: /pan status/i })
            .getByRole('radio', { name: 'Active', exact: true })
            .check();
        await ownerSheet
            .getByRole('radiogroup', { name: /declaration received/i })
            .getByRole('radio', { name: 'Yes', exact: true })
            .check();
        await ownerSheet.locator('[id$="state_id-trigger"]').click();
        await page.getByPlaceholder(/search state/i).fill('Maharashtra');
        await page
            .locator(PANEL)
            .getByRole('option', { name: /^Maharashtra$/i })
            .click();
        await ownerSheet.locator('[id$="city_id-trigger"]').click();
        await page.getByPlaceholder(/search city/i).fill('Pune');
        await page
            .locator(PANEL)
            .getByRole('option', { name: /^Pune$/i })
            .click();
        await expect(page.locator(PANEL)).toHaveCount(0);
        await ownerSheet
            .getByRole('button', { name: 'Review & create' })
            .click();
        await page
            .getByRole('dialog', { name: /^Confirm (Truck Owner|Agency)/ })
            .getByRole('button', { name: 'Confirm & Create' })
            .click();

        await expect(ownerSheet).toHaveCount(0);
        await expect(
            truckSheet.locator('#quick-vehicle-owner-trigger'),
        ).toContainText(ownerName);
        await expect(truckSheet.locator('#quick-vehicle-reg')).toHaveValue(
            truckNumber,
        );
        await expect(page.locator(PANEL)).toHaveCount(0);

        await truckSheet
            .getByRole('button', { name: 'Review & create' })
            .click();
        await page
            .getByRole('dialog', { name: 'Confirm Truck' })
            .getByRole('button', { name: 'Confirm & Create' })
            .click();

        await expect(truckSheet).toHaveCount(0);
        await expect(page.locator('#vehicle_id-trigger')).toContainText(
            truckNumber,
        );
        await expect(page.locator('#lr_number')).toHaveValue(biltyNumber);
        await expect(page.locator('#vehicle_id-trigger')).toHaveAttribute(
            'aria-expanded',
            'false',
        );
        await expect(page.locator(PANEL)).toHaveCount(0);
        await page.screenshot({
            path: `${SCREENSHOTS}/quick-add-selected-1366.png`,
        });
    });

    test('dialog dropdown is anchored inside a transformed modal dialog', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width: 1366, height: 800 });
        await loginAndEnterBrokerBranch(page);
        await page.goto('/broker/transporter-balances');
        await page.getByRole('button', { name: 'Record Book Balance' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        await dialog
            .locator('#book_balance_transporter_party_id-trigger')
            .click();
        await expectAnchored(page, 'book_balance_transporter_party_id');
        await expect(page.locator(PANEL)).toHaveAttribute(
            'data-placement',
            /.+/,
        );
        const panelInDialog = await page.evaluate(
            (selector) =>
                document.querySelector(selector)?.closest('[role="dialog"]') !==
                null,
            PANEL,
        );
        expect(panelInDialog).toBe(true);
        await page.screenshot({
            path: `${SCREENSHOTS}/book-balance-dialog-1366.png`,
        });

        // Escape closes only the dropdown; the dialog stays open.
        await page.keyboard.press('Escape');
        await expect(page.locator(PANEL)).toHaveCount(0);
        await expect(dialog).toBeVisible();
    });
});
