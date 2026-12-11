import { expect, test, type Page } from '@playwright/test';
import { classifyPageSurfaceAfterNavigation } from './certify-page-surface';
import {
    aggregateScreenStatus,
    CertificationResult,
    type CertificationViewportResult,
    classifyNavigationError,
    isScreenSuiteFailure,
} from './certification-status';
import { assertNoObviousLayoutFaults } from './layout-assertions';

const FIXTURE_ORIGIN =
    process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8000';

function viewportRows(
    names: string[],
    status: (typeof CertificationResult)[keyof typeof CertificationResult],
): CertificationViewportResult[] {
    return names.map((viewport) => ({
        viewport,
        status,
        checks: [{ id: 'stub', status }],
    }));
}

test.describe('Global UX certification — framework self-test', () => {
    test('aggregates Passed only when every required viewport Passed', () => {
        const names = [
            'mobile-390x844',
            'tablet-1024x768',
            'desktop-1920x1080',
        ];
        expect(
            aggregateScreenStatus(
                viewportRows(names, CertificationResult.Passed),
                names,
            ),
        ).toBe(CertificationResult.Passed);
    });

    test('aggregates Failed when any required viewport Failed', () => {
        const names = ['mobile-390x844', 'tablet-1024x768'];
        const rows: CertificationViewportResult[] = [
            {
                viewport: names[0],
                status: CertificationResult.Passed,
                checks: [],
            },
            {
                viewport: names[1],
                status: CertificationResult.Failed,
                checks: [],
            },
        ];
        expect(aggregateScreenStatus(rows, names)).toBe(
            CertificationResult.Failed,
        );
    });

    test('aggregates Partial when viewport rows are missing or mixed non-pass', () => {
        const names = [
            'mobile-390x844',
            'tablet-1024x768',
            'desktop-1920x1080',
        ];
        const partialExecution = viewportRows(
            ['mobile-390x844'],
            CertificationResult.Passed,
        );
        expect(aggregateScreenStatus(partialExecution, names)).toBe(
            CertificationResult.Partial,
        );

        const passedAndNa: CertificationViewportResult[] = [
            {
                viewport: 'mobile-390x844',
                status: CertificationResult.Passed,
                checks: [],
            },
            {
                viewport: 'tablet-1024x768',
                status: CertificationResult.NotApplicable,
                checks: [],
            },
        ];
        expect(
            aggregateScreenStatus(passedAndNa, [
                'mobile-390x844',
                'tablet-1024x768',
            ]),
        ).toBe(CertificationResult.Partial);
    });

    test('suite failure excludes Passed and NotApplicable-only screens', () => {
        expect(isScreenSuiteFailure(CertificationResult.Passed)).toBe(false);
        expect(isScreenSuiteFailure(CertificationResult.NotApplicable)).toBe(
            false,
        );
        expect(isScreenSuiteFailure(CertificationResult.Failed)).toBe(true);
        expect(isScreenSuiteFailure(CertificationResult.Partial)).toBe(true);
        expect(isScreenSuiteFailure(CertificationResult.Blocked)).toBe(true);
    });

    test('classifies login redirect as Failed', async ({ page }) => {
        await page.route('**/gw-login-redirect', async (route) => {
            await route.fulfill({
                status: 302,
                headers: { location: `${FIXTURE_ORIGIN}/login` },
            });
        });
        await page.route('**/login', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: '<html><body><h1>Login</h1></body></html>',
            }),
        );
        await page.goto(`${FIXTURE_ORIGIN}/gw-login-redirect`);
        const result = await classifyPageSurfaceAfterNavigation(
            page,
            '/broker/bilties',
            200,
        );
        expect(result.status).toBe(CertificationResult.Failed);
        expect(result.checks[0]?.id).toBe('screen-identity');
    });

    test('classifies HTTP 403 and 500 as Failed', async ({ page }) => {
        for (const status of [403, 500]) {
            await page.route(`**/gw-http-${status}`, (route) =>
                route.fulfill({ status, body: `error ${status}` }),
            );
            await page.goto(`${FIXTURE_ORIGIN}/gw-http-${status}`);
            const result = await classifyPageSurfaceAfterNavigation(
                page,
                `/gw-http-${status}`,
                status,
            );
            expect(result.status).toBe(CertificationResult.Failed);
            expect(result.checks[0]?.message).toContain(String(status));
        }
    });

    test('classifies JSON and fragment surfaces as NotApplicable', async ({
        page,
    }) => {
        await page.route('**/gw-json', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: '{"ok":true}',
            }),
        );
        await page.goto(`${FIXTURE_ORIGIN}/gw-json`);
        const json = await classifyPageSurfaceAfterNavigation(
            page,
            '/gw-json',
            200,
        );
        expect(json.status).toBe(CertificationResult.NotApplicable);

        await page.route('**/gw-fragment', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: '<html><body><div>partial fragment</div></body></html>',
            }),
        );
        await page.goto(`${FIXTURE_ORIGIN}/gw-fragment`);
        const fragment = await classifyPageSurfaceAfterNavigation(
            page,
            '/gw-fragment',
            200,
        );
        expect(fragment.status).toBe(CertificationResult.NotApplicable);
    });

    test('classifies download and network errors distinctly', () => {
        expect(classifyNavigationError('Download is starting')).toBe(
            CertificationResult.NotApplicable,
        );
        expect(classifyNavigationError('net::ERR_NETWORK_CHANGED')).toBe(
            CertificationResult.Blocked,
        );
    });

    test('classifies blocked navigation on route abort', async ({ page }) => {
        await page.route('**/gw-network-down', (route) =>
            route.abort('failed'),
        );
        let status:
            | (typeof CertificationResult)[keyof typeof CertificationResult]
            | null = null;
        try {
            await page.goto(`${FIXTURE_ORIGIN}/gw-network-down`);
        } catch (error) {
            status = classifyNavigationError(
                error instanceof Error ? error.message : String(error),
            );
        }
        expect(status).toBe(CertificationResult.Blocked);
    });

    test('fails when required primary action is missing', async ({ page }) => {
        await mountShellPage(page, `${FIXTURE_ORIGIN}/gw-missing-primary`);
        const primary = page.getByRole('button', { name: 'Create bilty' });
        await expect(
            assertNoObviousLayoutFaults(page, {
                primaryAction: primary,
                requirePrimaryAction: true,
                requireTopbar: true,
            }),
        ).rejects.toThrow(/primary action/i);
    });

    test('passes shell layout when landmarks exist across viewports', async ({
        page,
    }) => {
        await mountShellPage(page, `${FIXTURE_ORIGIN}/gw-pass`);
        for (const size of [
            { width: 390, height: 844 },
            { width: 1920, height: 1080 },
        ]) {
            await page.setViewportSize(size);
            await assertNoObviousLayoutFaults(page, { requireTopbar: true });
        }
    });
});

async function mountShellPage(page: Page, url: string): Promise<void> {
    await page.route('**/gw-pass**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: shellHtml('Operations'),
        }),
    );
    await page.route('**/gw-missing-primary**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'text/html',
            body: shellHtml('Operations'),
        }),
    );
    await page.goto(url);
}

function shellHtml(heading: string): string {
    return `<!doctype html><html><body>
<header data-testid="app-topbar" style="display:block;width:100%;height:48px;background:#eee">Topbar</header>
<main style="display:block;min-height:240px;padding:16px"><h1>${heading}</h1></main>
</body></html>`;
}
