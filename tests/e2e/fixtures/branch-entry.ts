import { expect, type Locator, type Page } from '@playwright/test';

/**
 * Confirms the operational branch workspace switch (legacy parity dialog).
 */
export async function confirmBranchEntryDialog(page: Page): Promise<void> {
    const dialog = page.getByRole('dialog');
    await expect(
        dialog.getByRole('heading', { name: /Enter this branch/i }),
    ).toBeVisible({ timeout: 10_000 });
    await dialog.getByTestId('confirmation-confirm').click();
}

/**
 * Owners must exit an active branch session before Owner Panel routes such as /branches.
 */
export async function leaveBranchPanelIfActive(page: Page): Promise<void> {
    const exitButton = (): Locator =>
        page.getByRole('button', { name: 'Exit Branch' }).first();

    const leaveIfVisible = async (): Promise<boolean> => {
        const exit = exitButton();
        const active = await exit.isVisible().catch(() => false);
        if (!active) {
            return false;
        }
        await exit.click();
        await expect(
            page.getByRole('button', { name: 'Exit Branch' }),
        ).toHaveCount(0, { timeout: 20_000 });
        return true;
    };

    if (await leaveIfVisible()) {
        return;
    }

    // Print and document pages hide the branch chrome. Recover the session
    // from Dashboard before Owner Panel routes such as /branches.
    await page.goto('/dashboard');
    await leaveIfVisible();
}

/**
 * Owner Branches register: filter company, enter branch with confirmation, land on Dashboard.
 */
export async function enterBranchPanelFromOwnerBranches(
    page: Page,
    companyName: string,
    branchName?: string,
): Promise<void> {
    await leaveBranchPanelIfActive(page);
    await page.goto('/branches');
    await expect(page.getByRole('heading', { name: 'Branches' })).toBeVisible({
        timeout: 20_000,
    });

    await page.locator('#company').selectOption({ label: companyName });
    await page.getByRole('button', { name: /^Apply filters$/i }).click();

    const row = page
        .locator('table tbody tr')
        .filter({ hasText: branchName ?? companyName })
        .first();
    await expect(row).toBeVisible({ timeout: 20_000 });

    const enter = row.getByRole('button', { name: 'Enter Branch Panel' });
    await expect(enter).toBeVisible();

    await enter.click();
    await confirmBranchEntryDialog(page);

    await expect(page).toHaveURL(/\/dashboard\/?$/, { timeout: 30_000 });
    await expect(
        page.getByText(new RegExp(companyName, 'i')).first(),
    ).toBeVisible({
        timeout: 20_000,
    });
}
