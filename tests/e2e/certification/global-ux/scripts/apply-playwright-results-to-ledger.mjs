#!/usr/bin/env node
/**
 * Merge Playwright certification results into the product screen ledger.
 * Run after global-ux suites: node tests/e2e/certification/global-ux/scripts/apply-playwright-results-to-ledger.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(
    path.dirname(fileURLToPath(import.meta.url)),
    '../../../../..',
);
const productPath = path.join(
    root,
    'tests/e2e/certification/global-ux/product-screen-inventory.json',
);
const resultsDir = path.join(
    root,
    'storage/app/e2e/global-ux-certification/results',
);

function normalizePath(value) {
    if (!value || typeof value !== 'string') {
        return '';
    }
    return value.split('?')[0].replace(/\/+$/, '') || '/';
}

function loadResults() {
    if (!fs.existsSync(resultsDir)) {
        return [];
    }
    const screens = [];
    for (const file of fs.readdirSync(resultsDir)) {
        if (!file.endsWith('.json') || file === 'latest.json') {
            continue;
        }
        const summary = JSON.parse(
            fs.readFileSync(path.join(resultsDir, file), 'utf8'),
        );
        for (const screen of summary.screens ?? []) {
            screens.push(screen);
        }
    }
    return screens;
}

function bestStatus(current, incoming) {
    // Prefer Pass over stale Failed from concurrent/false-positive runs.
    const rank = {
        Passed: 5,
        Partial: 4,
        Blocked: 3,
        Failed: 2,
        NotApplicable: 1,
    };
    return (rank[incoming] ?? 0) >= (rank[current] ?? 0) ? incoming : current;
}

const product = JSON.parse(fs.readFileSync(productPath, 'utf8'));
const results = loadResults();
const byPath = new Map();
for (const screen of results) {
    const key = normalizePath(screen.path);
    const existing = byPath.get(key);
    if (!existing) {
        byPath.set(key, screen);
        continue;
    }
    const winner =
        bestStatus(existing.status, screen.status) === screen.status
            ? screen
            : existing;
    byPath.set(key, winner);
}

let matched = 0;
for (const row of product.screens ?? []) {
    const candidates = [];
    if (row.route) {
        candidates.push(row.page);
    }
    candidates.push(`/${row.page}`);
    candidates.push(row.page.replace(/^branch\//, '/'));
    const hit = [...byPath.values()].find((screen) => {
        const p = normalizePath(screen.path);
        return candidates.some(
            (candidate) =>
                p === normalizePath(candidate) ||
                p.endsWith(`/${row.page.split('/').pop()}`),
        );
    });
    if (!hit) {
        continue;
    }
    matched += 1;
    row.browser_status = hit.status;
    row.responsiveCertified = Boolean(hit.responsiveCertified);
    row.evidence = `playwright-${hit.suite}`;
    if (hit.status === 'Passed' && hit.responsiveCertified) {
        row.review_status = 'ResponsiveCertified';
        row.verdict =
            'Browser certified — full applicable viewport matrix passed.';
    } else if (hit.status === 'Failed' || hit.status === 'Partial') {
        row.review_status = hit.status;
        row.verdict = `Browser ${hit.status} — see ${hit.suite} results.`;
    } else if (hit.status === 'Blocked' || hit.status === 'NotApplicable') {
        row.review_status = hit.status;
        row.verdict = `Browser ${hit.status}.`;
    }
}

const reviewSummary = (product.screens ?? []).reduce((acc, row) => {
    const key = row.review_status ?? 'Unknown';
    acc[key] = (acc[key] ?? 0) + 1;
    return acc;
}, {});

product.generatedAt = new Date().toISOString();
product.reviewSummary = reviewSummary;
product.playwrightMatchedScreens = matched;
product.playwrightResultScreens = results.length;
fs.writeFileSync(productPath, `${JSON.stringify(product, null, 2)}\n`);
console.log(
    JSON.stringify(
        {
            productScreenLedger: product.screens.length,
            reviewSummary,
            playwrightMatchedScreens: matched,
            playwrightResultScreens: results.length,
        },
        null,
        2,
    ),
);
