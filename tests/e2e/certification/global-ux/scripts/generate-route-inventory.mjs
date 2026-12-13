#!/usr/bin/env node
/**
 * Build machine-readable GET route inventory for global UX route sweeps.
 * Run: node tests/e2e/certification/global-ux/scripts/generate-route-inventory.mjs
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../../../..',
);
const output = path.join(
    root,
    'tests/e2e/certification/global-ux/route-inventory.json',
);

const raw = execFileSync('php', ['artisan', 'route:list', '--json'], {
    cwd: root,
    encoding: 'utf8',
});

/** @type {Array<{method:string,uri:string,name:string|null,middleware:string[]}>} */
const routes = JSON.parse(raw);

const EXCLUDED_URI_PREFIXES = [
    '_boost/',
    '_inertia/',
    'sanctum/',
    'storage/',
    'telescope/',
    'horizon/',
];

const EXCLUDED_NAME_PREFIXES = ['boost.', 'debugbar.'];

function moduleForUri(uri) {
    const segment = uri.split('/').filter(Boolean)[0] ?? 'root';
    if (segment === 'owner' || segment === 'management') {
        return 'owner';
    }
    if (segment === 'admin') {
        return 'admin';
    }
    if (
        ['login', 'register', 'forgot-password', 'reset-password'].includes(
            segment,
        )
    ) {
        return 'auth';
    }
    if (
        ['accounting', 'partload', 'broker', 'masters', 'operations'].includes(
            segment,
        )
    ) {
        return segment;
    }
    return 'branch';
}

const FRAGMENT_URI_PATTERNS = [
    /\/options$/i,
    /\/tds-for-payee$/i,
    /\/transporters$/i,
    /\/reconcile$/i,
    /^api\//i,
];

const NON_PAGE_URI_PATTERNS = [
    /\/export$/i,
    /\/export\//i,
    /\/download$/i,
    /\/print$/i,
    /\/print\//i,
    /\/preview$/i,
    /\/receipt$/i,
    /\/csv$/i,
    /\/pdf$/i,
    /\/logo$/i,
    /\/signature$/i,
    /\/attachments\//i,
];

function isNonPageRoute(uri) {
    return NON_PAGE_URI_PATTERNS.some((pattern) => pattern.test(uri));
}

function sweepTier(uri, middleware) {
    if (!middleware.includes('web')) {
        return 'excluded';
    }
    if (isNonPageRoute(uri)) {
        return 'download';
    }
    if (FRAGMENT_URI_PATTERNS.some((pattern) => pattern.test(uri))) {
        return 'fragment';
    }
    if (uri.includes('{')) {
        return 'dynamic';
    }
    if (uri.startsWith('owner/')) {
        return 'owner-static';
    }
    if (uri.startsWith('admin/')) {
        return 'admin-static';
    }
    if (uri === 'login' || uri.startsWith('password/') || uri === 'register') {
        return 'public-auth';
    }
    if (middleware.includes('branch.workspace')) {
        return 'branch-static';
    }
    if (middleware.includes('auth')) {
        return 'authenticated-static';
    }
    return 'public';
}

const applicable = routes
    .filter((route) => route.method === 'GET|HEAD' || route.method === 'GET')
    .filter((route) => route.uri !== 'up')
    .filter(
        (route) =>
            !EXCLUDED_URI_PREFIXES.some((prefix) =>
                route.uri.startsWith(prefix),
            ),
    )
    .filter(
        (route) =>
            !route.name ||
            !EXCLUDED_NAME_PREFIXES.some((prefix) =>
                route.name.startsWith(prefix),
            ),
    )
    .map((route) => {
        const middleware = Array.isArray(route.middleware)
            ? route.middleware
            : [];
        return {
            method: 'GET',
            path: `/${route.uri}`.replace(/\/+/g, '/'),
            uri: route.uri,
            name: route.name,
            module: moduleForUri(route.uri),
            sweepTier: sweepTier(route.uri, middleware),
            middleware,
            action: route.action ?? null,
        };
    })
    .sort((a, b) => a.path.localeCompare(b.path));

const summary = {
    generatedAt: new Date().toISOString(),
    total: applicable.length,
    byTier: applicable.reduce((acc, route) => {
        acc[route.sweepTier] = (acc[route.sweepTier] ?? 0) + 1;
        return acc;
    }, {}),
    byModule: applicable.reduce((acc, route) => {
        acc[route.module] = (acc[route.module] ?? 0) + 1;
        return acc;
    }, {}),
    routes: applicable,
};

fs.mkdirSync(path.dirname(output), { recursive: true });
fs.writeFileSync(output, `${JSON.stringify(summary, null, 2)}\n`);
console.log(`Wrote ${applicable.length} routes to ${output}`);
console.log(JSON.stringify(summary.byTier, null, 2));
