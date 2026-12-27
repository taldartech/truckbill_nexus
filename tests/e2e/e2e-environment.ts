import fs from 'node:fs';
import path from 'node:path';

function readDotEnvValue(key: string): string | undefined {
    try {
        const contents = fs.readFileSync(
            path.resolve(process.cwd(), '.env'),
            'utf8',
        );
        const match = contents.match(new RegExp(`^${key}=(.*)$`, 'm'));
        if (!match) {
            return undefined;
        }

        return match[1].trim().replace(/^['"]|['"]$/g, '');
    } catch {
        return undefined;
    }
}

/**
 * Application env overrides shared by the Playwright web server and the E2E fixture
 * commands so both always target the same environment and database. Only explicit
 * E2E_* settings are applied; otherwise the inherited APP_ENV / DB_* (CI env or .env)
 * are used unchanged.
 *
 * Also strips disposable Pest/Postgres overrides (NEXUS_TEST_DB_PORT → nexus_test:5433)
 * so Playwright never accidentally points artisan serve at the PHPUnit database.
 */
export function e2eApplicationEnv(): Record<string, string> {
    const overrides: Record<string, string> = {};
    const appEnv = process.env.E2E_APP_ENV?.trim();
    const connection = process.env.E2E_CONNECTION?.trim();
    const database = process.env.E2E_DEV_DATABASE?.trim();
    const dbPort = process.env.E2E_DB_PORT?.trim();

    if (appEnv) {
        overrides.APP_ENV = appEnv;
    }

    if (connection) {
        overrides.DB_CONNECTION = connection;
    }

    if (database) {
        overrides.DB_DATABASE = database;
    }

    const targetingAppDatabase =
        Boolean(database) &&
        database !== 'nexus_test' &&
        database !== 'nexus_mysql_test';

    if (dbPort) {
        overrides.DB_PORT = dbPort;
    } else if (targetingAppDatabase) {
        overrides.DB_PORT = readDotEnvValue('DB_PORT') || '5432';
    }

    if (targetingAppDatabase) {
        // Prefer .env application credentials over disposable Pest shell exports.
        overrides.DB_HOST =
            process.env.E2E_DB_HOST?.trim() ||
            readDotEnvValue('DB_HOST') ||
            '127.0.0.1';
        overrides.DB_USERNAME =
            process.env.E2E_DB_USERNAME?.trim() ||
            readDotEnvValue('DB_USERNAME') ||
            'nexus_user';
        const password =
            process.env.E2E_DB_PASSWORD?.trim() ||
            readDotEnvValue('DB_PASSWORD');
        if (password !== undefined) {
            overrides.DB_PASSWORD = password;
        }
    }

    return overrides;
}

/**
 * Env for child artisan / webServer processes: apply overrides and drop Pest disposable vars.
 */
export function e2eProcessEnv(
    base: NodeJS.ProcessEnv = process.env,
): Record<string, string | undefined> {
    const env: Record<string, string | undefined> = {
        ...base,
        ...e2eApplicationEnv(),
    };
    delete env.NEXUS_TEST_DB_PORT;
    delete env.NEXUS_TEST_DB_HOST;
    delete env.NEXUS_TEST_DB_USERNAME;
    delete env.NEXUS_TEST_DB_PASSWORD;

    return env;
}

/**
 * Env for spec-level artisan fixture commands. Always matches the Playwright
 * web server database so leaked E2E_* overrides cannot split fixtures.
 */
export function e2eArtisanEnv(
    extra: Record<string, string | undefined> = {},
): Record<string, string | undefined> {
    return {
        ...e2eProcessEnv(),
        CACHE_STORE: process.env.CACHE_STORE ?? 'file',
        ...extra,
    };
}
