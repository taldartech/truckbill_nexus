import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

export type RouteFixtureResolution = 'resolved' | 'blocked' | 'not-applicable';

export type RouteFixtureEntry = {
    fixtureId: string;
    routeTemplate: string;
    uri: string;
    module: string;
    persona: string;
    resolution: RouteFixtureResolution;
    resolvedPath: string | null;
    blockedReason: string | null;
};

export type RouteFixtureExport = {
    generatedAt: string;
    dynamicRouteCount: number;
    counts: Record<RouteFixtureResolution, number>;
    entries: RouteFixtureEntry[];
};

const FIXTURE_RELATIVE = 'storage/app/e2e/certification-route-fixtures.json';

export function certificationRouteFixturesPath(root?: string): string {
    return path.resolve(root ?? process.cwd(), FIXTURE_RELATIVE);
}

export function loadCertificationRouteFixtures(
    root?: string,
): RouteFixtureExport {
    const target = certificationRouteFixturesPath(root);
    if (!fs.existsSync(target)) {
        throw new Error(
            `Missing ${FIXTURE_RELATIVE}. Run: php artisan e2e:export-certification-route-fixtures`,
        );
    }

    return JSON.parse(fs.readFileSync(target, 'utf8')) as RouteFixtureExport;
}

export function ensureCertificationRouteFixtures(
    root?: string,
): RouteFixtureExport {
    const target = certificationRouteFixturesPath(root);
    if (fs.existsSync(target)) {
        return loadCertificationRouteFixtures(root);
    }

    const cwd = root ?? process.cwd();
    execFileSync(
        'php',
        ['artisan', 'e2e:export-certification-route-fixtures'],
        {
            cwd,
            stdio: ['ignore', 'pipe', 'pipe'],
            timeout: 120_000,
        },
    );

    return loadCertificationRouteFixtures(cwd);
}
