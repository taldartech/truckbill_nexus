import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { e2eProcessEnv } from './e2e-environment';

const FIXTURE_PATH = path.resolve(
    process.cwd(),
    'storage/app/e2e/broker-journey-auth.json',
);

/**
 * Demo-dependent journeys (E2E_REQUIRE_DEMO=1) need the Broker auth fixture on the
 * same database the Playwright web server uses. Other runs (e.g. CI login smoke)
 * need no operational fixtures. Global setup env is not inherited by workers, so
 * fixture values are exported here for the worker processes.
 */
export default async function globalSetup(): Promise<void> {
    const root = path.resolve(
        path.dirname(fileURLToPath(import.meta.url)),
        '../..',
    );

    // Playwright serves built assets via artisan; a leftover Vite `public/hot`
    // pointer leaves /login blank (no #email) when `npm run dev` is not running.
    const viteHot = path.join(root, 'public/hot');
    if (fs.existsSync(viteHot)) {
        fs.unlinkSync(viteHot);
    }

    try {
        execFileSync('php', ['artisan', 'e2e:ensure-auth-smoke'], {
            cwd: root,
            stdio: ['ignore', 'pipe', 'pipe'],
            timeout: 180_000,
            env: e2eProcessEnv(),
        });
    } catch (error: unknown) {
        const err = error as { stderr?: string; stdout?: string };
        // Auth smoke fixtures are required for login smoke; surface failure clearly.
        throw new Error(
            `e2e:ensure-auth-smoke failed:\n${err.stderr ?? ''}\n${err.stdout ?? ''}`,
        );
    }

    if (process.env.E2E_REQUIRE_DEMO !== '1') {
        return;
    }

    try {
        execFileSync('php', ['artisan', 'e2e:ensure-broker-journey'], {
            cwd: root,
            stdio: ['ignore', 'pipe', 'pipe'],
            timeout: 120_000,
            env: e2eProcessEnv(),
        });
    } catch (error: unknown) {
        const err = error as { stderr?: string; stdout?: string };
        throw new Error(
            `e2e:ensure-broker-journey failed:\n${err.stderr ?? ''}\n${err.stdout ?? ''}`,
        );
    }

    if (!fs.existsSync(FIXTURE_PATH)) {
        throw new Error(
            `Expected fixture at ${FIXTURE_PATH} after e2e:ensure-broker-journey.`,
        );
    }

    const fixture = JSON.parse(fs.readFileSync(FIXTURE_PATH, 'utf8')) as {
        email: string;
        password: string;
        company_name: string;
        company_id?: string;
        branch_id?: string;
    };

    if (!fixture.company_id || !fixture.branch_id) {
        throw new Error(
            'broker-journey-auth.json missing company_id/branch_id — re-run e2e:ensure-broker-journey.',
        );
    }

    process.env.E2E_BROKER_JOURNEY_EMAIL = fixture.email;
    process.env.E2E_BROKER_JOURNEY_PASSWORD = fixture.password;
    process.env.E2E_BROKER_JOURNEY_COMPANY = fixture.company_name;
    process.env.E2E_BROKER_JOURNEY_COMPANY_ID = fixture.company_id;
    process.env.E2E_BROKER_JOURNEY_BRANCH_ID = fixture.branch_id;
    process.env.E2E_USER_EMAIL = fixture.email;
    process.env.E2E_USER_PASSWORD = fixture.password;

    // Opt-in only: default CI Playwright must not depend on certification fixture export.
    if (process.env.GLOBAL_UX_DYNAMIC_SWEEP === '1') {
        try {
            execFileSync(
                'php',
                ['artisan', 'e2e:export-certification-route-fixtures'],
                {
                    cwd: root,
                    stdio: ['ignore', 'pipe', 'pipe'],
                    timeout: 120_000,
                    env: e2eProcessEnv(),
                },
            );
        } catch (error: unknown) {
            const err = error as { stderr?: string; stdout?: string };
            throw new Error(
                `e2e:export-certification-route-fixtures failed:\n${err.stderr ?? ''}\n${err.stdout ?? ''}`,
            );
        }
    }
}
