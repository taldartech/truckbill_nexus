import { expect, type Locator, test } from '@playwright/test';
import fs from 'node:fs';
import { buildAdminNavigation } from '../../../resources/js/navigation/admin-nav';
import { buildBranchNavigation } from '../../../resources/js/navigation/branch-nav';
import { buildOwnerNavigation } from '../../../resources/js/navigation/owner-nav';
import { resolveActiveHref } from '../../../resources/js/navigation/active';
import type { NavCategory } from '../../../resources/js/navigation/types';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { enterBranchPanelFromOwnerBranches } from '../fixtures/branch-entry';
import {
    ensureSidebarCategoryExpanded,
    sidebarRoot,
} from '../fixtures/sidebar-nav';

function loadDemoPassword(): string {
    try {
        return demoCredentials().password;
    } catch {
        const envPath = '.env';
        if (fs.existsSync(envPath)) {
            const match = fs
                .readFileSync(envPath, 'utf8')
                .match(/^LOCAL_DEMO_PASSWORD=(.+)$/m);
            if (match?.[1]) {
                return match[1].trim().replace(/^['"]|['"]$/g, '');
            }
        }
        return process.env.LOCAL_DEMO_PASSWORD ?? '';
    }
}

function assertCategoryTreeInvariants(
    categories: NavCategory[],
    label: string,
): void {
    expect(categories.length, `${label} must have categories`).toBeGreaterThan(
        0,
    );

    const seenHrefs = new Set<string>();
    const seenIds = new Set<string>();

    for (const category of categories) {
        expect(
            seenIds.has(category.id),
            `${label} duplicate category id ${category.id}`,
        ).toBe(false);
        seenIds.add(category.id);

        expect(
            'children' in category,
            `${label} category ${category.id} must not have Level-3 children`,
        ).toBe(false);
        expect(
            category.items.length,
            `${label} category ${category.id} must not be empty`,
        ).toBeGreaterThan(0);

        for (const item of category.items) {
            const href =
                typeof item.href === 'string' ? item.href : item.href.url;
            expect(href, `${label} link ${item.title} href`).toBeTruthy();
            expect(
                seenHrefs.has(href),
                `${label} duplicate href ${href} (${item.title})`,
            ).toBe(false);
            seenHrefs.add(href);
        }
    }
}

async function assertRenderedSidebarMaxTwoLevels(
    sidebar: Locator,
): Promise<void> {
    const nestedButtons = sidebar.locator('[data-nav-category] ul button');
    await expect(nestedButtons).toHaveCount(0);

    const nestedLists = sidebar.locator('[data-nav-category] ul ul');
    await expect(nestedLists).toHaveCount(0);

    const emptyCategories = await sidebar.evaluate((el) => {
        const groups = Array.from(el.querySelectorAll('[data-nav-category]'));
        return groups
            .filter((group) => {
                const links = group.querySelectorAll('a');
                const trigger = group.querySelector(
                    'button[data-nav-depth="1"]',
                );
                return !trigger && links.length === 0;
            })
            .map((group) => group.getAttribute('data-nav-category'));
    });
    expect(emptyCategories).toEqual([]);
}

test.describe('Maximum Two-Level Sidebar Navigation', () => {
    test('navigation builders enforce max 2 levels, zero duplicates, no empty categories, and entitlement gating', async () => {
        const fullBranch = buildBranchNavigation({
            bilty_register: true,
            create_bilty: true,
            partload_bilties: true,
            partload_create_bilty: true,
            partload_inwards: true,
            partload_reports: true,
            broker_lorry_hires: true,
            broker_vouchers: true,
            broker_daily_payments: true,
            broker_linked_bilties: true,
            broker_transporter_balances: true,
            broker_reports: true,
            customer_invoices: true,
            customer_payments: true,
            enquiries: true,
            ownfleet_vehicle_drivers: true,
            partload_pending_loading: true,
            partload_loading_reports: true,
            partload_in_transit: true,
            partload_pending_delivery: true,
            partload_delivery_receipts: true,
            partload_challans: true,
            partload_main_challans: true,
            partload_invoices: true,
            accounting: true,
            accounting_financial: true,
            accounting_tally_export: true,
            masters_parties: true,
            masters_drivers: true,
            masters_vehicles: true,
            masters_vehicle_drivers: true,
            masters_bank_cash: true,
            masters_stations: true,
            masters_goods_types: true,
            masters_truck_types: true,
            masters_tyre_layouts: true,
            masters_document_types: true,
            masters_expense_categories: true,
            masters_package_types: true,
        });
        assertCategoryTreeInvariants(fullBranch, 'Branch Full');
        expect(
            fullBranch
                .flatMap((c) => c.items)
                .some((i) => i.title.includes('Trip Register')),
        ).toBe(false);
        expect(resolveActiveHref(fullBranch, '/parties')).toBe('/parties');
        expect(
            resolveActiveHref(
                fullBranch,
                '/accounting/vouchers',
                '?voucher_type=sales',
            ),
        ).toBe('/accounting/vouchers?voucher_type=sales');

        const brokerOnlyBranch = buildBranchNavigation({
            bilty_register: true,
            create_bilty: true,
            broker_lorry_hires: true,
            broker_vouchers: true,
            broker_daily_payments: true,
            broker_linked_bilties: false,
            broker_transporter_balances: true,
            broker_reports: true,
            customer_invoices: true,
            customer_payments: true,
            enquiries: false,
            ownfleet_vehicle_drivers: false,
            partload_pending_loading: false,
            partload_in_transit: false,
            partload_pending_delivery: false,
            partload_challans: false,
            partload_main_challans: false,
            accounting: false,
            masters_parties: true,
            masters_drivers: true,
            masters_vehicles: true,
            masters_vehicle_drivers: false,
            masters_bank_cash: true,
            masters_stations: true,
            masters_goods_types: true,
            masters_truck_types: false,
            masters_tyre_layouts: false,
            masters_document_types: true,
            masters_expense_categories: false,
            masters_package_types: true,
        });
        assertCategoryTreeInvariants(brokerOnlyBranch, 'Branch Broker-only');
        expect(brokerOnlyBranch.some((c) => c.id === 'ops-partload')).toBe(
            false,
        );
        expect(brokerOnlyBranch.some((c) => c.id === 'accounting')).toBe(false);
        expect(
            brokerOnlyBranch.some((c) => c.id === 'accounting-registers'),
        ).toBe(false);
        expect(
            brokerOnlyBranch.some((c) => c.id === 'financial-statements'),
        ).toBe(false);
        expect(brokerOnlyBranch.some((c) => c.id === 'fleet')).toBe(false);

        const ownerGlobal = buildOwnerNavigation({ ownsAnyCompany: true });
        assertCategoryTreeInvariants(ownerGlobal, 'Owner Global');

        const ownerScoped = buildOwnerNavigation({
            ownsAnyCompany: true,
            scopedCompanyId: '11111111-1111-4111-8111-111111111111',
        });
        assertCategoryTreeInvariants(ownerScoped, 'Owner Scoped');

        const adminFull = buildAdminNavigation({
            isSuperAdmin: true,
            internalPermissions: [],
        });
        assertCategoryTreeInvariants(adminFull, 'Admin Super');

        const adminCrmOnly = buildAdminNavigation({
            isSuperAdmin: false,
            internalPermissions: ['internal.crm.view'],
        });
        assertCategoryTreeInvariants(adminCrmOnly, 'Admin CRM');
        expect(adminCrmOnly.some((c) => c.id === 'finance')).toBe(false);
        expect(adminCrmOnly.some((c) => c.id === 'communications')).toBe(false);
    });

    test('Owner, Branch, and Internal Admin sidebars render <= 2 levels in Chromium with accordion, active expansion, and valid routes', async ({
        page,
    }) => {
        test.setTimeout(180_000);
        const password = loadDemoPassword();
        test.skip(!password, 'Demo password not configured');

        // 1. Owner Panel (sessionless — no operational Company session)
        await loginAs(page, 'owner.alpha@demo.test', password);
        await page.goto('/management', { waitUntil: 'networkidle' });

        const ownerSidebar = sidebarRoot(page);
        await assertRenderedSidebarMaxTwoLevels(ownerSidebar);

        // Categories collapsed by default on Dashboard
        const ownerTriggers = ownerSidebar.locator(
            'button[data-nav-depth="1"]',
        );
        const ownerTriggerCount = await ownerTriggers.count();
        expect(ownerTriggerCount).toBeGreaterThanOrEqual(4);
        for (let i = 0; i < ownerTriggerCount; i++) {
            await expect(ownerTriggers.nth(i)).toHaveAttribute(
                'data-state',
                'closed',
            );
        }

        // Single-category accordion behaviour
        await ensureSidebarCategoryExpanded(ownerSidebar, 'Organization');
        await ensureSidebarCategoryExpanded(
            ownerSidebar,
            'Subscription & Billing',
        );
        await expect(
            ownerSidebar.getByRole('button', {
                name: 'Organization',
                exact: true,
            }),
        ).toHaveAttribute('data-state', 'closed');

        // Active route auto-expansion on direct child page
        await page.goto('/management/subscriptions', {
            waitUntil: 'networkidle',
        });
        await assertRenderedSidebarMaxTwoLevels(ownerSidebar);
        await expect(
            ownerSidebar.getByRole('button', {
                name: 'Subscription & Billing',
                exact: true,
            }),
        ).toHaveAttribute('data-state', 'open');
        await expect(
            ownerSidebar.getByRole('link', {
                name: 'Subscriptions',
                exact: true,
            }),
        ).toHaveAttribute('data-active', 'true');

        // Verify all visible Owner sidebar links return < 400
        const ownerHrefs: string[] = [];
        for (const cat of [
            'Organization',
            'Subscription & Billing',
            'Configuration',
            'Reports & Audit',
        ]) {
            await ensureSidebarCategoryExpanded(ownerSidebar, cat);
            const links = await ownerSidebar
                .locator('[data-nav-depth="2"]')
                .evaluateAll((els) =>
                    els.map(
                        (e) =>
                            (e as HTMLAnchorElement).getAttribute('href') ?? '',
                    ),
                );
            for (const href of links) {
                if (href && !ownerHrefs.includes(href)) {
                    ownerHrefs.push(href);
                }
            }
        }
        for (const href of ownerHrefs) {
            const res = await page.request.get(href);
            expect(res.status(), `Owner link ${href} status`).toBeLessThan(400);
        }

        // 2. Branch Panel (Demo Logistics Alpha — full subscribed modules)
        await enterBranchPanelFromOwnerBranches(page, 'Demo Logistics Alpha');
        const branchSidebar = sidebarRoot(page);
        await assertRenderedSidebarMaxTwoLevels(branchSidebar);

        // Collapsed by default on Dashboard (/operations)
        const branchTriggers = branchSidebar.locator(
            'button[data-nav-depth="1"]',
        );
        const branchTriggerCount = await branchTriggers.count();
        expect(branchTriggerCount).toBeGreaterThanOrEqual(8);
        for (let i = 0; i < branchTriggerCount; i++) {
            await expect(branchTriggers.nth(i)).toHaveAttribute(
                'data-state',
                'closed',
            );
        }

        // Masters is strictly 2 levels (direct links, zero Level-3 subcategories)
        await ensureSidebarCategoryExpanded(branchSidebar, 'Masters');
        await assertRenderedSidebarMaxTwoLevels(branchSidebar);
        await expect(
            branchSidebar.getByRole('link', {
                name: 'Party Master',
                exact: true,
            }),
        ).toBeVisible();
        await expect(
            branchSidebar.getByRole('link', {
                name: 'Truck Type',
                exact: true,
            }),
        ).toBeVisible();

        // Active route expansion for Accounting Registers & Financial Statements
        await page.goto('/accounting/vouchers?voucher_type=sales', {
            waitUntil: 'networkidle',
        });
        await expect(
            branchSidebar.getByRole('button', {
                name: 'Accounting Registers',
                exact: true,
            }),
        ).toHaveAttribute('data-state', 'open');
        await expect(
            branchSidebar.getByRole('link', {
                name: 'Sales Register',
                exact: true,
            }),
        ).toHaveAttribute('data-active', 'true');

        await page.goto('/accounting/reports/trial-balance', {
            waitUntil: 'networkidle',
        });
        await expect(
            branchSidebar.getByRole('button', {
                name: 'Financial Statements',
                exact: true,
            }),
        ).toHaveAttribute('data-state', 'open');

        // Verify all visible Branch sidebar links return < 400 and keyboard toggle works
        const branchTriggersNow = branchSidebar.locator(
            'button[data-nav-depth="1"]',
        );
        const bCount = await branchTriggersNow.count();
        const branchHrefs: string[] = [];
        for (let i = 0; i < bCount; i++) {
            const btn = branchTriggersNow.nth(i);
            await btn.focus();
            await page.keyboard.press('Enter');
            const links = await branchSidebar
                .locator('[data-nav-depth="2"]')
                .evaluateAll((els) =>
                    els.map(
                        (e) =>
                            (e as HTMLAnchorElement).getAttribute('href') ?? '',
                    ),
                );
            for (const href of links) {
                if (href && !branchHrefs.includes(href)) {
                    branchHrefs.push(href);
                }
            }
        }
        expect(new Set(branchHrefs).size).toBe(branchHrefs.length);
        for (const href of branchHrefs) {
            const res = await page.request.get(href);
            expect(res.status(), `Branch link ${href} status`).toBeLessThan(
                400,
            );
        }

        // 3. Internal Admin Panel (Super Admin)
        const adminCtx = await page.context().browser()!.newContext();
        const adminPage = await adminCtx.newPage();
        await loginAs(adminPage, 'sa.demo.lifecycle@demo.test', password);
        await adminPage.goto('/dashboard', { waitUntil: 'networkidle' });

        const adminSidebar = sidebarRoot(adminPage);
        await assertRenderedSidebarMaxTwoLevels(adminSidebar);

        const adminTriggers = adminSidebar.locator(
            'button[data-nav-depth="1"]',
        );
        const adminCount = await adminTriggers.count();
        expect(adminCount).toBeGreaterThanOrEqual(4);
        for (let i = 0; i < adminCount; i++) {
            await expect(adminTriggers.nth(i)).toHaveAttribute(
                'data-state',
                'closed',
            );
        }

        const adminHrefs: string[] = [];
        for (let i = 0; i < adminCount; i++) {
            await adminTriggers.nth(i).click();
            const links = await adminSidebar
                .locator('[data-nav-depth="2"]')
                .evaluateAll((els) =>
                    els.map(
                        (e) =>
                            (e as HTMLAnchorElement).getAttribute('href') ?? '',
                    ),
                );
            for (const href of links) {
                if (href && !adminHrefs.includes(href)) {
                    adminHrefs.push(href);
                }
            }
        }
        expect(new Set(adminHrefs).size).toBe(adminHrefs.length);
        for (const href of adminHrefs) {
            const res = await adminPage.request.get(href);
            expect(res.status(), `Admin link ${href} status`).toBeLessThan(400);
        }

        // Responsive mobile check on Admin sidebar
        await adminPage.setViewportSize({ width: 390, height: 844 });
        const menuTrigger = adminPage
            .locator('[data-sidebar="trigger"]')
            .first();
        if (await menuTrigger.isVisible()) {
            await menuTrigger.click();
            await assertRenderedSidebarMaxTwoLevels(sidebarRoot(adminPage));
        }

        await adminCtx.close();
    });
});
