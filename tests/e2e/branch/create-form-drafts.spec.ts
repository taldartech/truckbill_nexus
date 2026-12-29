import { expect, test, type Page } from '@playwright/test';
import { demoCredentials, loginAs } from '../fixtures/auth';
import {
    selectMarketVehicle,
    selectOptionAt,
} from '../fixtures/broker-workflow';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';
import { selectFirstOwnVehicle } from '../fixtures/ownfleet-workflow';

const DRAFT_WAIT_MS = 400;

async function waitForDraftPersist(page: Page): Promise<void> {
    await page.waitForTimeout(DRAFT_WAIT_MS);
}

async function clearCreateDraft(page: Page): Promise<void> {
    await page.getByTestId('create-form-draft-clear').click();
    await expect(page.getByTestId('confirmation-dialog')).toBeVisible();
    await page.getByTestId('confirmation-confirm').click();
}

async function openStationCreateSheet(page: Page): Promise<void> {
    await page.goto('/stations');
    await page.getByRole('button', { name: 'Add station' }).click();
    await expect(page.locator('#station-name')).toBeVisible();
}

async function readCreateDraftPayload(
    page: Page,
    formKey: string,
): Promise<string | null> {
    return page.evaluate(
        ({ prefix, keyPart }) => {
            const key = Object.keys(localStorage).find(
                (entry) =>
                    entry.startsWith(`${prefix}:`) &&
                    entry.includes(keyPart) &&
                    !entry.endsWith(':baseline'),
            );
            return key ? localStorage.getItem(key) : null;
        },
        { prefix: 'truckbill.create-draft.v1', keyPart: formKey },
    );
}

test.describe('create form drafts', () => {
    test.describe.configure({ timeout: 180_000 });

    test.beforeEach(async ({ page }) => {
        const { email, password } = demoCredentials();
        await loginAs(page, email, password, { forceFreshLogin: true });
        await enterDemoAlphaBranch(page);
    });

    test('truck draft restores after navigate away, refresh, and failed submit', async ({
        page,
    }) => {
        const truckNumber = `MH12CD${String(Date.now()).slice(-4)}`;

        await page.goto('/vehicles/create');
        await expect(page.locator('#registration_number')).toBeVisible();
        await page.locator('#registration_number').fill(truckNumber);
        await waitForDraftPersist(page);

        await page.goto('/vehicles');
        await page.goto('/vehicles/create');
        await expect(page.locator('#registration_number')).toHaveValue(
            truckNumber,
        );

        await page.reload();
        await expect(page.locator('#registration_number')).toHaveValue(
            truckNumber,
        );

        await page.locator('form').evaluate((form) => {
            form.querySelectorAll('[required]').forEach((element) => {
                element.removeAttribute('required');
            });
        });
        await page.getByRole('button', { name: 'Save' }).click();
        const dialog = page.getByTestId('confirmation-dialog');
        if (await dialog.isVisible().catch(() => false)) {
            await page.getByTestId('confirmation-confirm').click();
            await expect(page.getByTestId('confirmation-error')).toBeVisible();
            await page.getByRole('button', { name: 'Back to Edit' }).click();
        }
        await expect(page.locator('#registration_number')).toHaveValue(
            truckNumber,
        );

        await page.goto('/vehicles');
        await page.goto('/vehicles/create');
        await expect(page.locator('#registration_number')).toHaveValue(
            truckNumber,
        );
    });

    test('blank truck fields are omitted from the saved draft', async ({
        page,
    }) => {
        const truckNumber = `MH12CG${String(Date.now()).slice(-4)}`;

        await page.goto('/vehicles/create');
        await page.locator('#registration_number').fill(truckNumber);
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.vehicles.create',
        );

        expect(draftPayload).toBeTruthy();
        const parsed = JSON.parse(draftPayload ?? '{}') as {
            data?: {
                registrationNumber?: string;
                truckTypeId?: string;
                fields?: {
                    make?: unknown;
                    is_active?: unknown;
                };
            };
        };
        expect(parsed.data?.registrationNumber).toBe(truckNumber);
        expect(parsed.data?.truckTypeId).toBeUndefined();
        expect(parsed.data?.fields?.make).toBeUndefined();

        await page.goto('/vehicles');
        await page.goto('/vehicles/create');
        await expect(page.locator('#registration_number')).toHaveValue(
            truckNumber,
        );
        await expect(page.locator('#make')).toHaveValue('');
        expect(parsed.data?.fields?.is_active).toBeUndefined();
    });

    test('broker bilty draft omits unused trip and multipoint defaults', async ({
        page,
    }) => {
        const goodsDescription = `Draft goods ${Date.now()}`;

        await page.goto('/lorry-receipts/create');
        await selectMarketVehicle(page);
        await expect(
            page.locator('input[name="goods[0][goods_description]"]'),
        ).toBeVisible();
        await page
            .locator('input[name="goods[0][goods_description]"]')
            .fill(goodsDescription);
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.lorry-receipts.create',
        );
        expect(draftPayload).toBeTruthy();
        const parsed = JSON.parse(draftPayload ?? '{}') as {
            data?: {
                vehicleId?: string;
                selectedVehicleMeta?: unknown;
                consignorParty?: unknown;
                consigneeParty?: unknown;
                driverParty?: unknown;
                goods?: Array<{ goods_description?: string }>;
                ownFleetPlanning?: unknown;
                roundTripLegs?: unknown;
                multiPointPickups?: unknown;
                multiPointDrops?: unknown;
                useSubstituteDriver?: unknown;
                lrDate?: unknown;
                gstPayableBySelection?: unknown;
            };
        };

        expect(parsed.data?.vehicleId).toBeTruthy();
        expect(parsed.data?.selectedVehicleMeta).toBeUndefined();
        expect(parsed.data?.consignorParty).toBeUndefined();
        expect(parsed.data?.consigneeParty).toBeUndefined();
        expect(parsed.data?.driverParty).toBeUndefined();
        expect(JSON.stringify(parsed.data)).not.toMatch(
            /registration_number|owner_name|primary_driver_name/,
        );
        expect(parsed.data?.goods?.[0]?.goods_description).toBe(
            goodsDescription,
        );
        expect(parsed.data?.ownFleetPlanning).toBeUndefined();
        expect(parsed.data?.roundTripLegs).toBeUndefined();
        expect(parsed.data?.multiPointPickups).toBeUndefined();
        expect(parsed.data?.multiPointDrops).toBeUndefined();
        expect(parsed.data?.useSubstituteDriver).toBeUndefined();
        expect(parsed.data?.lrDate).toBeUndefined();
        expect(parsed.data?.gstPayableBySelection).toBeUndefined();

        await page.reload();
        await expect(
            page.locator('input[name="goods[0][goods_description]"]'),
        ).toHaveValue(goodsDescription);
        await expect(page.locator('#vehicle_id-trigger')).not.toHaveText(
            /select/i,
        );
    });

    test('own fleet create bilty keeps draft Clear and trip Clear', async ({
        page,
    }) => {
        await page.goto('/lorry-receipts/create');
        await selectOptionAt(page, '#billing_customer_party_id', 0);
        await selectFirstOwnVehicle(page);
        await expect(page.getByTestId('trip-type-one_way')).toBeVisible();
        await expect(page.getByTestId('create-form-draft-clear')).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Clear trip', exact: true }),
        ).toBeVisible();
    });

    test('broker bilty reference by keeps the selected party name', async ({
        page,
    }) => {
        await page.goto('/lorry-receipts/create');
        await selectMarketVehicle(page);
        await expect(
            page.locator('#billing_customer_party_id-trigger'),
        ).toBeVisible();
        await expect(
            page.locator('#reference_by_party_id-trigger'),
        ).toBeVisible();

        await page.locator('#billing_customer_party_id-trigger').click();
        const billingOption = page
            .getByRole('listbox')
            .getByRole('option')
            .first();
        await expect(billingOption).toBeVisible({ timeout: 10_000 });
        const billingLabel = (await billingOption.innerText()).trim();
        await page.keyboard.press('Escape');

        await page.locator('#reference_by_party_id-trigger').click();
        await expect(page.getByText('Unable to search.')).toHaveCount(0);
        await expect(
            page.getByText('No eligible Customers in this branch.'),
        ).toHaveCount(0);
        const option = page.getByRole('listbox').getByRole('option').first();
        await expect(option).toBeVisible({ timeout: 10_000 });
        await expect(option).toHaveText(billingLabel);
        await option.click();

        const referenceTrigger = page.locator('#reference_by_party_id-trigger');
        await expect(referenceTrigger).not.toHaveText(
            /Search and select reference by/i,
        );
        const selectedLabel = (await referenceTrigger.innerText()).trim();
        expect(selectedLabel).not.toBe('');
        await expect(page.locator('#reference_by_party_id')).not.toHaveValue(
            '',
        );

        await waitForDraftPersist(page);
        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.lorry-receipts.create',
        );
        const parsed = JSON.parse(draftPayload ?? '{}') as {
            data?: { referenceByPartyId?: string; referenceBy?: string };
        };
        expect(parsed.data?.referenceByPartyId).toBeTruthy();
        expect(parsed.data?.referenceBy).toBeUndefined();

        await page.reload();
        await expect(page.locator('#reference_by_party_id-trigger')).toHaveText(
            selectedLabel,
        );
    });

    test('party create draft stores geography ids without display names', async ({
        page,
    }) => {
        const partyName = `Draft Party ${Date.now()}`;

        await page.goto('/parties/create');
        await page
            .getByTestId('party-role-options')
            .getByRole('checkbox', { name: /customer/i })
            .click();
        await expect(page.locator('#name')).toBeVisible();
        await page.locator('#name').fill(partyName);

        await page.locator('#state_id-trigger').click();
        await page.getByRole('option').first().click();
        await expect(page.locator('#city_id-trigger')).toBeEnabled();
        await page.locator('#city_id-trigger').click();
        await page.getByRole('option').first().click();
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.parties.create',
        );
        expect(draftPayload).toBeTruthy();
        const parsed = JSON.parse(draftPayload ?? '{}') as {
            data?: {
                stateId?: string;
                cityId?: string;
                state?: unknown;
                city?: unknown;
                basic?: { name?: string };
                fields?: {
                    name?: unknown;
                    short_name?: unknown;
                    contact_person?: unknown;
                    gstin?: unknown;
                    pan?: unknown;
                };
            };
        };
        expect(parsed.data?.basic?.name).toBe(partyName);
        expect(parsed.data?.fields?.name).toBeUndefined();
        expect(parsed.data?.fields?.short_name).toBeUndefined();
        expect(parsed.data?.fields?.contact_person).toBeUndefined();
        expect(parsed.data?.fields?.gstin).toBeUndefined();
        expect(parsed.data?.fields?.pan).toBeUndefined();
        expect(parsed.data?.stateId).toBeTruthy();
        expect(parsed.data?.cityId).toBeTruthy();
        expect(parsed.data?.state).toBeUndefined();
        expect(parsed.data?.city).toBeUndefined();

        await page.reload();
        await expect(page.locator('#name')).toHaveValue(partyName);
        await expect(page.locator('#state_id-trigger')).not.toHaveText(
            /search state/i,
        );
        await expect(page.locator('#city_id-trigger')).not.toHaveText(
            /search city/i,
        );
    });

    test('clear resets the create form and removes the draft', async ({
        page,
    }) => {
        const truckNumber = `MH12CE${String(Date.now()).slice(-4)}`;

        await page.goto('/vehicles/create');
        await page.locator('#registration_number').fill(truckNumber);
        await waitForDraftPersist(page);

        await clearCreateDraft(page);
        await expect(page.locator('#registration_number')).toHaveValue('');

        await page.goto('/vehicles');
        await page.goto('/vehicles/create');
        await expect(page.locator('#registration_number')).toHaveValue('');
    });

    test('truck and party create forms keep independent drafts', async ({
        page,
    }) => {
        const truckNumber = `MH12CF${String(Date.now()).slice(-4)}`;
        const partyName = `Independent party ${Date.now()}`;

        await page.goto('/vehicles/create');
        await page.locator('#registration_number').fill(truckNumber);
        await waitForDraftPersist(page);

        await page.goto('/parties/create');
        await page
            .getByTestId('party-role-options')
            .getByRole('checkbox', { name: /customer/i })
            .click();
        await expect(page.locator('#name')).toBeVisible();
        await page.locator('#name').fill(partyName);
        await waitForDraftPersist(page);

        await page.goto('/vehicles/create');
        await expect(page.locator('#registration_number')).toHaveValue(
            truckNumber,
        );

        await page.goto('/parties/create');
        await expect(page.locator('#name')).toHaveValue(partyName);
    });

    test('raise support ticket does not keep a create draft', async ({
        page,
    }) => {
        const subject = `No draft ticket ${Date.now()}`;

        await page.goto('/support/tickets/create');
        await expect(page.locator('#subject')).toBeVisible();
        await expect(page.getByTestId('create-form-draft-clear')).toHaveCount(
            0,
        );
        await page.locator('#subject').fill(subject);
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.support.tickets.create',
        );
        expect(draftPayload).toBeNull();

        await page.goto('/support/tickets');
        await page.goto('/support/tickets/create');
        await expect(page.locator('#subject')).toHaveValue('');
    });

    test('new voucher create keeps a draft after leaving the form', async ({
        page,
    }) => {
        const narration = `Voucher draft ${Date.now()}`;

        await page.goto('/accounting/vouchers/create');
        await expect(page.locator('#narration')).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByTestId('create-form-draft-clear')).toBeVisible();
        await page.locator('#narration').fill(narration);
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.accounting.vouchers.create',
        );
        expect(draftPayload).toContain(narration);

        await page.goto('/accounting');
        await page.goto('/accounting/vouchers/create');
        await expect(page.locator('#narration')).toHaveValue(narration);
        await clearCreateDraft(page);
        await expect(page.locator('#narration')).toHaveValue('');
    });

    test('fund transfer create does not keep a draft', async ({ page }) => {
        const narration = `No draft transfer ${Date.now()}`;

        await page.goto('/accounting/fund-transfers/create');
        await expect(page.locator('#narration')).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByTestId('create-form-draft-clear')).toHaveCount(
            0,
        );
        await page.locator('#narration').fill(narration);
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.accounting.fund-transfers.create',
        );
        expect(draftPayload).toBeNull();

        await page.goto('/accounting');
        await page.goto('/accounting/fund-transfers/create');
        await expect(page.locator('#narration')).toHaveValue('');
    });

    test('opening balance create does not keep a draft', async ({ page }) => {
        const cutoverKey = `no-draft-${Date.now()}`;

        await page.goto('/accounting/opening-balances/create');
        await expect(page.locator('#cutover_key')).toBeVisible({
            timeout: 20_000,
        });
        await expect(page.getByTestId('create-form-draft-clear')).toHaveCount(
            0,
        );
        await page.locator('#cutover_key').fill(cutoverKey);
        await waitForDraftPersist(page);

        const draftPayload = await readCreateDraftPayload(
            page,
            'branch.accounting.opening-balances.create',
        );
        expect(draftPayload).toBeNull();

        await page.goto('/accounting');
        await page.goto('/accounting/opening-balances/create');
        await expect(page.locator('#cutover_key')).toHaveValue('');
    });

    test('station register create sheet restores a draft after close and failed submit', async ({
        page,
    }) => {
        const stationName = `Draft Station ${Date.now()}`;

        await openStationCreateSheet(page);
        await page.locator('#station-name').fill(stationName);
        await waitForDraftPersist(page);

        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.locator('#station-name')).toHaveCount(0);

        await page.getByRole('button', { name: 'Add station' }).click();
        await expect(page.locator('#station-name')).toHaveValue(stationName);

        await page.getByRole('button', { name: 'Create Station' }).click();
        await expect(page.getByTestId('confirmation-dialog')).toBeVisible();
        await page.getByTestId('confirmation-confirm').click();
        await expect(page.getByTestId('confirmation-error')).toBeVisible();
        await expect(page.locator('#station-name')).toHaveValue(stationName);
        await page.getByRole('button', { name: 'Back to Edit' }).click();

        await page.getByRole('button', { name: 'Cancel' }).click();
        await page.getByRole('button', { name: 'Add station' }).click();
        await expect(page.locator('#station-name')).toHaveValue(stationName);
    });
});
