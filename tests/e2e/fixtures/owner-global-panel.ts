import { expect, type APIResponse, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

export type VisibilityFixture = {
    company_id: string;
    company_name: string;
    branch_a_id: string;
    branch_b_id: string;
};

export type OwnerGlobalPanelFixture = {
    shared: VisibilityFixture;
    restricted: VisibilityFixture;
};

export function loadOwnerGlobalPanelFixture(): OwnerGlobalPanelFixture {
    const file = path.resolve(
        process.cwd(),
        'storage/app/private/e2e/owner-global-panel.json',
    );
    const alt = path.resolve(
        process.cwd(),
        'storage/app/e2e/owner-global-panel.json',
    );
    const target = fs.existsSync(file) ? file : alt;
    if (!fs.existsSync(target)) {
        throw new Error(
            `Missing E2E fixture at ${file} or ${alt}. Run: php artisan e2e:seed-company-create`,
        );
    }

    return JSON.parse(
        fs.readFileSync(target, 'utf8'),
    ) as OwnerGlobalPanelFixture;
}

/** Canonical Branch Panel parties create (session context must already be set). */
export function partyCreateUrl(): string {
    return '/parties/create';
}

/** Canonical Branch Panel parties index (session context must already be set). */
export function partiesIndexUrl(): string {
    return '/parties';
}

export function branchContextUrl(
    fixture: VisibilityFixture,
    branch: 'a' | 'b',
): string {
    const branchId = branch === 'a' ? fixture.branch_a_id : fixture.branch_b_id;

    return `/workspace/context/companies/${fixture.company_id}/branches/${branchId}`;
}

export function companyContextUrl(companyId: string): string {
    return `/workspace/context/companies/${companyId}`;
}

/**
 * Posts an explicit workspace context switch the way the browser does: the
 * session's XSRF cookie is echoed back as the CSRF header (the server is not
 * CSRF-exempt under `php artisan serve`).
 */
export async function postWorkspaceContext(
    page: Page,
    url: string,
    redirect: string,
): Promise<APIResponse> {
    const cookies = await page.context().cookies();
    const xsrf = cookies.find((cookie) => cookie.name === 'XSRF-TOKEN');
    if (xsrf === undefined) {
        throw new Error(
            'XSRF-TOKEN cookie missing; log in before switching context.',
        );
    }

    const response = await page.request.post(url, {
        form: { redirect },
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf.value) },
    });
    if (!response.ok()) {
        throw new Error(
            `Workspace context POST ${url} failed: HTTP ${response.status()}`,
        );
    }

    return response;
}

const COMBOBOX_PANEL = '[data-searchable-combobox-panel]';

async function pickComboboxOption(
    page: Page,
    triggerSelector: string,
    search: string,
    option: RegExp,
): Promise<void> {
    await page.locator(triggerSelector).click();
    await page.locator(`${COMBOBOX_PANEL} input[type="search"]`).fill(search);
    await page
        .locator(COMBOBOX_PANEL)
        .getByRole('option', { name: option })
        .click();
    await expect(page.locator(COMBOBOX_PANEL)).toHaveCount(0);
}

/**
 * Creates a Customer party through the real Party Master form, including the
 * confirmation dialog, and waits until the saved party page is open.
 */
export async function createCustomerPartyViaForm(
    page: Page,
    name: string,
): Promise<void> {
    await page.goto(partyCreateUrl());
    await expect(
        page.getByRole('heading', { name: /Create party/i }),
    ).toBeVisible();
    await page.locator('#name').fill(name);
    await page.locator('#contact_number').fill('9000000451');
    await pickComboboxOption(
        page,
        '#state_id-trigger',
        'Mahar',
        /^Maharashtra$/i,
    );
    await pickComboboxOption(page, '#city_id-trigger', 'Pune', /^Pune$/i);
    await page.getByRole('button', { name: 'Save', exact: true }).click();

    const dialog = page.getByRole('dialog');
    await expect(
        dialog.getByRole('heading', { name: /Confirm Party/i }),
    ).toBeVisible();
    await dialog.getByTestId('confirmation-confirm').click();

    await expect(page).toHaveURL(/\/parties\/(?!create)[0-9a-f-]{36}/);
}
