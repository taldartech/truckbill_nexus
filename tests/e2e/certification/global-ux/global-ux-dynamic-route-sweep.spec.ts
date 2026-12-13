import { expect, test } from '@playwright/test';
import { certifyRouteFixtureEntry } from './certify-route-fixture';
import { isScreenSuiteFailure } from './certification-status';
import { enterCertificationPersona } from './fixtures/enter-certification-persona';
import type { CertificationPersonaId } from './fixtures/certification-personas';
import {
    ensureCertificationRouteFixtures,
    type RouteFixtureEntry,
} from './fixtures/load-route-fixtures';
import {
    DYNAMIC_SWEEP_MODULES,
    filterSweepModules,
    groupFixturesByModule,
} from './fixtures/route-fixture-registry';
import { CertificationResultsWriter } from './results-writer';

/**
 * Dynamic route layout certification — not part of default CI smoke.
 *
 * Env:
 * - E2E_REQUIRE_DEMO=1
 * - GLOBAL_UX_DYNAMIC_SWEEP=1 (explicit opt-in)
 * - GLOBAL_UX_ROUTE_SWEEP_FULL_VIEWPORTS=1 (optional 10-viewport matrix)
 * - GLOBAL_UX_DYNAMIC_SWEEP_MODULES=broker,partload (optional batch)
 */

function demoPassword(): string {
    return (
        process.env.LOCAL_DEMO_PASSWORD ?? process.env.E2E_USER_PASSWORD ?? ''
    );
}

function dynamicSweepEnabled(): boolean {
    return (
        process.env.E2E_REQUIRE_DEMO === '1' &&
        process.env.GLOBAL_UX_DYNAMIC_SWEEP === '1' &&
        demoPassword() !== ''
    );
}

let resultsWriter: CertificationResultsWriter;

test.describe('Global UX certification — dynamic route sweep @dynamic-route-sweep', () => {
    test.beforeAll(() => {
        resultsWriter = new CertificationResultsWriter('dynamic-route-sweep');
    });

    for (const module of DYNAMIC_SWEEP_MODULES) {
        test(`${module} — resolved demo dynamic GET routes`, async ({
            page,
        }) => {
            test.skip(
                !dynamicSweepEnabled(),
                'Requires E2E_REQUIRE_DEMO=1, GLOBAL_UX_DYNAMIC_SWEEP=1, and LOCAL_DEMO_PASSWORD.',
            );

            const moduleFilter = filterSweepModules(
                process.env.GLOBAL_UX_DYNAMIC_SWEEP_MODULES?.split(',') ?? [],
            );
            if (moduleFilter !== null && !moduleFilter.has(module)) {
                test.skip();
            }

            const exportFixtures = ensureCertificationRouteFixtures();
            const byModule = groupFixturesByModule(exportFixtures.entries);
            const entries = (byModule.get(module) ?? []).filter(
                (entry) => entry.resolution === 'resolved',
            );
            if (entries.length === 0) {
                test.skip(
                    true,
                    `No resolved dynamic fixtures for module ${module}`,
                );
            }

            test.setTimeout(
                process.env.GLOBAL_UX_ROUTE_SWEEP_FULL_VIEWPORTS === '1'
                    ? 14_400_000
                    : 900_000,
            );

            await enterCertificationPersona(
                page,
                entries[0].persona as CertificationPersonaId,
            );

            const useFullMatrix =
                process.env.GLOBAL_UX_ROUTE_SWEEP_FULL_VIEWPORTS === '1';
            const failures: string[] = [];

            for (const entry of entries) {
                if (entry.persona !== entries[0].persona) {
                    await enterCertificationPersona(
                        page,
                        entry.persona as CertificationPersonaId,
                    );
                }
                const status = await certifyRouteFixtureEntry(
                    page,
                    resultsWriter,
                    entry,
                    {
                        routeSweepViewports: {
                            useFullCertificationViewports: useFullMatrix,
                        },
                    },
                );
                if (isScreenSuiteFailure(status)) {
                    failures.push(`${entry.resolvedPath} (${status})`);
                }
            }

            expect(
                failures,
                `${module} dynamic failures: ${failures.slice(0, 12).join(', ')}`,
            ).toEqual([]);
        });
    }

    test('registry — blocked and not-applicable dynamic routes recorded', async () => {
        test.skip(
            !dynamicSweepEnabled(),
            'Requires E2E_REQUIRE_DEMO=1, GLOBAL_UX_DYNAMIC_SWEEP=1, and LOCAL_DEMO_PASSWORD.',
        );

        const exportFixtures = ensureCertificationRouteFixtures();
        const ledger: RouteFixtureEntry[] = exportFixtures.entries.filter(
            (entry) => entry.resolution !== 'resolved',
        );
        if (ledger.length === 0) {
            resultsWriter.finalize();
            return;
        }

        const useFullMatrix =
            process.env.GLOBAL_UX_ROUTE_SWEEP_FULL_VIEWPORTS === '1';
        for (const entry of ledger) {
            await certifyRouteFixtureEntry(null, resultsWriter, entry, {
                routeSweepViewports: {
                    useFullCertificationViewports: useFullMatrix,
                },
            });
        }

        resultsWriter.finalize();
    });
});
