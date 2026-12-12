import { execFileSync, execSync } from 'node:child_process';
import { expect, type Locator, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { e2eApplicationEnv } from '../e2e-environment';

export const phase10TransactionEvidenceRoot = path.resolve(
    process.cwd(),
    'storage/app/e2e/phase10-fleet-assets-transactions',
);

export const e2eTinyPng = {
    name: 'e2e-fleet-asset-doc.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'base64',
    ),
};

export function todayIsoDate(): string {
    return new Date().toISOString().slice(0, 10);
}

let e2eOdometerCursor = 126_000;

/** Monotonic odometer readings so sequential fleet E2E tests do not collide. */
export function nextE2eOdometerKm(): string {
    e2eOdometerCursor += 350;
    return String(e2eOdometerCursor);
}

export function syncE2eOdometerFromDemoFleet(): void {
    const raw = fleetTinkerEcho(
        [
            'use App\\Models\\Company;',
            'use App\\Models\\Vehicle;',
            'use App\\Domains\\Master\\Vehicle\\Enums\\VehicleOwnership;',
            'use Database\\Seeders\\LocalDemoWorkspaceSeeder;',
            '$company = Company::query()->where("name", LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->first();',
            'if ($company === null) { echo "126000"; return; }',
            '$max = Vehicle::query()',
            '  ->where("company_id", $company->id)',
            '  ->where("ownership", VehicleOwnership::Own->value)',
            '  ->max("current_odometer_km");',
            'echo is_numeric($max) ? (string) ((int) round((float) $max)) : "126000";',
        ].join(' '),
    );
    const parsed = Number.parseInt(raw.match(/\d+/)?.[0] ?? '126000', 10);
    e2eOdometerCursor = Math.max(e2eOdometerCursor, parsed + 500);
}

/** Removes one prior E2E-installed tyre via UI so saturated demo layouts regain a slot. */
export async function releaseInstalledE2eTyreSlot(page: Page): Promise<void> {
    const staleRow = page
        .locator('tr')
        .filter({ hasText: /SN: MRF-E2E-/ })
        .filter({ hasText: 'Installed on Vehicle' })
        .first();
    if ((await staleRow.count()) === 0) {
        return;
    }

    await staleRow.getByRole('button', { name: 'Remove' }).click();
    const removeDialog = page.getByRole('dialog', { name: /^Remove TYR-/ });
    await expect(removeDialog).toBeVisible({ timeout: 10_000 });
    await removeDialog
        .getByTestId('tyre-remove-odometer')
        .or(
            removeDialog.locator(
                'input[inputmode="decimal"], input[inputmode="numeric"]',
            ),
        )
        .first()
        .fill(nextE2eOdometerKm());
    await removeDialog.getByRole('button', { name: 'Confirm Removal' }).click();
    await expect(removeDialog).toBeHidden({ timeout: 30_000 });
}

export async function installTyreAtFirstFreePosition(
    installDialog: import('@playwright/test').Locator,
): Promise<void> {
    const vehicleSelect = installDialog.locator('select').first();
    const positionSelect = installDialog.locator('select').nth(1);
    const odometerInput = installDialog
        .getByTestId('tyre-install-odometer')
        .or(
            installDialog.locator(
                'input[inputmode="decimal"], input[inputmode="numeric"]',
            ),
        )
        .first();
    const vehiclePatterns = [/RT/i, /MP/i, /DEMO/i, /FREE/i];

    for (const vehiclePattern of vehiclePatterns) {
        try {
            await selectNativeOptionMatching(vehicleSelect, vehiclePattern);
        } catch {
            continue;
        }

        const options = positionSelect.locator('option[value]:not([value=""])');
        const count = Math.min(await options.count(), 5);
        for (let i = 0; i < count; i += 1) {
            const value = await options.nth(i).getAttribute('value');
            if (!value) {
                continue;
            }
            await positionSelect.selectOption(value);
            await odometerInput.fill(nextE2eOdometerKm());
            await installDialog
                .getByRole('button', { name: 'Install Tyre' })
                .click();
            const closed = await installDialog
                .waitFor({ state: 'hidden', timeout: 5_000 })
                .then(() => true)
                .catch(() => false);
            if (closed) {
                return;
            }
        }
    }

    throw new Error('Unable to install tyre at any open vehicle position.');
}

export function addDaysIsoDate(days: number): string {
    const date = new Date();
    date.setDate(date.getDate() + days);
    return date.toISOString().slice(0, 10);
}

export function addYearsIsoDate(years: number): string {
    const date = new Date();
    date.setFullYear(date.getFullYear() + years);
    return date.toISOString().slice(0, 10);
}

export async function capturePhase10Evidence(
    page: Page,
    scenarioId: string,
    label: string,
): Promise<void> {
    const dir = path.join(phase10TransactionEvidenceRoot, scenarioId);
    fs.mkdirSync(dir, { recursive: true });
    const safe = label.replace(/[^a-z0-9_-]+/gi, '-').toLowerCase();
    await page.screenshot({
        path: path.join(dir, `${safe}.png`),
        fullPage: true,
    });
}

function fleetTinkerEcho(php: string): string {
    return execFileSync('php', ['artisan', 'tinker', '--execute', php], {
        cwd: process.cwd(),
        encoding: 'utf8',
        timeout: 120_000,
        env: { ...process.env, ...e2eApplicationEnv() },
    }).trim();
}

/**
 * Re-seeds Demo Alpha when subscription modules/addons are stale (e.g. active
 * broker-only contract left over from an interrupted subscription experiment).
 */
export function ensureDemoFleetAssetsWorkspace(): void {
    const password =
        process.env.LOCAL_DEMO_PASSWORD?.trim() ??
        process.env.E2E_USER_PASSWORD?.trim() ??
        '';
    if (password === '') {
        throw new Error(
            'LOCAL_DEMO_PASSWORD (or E2E_USER_PASSWORD) is required for Phase 10 fleet E2E.',
        );
    }

    const status = fleetTinkerEcho(
        [
            'use App\\Models\\Company;',
            'use App\\Domains\\Subscription\\Entitlement\\CompanyCapabilityResolver;',
            'use App\\Domains\\Subscription\\Entitlement\\CompanyCapabilities;',
            'use App\\Domains\\Subscription\\Entitlement\\CoreModuleEntitlementResolver;',
            'use App\\Domains\\Subscription\\Enums\\SubscriptionModule;',
            'use Database\\Seeders\\LocalDemoWorkspaceSeeder;',
            '$company = Company::query()->where("name", LocalDemoWorkspaceSeeder::COMPANY_A_NAME)->whereNull("deactivated_at")->first();',
            'if ($company === null) { echo "missing"; }',
            'elseif (!app(CoreModuleEntitlementResolver::class)->isEntitled($company, SubscriptionModule::OwnFleet)) { echo "stale"; }',
            'else {',
            '  $caps = app(CompanyCapabilityResolver::class)->resolve($company);',
            '  $fleet = $caps["capabilities"][CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS]["mutate"] ?? false;',
            '  $maint = $caps["capabilities"][CompanyCapabilities::OWNFLEET_MAINTENANCE]["mutate"] ?? false;',
            '  $store = $caps["capabilities"][CompanyCapabilities::OWNFLEET_INVENTORY]["mutate"] ?? false;',
            '  echo ($fleet && $maint && $store) ? "ok" : "stale";',
            '}',
        ].join(' '),
    );

    if (status.endsWith('ok')) {
        return;
    }

    execSync(
        'php artisan db:seed --class=Database\\Seeders\\LocalDemoWorkspaceSeeder --no-interaction',
        {
            cwd: process.cwd(),
            stdio: 'pipe',
            timeout: 300_000,
            env: {
                ...process.env,
                ...e2eApplicationEnv(),
                LOCAL_DEMO_PASSWORD: password,
            },
        },
    );
}

export async function expectFleetWorkspaceHeading(
    page: Page,
    marker: string | RegExp,
): Promise<void> {
    await expect(page.getByText(marker).first()).toBeVisible({
        timeout: 20_000,
    });
    await expect(page.getByText(/Module Not Included/i)).toHaveCount(0);
}

export async function selectNativeOptionMatching(
    locator: Locator,
    pattern: RegExp,
): Promise<void> {
    const options = locator.locator('option');
    const count = await options.count();
    for (let i = 0; i < count; i += 1) {
        const text = (await options.nth(i).textContent()) ?? '';
        const value = await options.nth(i).getAttribute('value');
        if (!value || value === '') {
            continue;
        }
        if (pattern.test(text)) {
            await locator.selectOption(value);
            return;
        }
    }
    throw new Error(`No <option> matched ${pattern}`);
}

/** Prefer the dedicated FREE OwnFleet demo plate for fleet mutations. */
export async function selectFreeOwnVehicleInSelect(
    select: Locator,
): Promise<void> {
    await selectNativeOptionMatching(select, /FREE/i);
}

export function fleetDbExists(
    modelFqn: string,
    column: string,
    value: string,
): boolean {
    const shortName = modelFqn.split('\\').pop() ?? modelFqn;
    const encoded = Buffer.from(value, 'utf8').toString('base64');
    const php = [
        `use ${modelFqn};`,
        `$needle = base64_decode('${encoded}');`,
        `$ok = ${shortName}::query()->where('${column}', $needle)->exists();`,
        'echo $ok ? "yes" : "no";',
    ].join(' ');
    const out = fleetTinkerEcho(php);
    return out.endsWith('yes');
}
