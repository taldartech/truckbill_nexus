#!/usr/bin/env node
/**
 * Machine counts for GLOBAL UX documentation reconciliation.
 * Run: node tests/e2e/certification/global-ux/scripts/reconcile-certification-counts.mjs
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
const product = JSON.parse(fs.readFileSync(productPath, 'utf8'));
const screens = product.screens ?? [];

const byReviewStatus = screens.reduce((acc, row) => {
    const key = row.review_status ?? 'Unknown';
    acc[key] = (acc[key] ?? 0) + 1;
    return acc;
}, {});

const ledgerTotal = screens.length;
const corrected = byReviewStatus.Corrected ?? 0;
const reviewed = byReviewStatus.Reviewed ?? 0;
const browserVerified = byReviewStatus.BrowserVerified ?? 0;

const evidenceRoot = path.join(
    root,
    'storage/app/e2e/global-ux-certification/results',
);
let responsiveCertifiedFromResults = 0;
const suiteSummaries = [];
if (fs.existsSync(evidenceRoot)) {
    for (const file of fs.readdirSync(evidenceRoot)) {
        if (!file.endsWith('.json')) {
            continue;
        }
        const summary = JSON.parse(
            fs.readFileSync(path.join(evidenceRoot, file), 'utf8'),
        );
        if (!summary?.counts) {
            continue;
        }
        suiteSummaries.push({
            file,
            suite: summary.suite,
            counts: summary.counts,
            screens: summary.screens?.length ?? 0,
        });
        responsiveCertifiedFromResults += summary.counts.Passed ?? 0;
    }
}

const fixturesPath = path.join(
    root,
    'storage/app/e2e/certification-route-fixtures.json',
);
let fixtureCounts = null;
if (fs.existsSync(fixturesPath)) {
    const fixtures = JSON.parse(fs.readFileSync(fixturesPath, 'utf8'));
    fixtureCounts = fixtures.counts ?? null;
}

const report = {
    generatedAt: new Date().toISOString(),
    productScreenLedger: ledgerTotal,
    reviewStatus: byReviewStatus,
    correctedExact: corrected,
    reviewedExact: reviewed,
    browserVerifiedExact: browserVerified,
    reviewSummaryDeclared: product.reviewSummary ?? null,
    responsiveCertifiedPassedScreensInResults: responsiveCertifiedFromResults,
    resultFiles: suiteSummaries,
    dynamicFixtureExport: fixtureCounts,
};

const outPath = path.join(
    root,
    'tests/e2e/certification/global-ux/certification-counts-snapshot.json',
);
fs.writeFileSync(outPath, `${JSON.stringify(report, null, 2)}\n`);
console.log(JSON.stringify(report, null, 2));
console.error(`Wrote ${outPath}`);
