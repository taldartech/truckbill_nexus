#!/usr/bin/env node
/**
 * Reconcile GLOBAL UX screen inventory counts (read-only).
 * Run: node tests/e2e/certification/global-ux/scripts/count-screen-inventory.mjs
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../../../..',
);

const pagesDir = path.join(root, 'resources/js/pages');

function walkTsx(dir) {
    const out = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            out.push(...walkTsx(full));
        } else if (entry.name.endsWith('.tsx')) {
            out.push(path.relative(pagesDir, full));
        }
    }
    return out;
}

const pageFiles = walkTsx(pagesDir).sort();

const inertiaPhp = execFileSync(
    'rg',
    ['-o', "Inertia::render\\(\\s*'([^']+)'", 'app', '-g', '*.php'],
    { cwd: root, encoding: 'utf8' },
);
let inertiaPhp2 = '';
try {
    inertiaPhp2 = execFileSync(
        'rg',
        ['-o', 'Inertia::render\\(\\s*"([^"]+)"', 'app', '-g', '*.php'],
        { cwd: root, encoding: 'utf8' },
    );
} catch {
    inertiaPhp2 = '';
}

const uniqueInertia = new Set();
for (const block of [inertiaPhp, inertiaPhp2]) {
    for (const line of block.split('\n')) {
        const m = line.match(/Inertia::render\(\s*['"]([^'"]+)['"]/);
        if (m) {
            uniqueInertia.add(m[1]);
        }
    }
}

// Fallback: grep file contents if rg output format differs
if (uniqueInertia.size < 50) {
    const phpFiles = execFileSync('find', ['app', '-name', '*.php'], {
        cwd: root,
        encoding: 'utf8',
    })
        .trim()
        .split('\n')
        .filter(Boolean);
    const re = /Inertia::render\(\s*['"]([^'"]+)['"]/g;
    for (const rel of phpFiles) {
        const content = fs.readFileSync(path.join(root, rel), 'utf8');
        let match;
        while ((match = re.exec(content)) !== null) {
            uniqueInertia.add(match[1]);
        }
    }
}

const inertiaAsFiles = [...uniqueInertia].map((p) => `${p}.tsx`);
const routedWithoutFile = inertiaAsFiles.filter((f) => !pageFiles.includes(f));
const pageFilesNotInertia = pageFiles.filter((f) => {
    const base = f.replace(/\.tsx$/, '');
    return !uniqueInertia.has(base);
});

const inventoryPath = path.join(
    root,
    'tests/e2e/certification/global-ux/route-inventory.json',
);
const inventory = JSON.parse(fs.readFileSync(inventoryPath, 'utf8'));

const USER_FACING_EXCLUDE_TIERS = new Set(['download', 'fragment', 'excluded']);

const routedCandidate = inventory.routes.filter(
    (route) => !USER_FACING_EXCLUDE_TIERS.has(route.sweepTier),
);

const productInventoryPath = path.join(
    root,
    'tests/e2e/certification/global-ux/product-screen-inventory.json',
);
let productReviewSummary = null;
if (fs.existsSync(productInventoryPath)) {
    productReviewSummary = JSON.parse(
        fs.readFileSync(productInventoryPath, 'utf8'),
    ).reviewSummary;
}

const summary = {
    generatedAt: new Date().toISOString(),
    head: execFileSync('git', ['rev-parse', 'HEAD'], {
        cwd: root,
        encoding: 'utf8',
    }).trim(),
    pageFiles: pageFiles.length,
    uniqueInertiaComponents: uniqueInertia.size,
    nonRoutedPageModules: pageFilesNotInertia.length,
    routeInventoryTotalGet: inventory.total,
    e2ePageCapableGetRoutes: routedCandidate.length,
    productScreenLedger: productReviewSummary
        ? Object.values(productReviewSummary).reduce((a, b) => a + b, 0)
        : uniqueInertia.size,
    productReviewSummary,
    bySweepTier: inventory.byTier,
    moduleBreakdownRouted: routedCandidate.reduce((acc, route) => {
        acc[route.module] = (acc[route.module] ?? 0) + 1;
        return acc;
    }, {}),
    sampleNonRoutedPageModules: pageFilesNotInertia.slice(0, 15),
    sampleInertiaMissingFile: routedWithoutFile.slice(0, 10),
};

const outPath = path.join(
    root,
    'tests/e2e/certification/global-ux/screen-inventory-summary.json',
);
fs.writeFileSync(outPath, `${JSON.stringify(summary, null, 2)}\n`);
console.log(JSON.stringify(summary, null, 2));
console.error(`Wrote ${outPath}`);
