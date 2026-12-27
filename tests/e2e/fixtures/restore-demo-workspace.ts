import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { e2eArtisanEnv } from '../e2e-environment';

/**
 * Restore the shared LocalDemoWorkspaceSeeder personas after a destructive
 * Playwright spec so later demo journeys are not order-dependent.
 */
export function restoreSharedDemoWorkspace(): void {
    const env = e2eArtisanEnv();
    if (env.DB_DATABASE !== 'nexus_test' || env.APP_ENV !== 'testing') {
        return;
    }

    const password = (
        env.LOCAL_DEMO_PASSWORD ??
        env.E2E_USER_PASSWORD ??
        ''
    ).trim();
    if (password === '') {
        return;
    }

    execFileSync(
        'php',
        [
            'artisan',
            'db:seed',
            '--class=LocalDemoWorkspaceSeeder',
            '--force',
            '--no-interaction',
        ],
        {
            cwd: process.cwd(),
            env: e2eArtisanEnv({ LOCAL_DEMO_PASSWORD: password }),
            encoding: 'utf8',
            timeout: 300_000,
            stdio: ['ignore', 'pipe', 'pipe'],
        },
    );

    execFileSync('php', ['artisan', 'e2e:ensure-broker-journey'], {
        cwd: process.cwd(),
        env: e2eArtisanEnv({
            LOCAL_DEMO_PASSWORD: password,
            E2E_ALLOW_DEMO_SEED: 'true',
            E2E_FORCE_TEST_DATABASE: 'true',
        }),
        encoding: 'utf8',
        timeout: 300_000,
        stdio: ['ignore', 'pipe', 'pipe'],
    });

    execFileSync('php', ['artisan', 'e2e:ensure-auth-smoke'], {
        cwd: process.cwd(),
        env: e2eArtisanEnv({
            LOCAL_DEMO_PASSWORD: password,
            E2E_ALLOW_DEMO_SEED: 'true',
            E2E_FORCE_TEST_DATABASE: 'true',
        }),
        encoding: 'utf8',
        timeout: 180_000,
        stdio: ['ignore', 'pipe', 'pipe'],
    });

    const sessionDir = path.resolve(process.cwd(), 'storage/app/e2e');
    if (!fs.existsSync(sessionDir)) {
        return;
    }

    for (const file of fs.readdirSync(sessionDir)) {
        if (file.startsWith('session-') && file.endsWith('.json')) {
            fs.unlinkSync(path.join(sessionDir, file));
        }
    }
}
