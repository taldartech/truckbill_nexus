import { expect, test, type Page } from '@playwright/test';
import { loginAndEnterBrokerBranch } from '../../fixtures/broker-workflow';
import { captureLayoutEvidence } from './evidence';
import {
    HIGH_FREQUENCY_SCREENS,
    type HighFrequencyPathHelpers,
} from './high-frequency-targets';
import {
    aggregateScreenStatus,
    CertificationResult,
    isScreenSuiteFailure,
} from './certification-status';
import { assertNoObviousLayoutFaults } from './layout-assertions';
import { CertificationResultsWriter } from './results-writer';
import { CERTIFICATION_VIEWPORTS } from './viewports';

/**
 * High-frequency operational screens — full viewport matrix + layout assertions.
 * Evidence: storage/app/e2e/global-ux-certification/{module}/{screen}/{viewport}/
 * Requires: E2E_REQUIRE_DEMO=1
 */

let resultsWriter: CertificationResultsWriter;

test.describe('Global UX certification — high frequency', () => {
    test.beforeAll(() => {
        resultsWriter = new CertificationResultsWriter('high-frequency');
    });

    test.afterAll(() => {
        resultsWriter.finalize();
    });

    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    async function pathHelpers(page: Page): Promise<HighFrequencyPathHelpers> {
        return {
            gotoFirstTableRowLink: async (
                indexPath: string,
                filterText?: RegExp,
            ) => {
                await page.goto(indexPath);
                await page.waitForLoadState('networkidle');
                let rows = page.locator('table tbody tr');
                if (filterText) {
                    rows = rows.filter({ hasText: filterText });
                }
                const link = rows.first().getByRole('link').first();
                await expect(link).toBeVisible({ timeout: 20_000 });
                const href = await link.getAttribute('href');
                if (!href) {
                    throw new Error(
                        `No href on first row link at ${indexPath}`,
                    );
                }
                await link.click();
                await page.waitForLoadState('networkidle');

                return href.startsWith('/') ? href : new URL(href).pathname;
            },
        };
    }

    for (const screen of HIGH_FREQUENCY_SCREENS) {
        test(`${screen.id} @ full viewport matrix`, async ({ page }) => {
            test.setTimeout(600_000);
            await loginAndEnterBrokerBranch(page);
            const helpers = await pathHelpers(page);

            const resolvedPath =
                typeof screen.path === 'string'
                    ? screen.path
                    : await screen.path(helpers);

            const viewportResults = [];

            const requiredViewports = CERTIFICATION_VIEWPORTS.map(
                (viewport) => viewport.name,
            );

            for (const viewport of CERTIFICATION_VIEWPORTS) {
                await page.setViewportSize({
                    width: viewport.width,
                    height: viewport.height,
                });
                await page.goto(resolvedPath);
                await expect(page.getByTestId('app-topbar')).toBeVisible({
                    timeout: 25_000,
                });
                const heading = page
                    .getByRole('heading', { name: screen.heading })
                    .first();
                if ((await heading.count()) > 0) {
                    await expect(heading).toBeVisible({ timeout: 25_000 });
                } else {
                    await expect(
                        page.getByText(screen.heading).first(),
                    ).toBeVisible({
                        timeout: 25_000,
                    });
                }

                const checks: {
                    id: string;
                    status: (typeof CertificationResult)[keyof typeof CertificationResult];
                    message?: string;
                }[] = [];

                try {
                    const primary = screen.primaryAction
                        ? page
                              .getByRole('button', {
                                  name: screen.primaryAction,
                              })
                              .or(
                                  page.getByRole('link', {
                                      name: screen.primaryAction,
                                  }),
                              )
                        : undefined;

                    await assertNoObviousLayoutFaults(page, {
                        primaryAction: primary,
                        quickAddFieldIds: screen.quickAddFieldIds,
                        inputOverlapSelector: screen.inputOverlapSelector,
                        skipDocumentOverflow: screen.skipDocumentOverflow,
                        requirePrimaryAction: Boolean(screen.primaryAction),
                        requireTopbar: true,
                        checkSidebarToggle:
                            viewport.width >= 768 &&
                            viewport.name === 'desktop-1920x1080',
                    });
                    checks.push({
                        id: 'layout-core',
                        status: CertificationResult.Passed,
                    });
                } catch (error) {
                    const message =
                        error instanceof Error ? error.message : String(error);
                    checks.push({
                        id: 'layout-core',
                        status: CertificationResult.Failed,
                        message,
                    });
                }

                const evidencePath = await captureLayoutEvidence(
                    page,
                    screen.module,
                    screen.id,
                    viewport.name,
                );

                const failed = checks.some(
                    (check) => check.status === CertificationResult.Failed,
                );
                viewportResults.push({
                    viewport: viewport.name,
                    status: failed
                        ? CertificationResult.Failed
                        : CertificationResult.Passed,
                    checks,
                    evidencePath,
                });

                if (failed) {
                    expect
                        .soft(
                            checks.find(
                                (c) => c.status === CertificationResult.Failed,
                            )?.message,
                        )
                        .toBeTruthy();
                }
            }

            const screenStatus = aggregateScreenStatus(
                viewportResults,
                requiredViewports,
            );

            resultsWriter.recordScreen({
                module: screen.module,
                screen: screen.id,
                path: resolvedPath,
                suite: 'high-frequency',
                status: screenStatus,
                requiredViewports,
                viewports: viewportResults,
            });

            expect(
                isScreenSuiteFailure(screenStatus),
                `layout failures recorded for ${screen.id} — see results JSON (${screenStatus})`,
            ).toBe(false);
        });
    }
});
