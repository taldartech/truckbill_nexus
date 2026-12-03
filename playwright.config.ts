import { defineConfig, devices } from '@playwright/test';
import { e2eApplicationEnv } from './tests/e2e/e2e-environment';

const baseURL = process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8000';

/**
 * Playwright E2E — Chromium only (PO-P1-DEPS-E2E).
 * Non-production environments only. Do not point at production.
 *
 * Uses Playwright-managed Chromium (`npx playwright install chromium`), resolved by
 * Playwright itself on every OS (honours PLAYWRIGHT_BROWSERS_PATH). Set
 * `PLAYWRIGHT_USE_SYSTEM_CHROME=1` to use installed Google Chrome (`channel: 'chrome'`).
 */
const useSystemChrome =
    process.env.PLAYWRIGHT_USE_SYSTEM_CHROME === '1' ||
    process.env.PLAYWRIGHT_USE_SYSTEM_CHROME === 'true';

export default defineConfig({
    testDir: './tests/e2e',
    globalSetup: './tests/e2e/global-setup.ts',
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 1 : 0,
    workers: 1,
    reporter: [
        ['list'],
        ['html', { open: 'never', outputFolder: 'storage/playwright-report' }],
    ],
    outputDir: 'storage/playwright-results',
    timeout: 120_000,
    expect: { timeout: 20_000 },
    use: {
        baseURL,
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
        video: 'off',
        actionTimeout: 30_000,
        navigationTimeout: 45_000,
        ...devices['Desktop Chrome'],
        ...(useSystemChrome ? { channel: 'chrome' as const } : {}),
    },
    projects: [
        {
            name: 'chromium',
            use: {
                ...devices['Desktop Chrome'],
                ...(useSystemChrome ? { channel: 'chrome' as const } : {}),
            },
        },
    ],
    // Only skip when explicitly "1"/"true". The string "0" must NOT disable the server
    // (CI #75: PLAYWRIGHT_SKIP_WEBSERVER=0 was truthy and caused ERR_CONNECTION_REFUSED).
    webServer: ['1', 'true', 'yes'].includes(
        String(process.env.PLAYWRIGHT_SKIP_WEBSERVER ?? '').toLowerCase(),
    )
        ? undefined
        : {
              command:
                  'php artisan serve --host=127.0.0.1 --port=8000 --no-reload',
              url: `${baseURL}/login`,
              // Merge inherited DB_*/APP_* so isolated nexus_test runs do not fall back to .env.
              env: {
                  ...process.env,
                  ...e2eApplicationEnv(),
              },
              reuseExistingServer: !process.env.CI,
              timeout: 180_000,
              stdout: 'pipe',
              stderr: 'pipe',
          },
});
