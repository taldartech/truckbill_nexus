import fs from 'node:fs';
import path from 'node:path';
import {
    aggregateScreenStatus,
    CertificationResult,
    computeSuitePass,
    type CertificationResultStatus,
    type CertificationScreenResult,
    type CertificationViewportResult,
    emptyStatusCounts,
    summarizeScreens,
    type CertificationStatusCounts,
    type CertificationCheckResult,
} from './certification-status';
import { GLOBAL_UX_EVIDENCE_ROOT } from './evidence';

export type {
    CertificationCheckResult,
    CertificationResultStatus,
    CertificationScreenResult,
    CertificationViewportResult,
    CertificationStatusCounts,
};

export type CertificationRunSummary = {
    runId: string;
    startedAt: string;
    finishedAt: string;
    suite:
        | 'high-frequency'
        | 'route-sweep'
        | 'panel-sweep'
        | 'dynamic-route-sweep'
        | 'combined'
        | 'framework-self-test';
    counts: CertificationStatusCounts;
    /** True when no Failed / Partial / Blocked screens are recorded. */
    suitePass: boolean;
    screens: CertificationScreenResult[];
    /** @deprecated Use counts.Passed */
    pass: number;
    /** @deprecated Use counts.Failed */
    fail: number;
    /** @deprecated Use counts.NotApplicable + counts.Blocked */
    skip: number;
};

function resultsPath(runId: string): string {
    return path.join(GLOBAL_UX_EVIDENCE_ROOT, 'results', `${runId}.json`);
}

function latestPath(): string {
    return path.join(GLOBAL_UX_EVIDENCE_ROOT, 'results', 'latest.json');
}

export class CertificationResultsWriter {
    private readonly runId: string;

    private readonly startedAt: string;

    private readonly suite: CertificationRunSummary['suite'];

    private screens: CertificationScreenResult[] = [];

    constructor(suite: CertificationRunSummary['suite']) {
        this.suite = suite;
        this.startedAt = new Date().toISOString();
        this.runId = `${suite}-${this.startedAt.replace(/[:.]/g, '-')}`;
        fs.mkdirSync(path.join(GLOBAL_UX_EVIDENCE_ROOT, 'results'), {
            recursive: true,
        });
    }

    recordScreen(
        result: Omit<
            CertificationScreenResult,
            'finishedAt' | 'responsiveCertified' | 'status'
        > & {
            status?: CertificationResultStatus;
            requiredViewports?: readonly string[];
        },
    ): void {
        const requiredViewports =
            result.requiredViewports ??
            result.viewports.map((viewport) => viewport.viewport);
        const status =
            result.status ??
            aggregateScreenStatus(result.viewports, requiredViewports);

        this.screens.push({
            ...result,
            status,
            responsiveCertified: status === CertificationResult.Passed,
            finishedAt: new Date().toISOString(),
        });
        this.flush();
    }

    finalize(): CertificationRunSummary {
        const summary = this.buildSummary(new Date().toISOString());
        const payload = JSON.stringify(summary, null, 2);
        fs.writeFileSync(resultsPath(this.runId), payload);
        fs.writeFileSync(latestPath(), payload);

        return summary;
    }

    private flush(): void {
        const payload = JSON.stringify(this.buildSummary(null), null, 2);
        fs.writeFileSync(resultsPath(this.runId), payload);
    }

    private buildSummary(finishedAt: string | null): CertificationRunSummary {
        const counts = summarizeScreens(this.screens);

        return {
            runId: this.runId,
            startedAt: this.startedAt,
            finishedAt: finishedAt ?? this.startedAt,
            suite: this.suite,
            counts,
            suitePass: computeSuitePass(counts),
            pass: counts.Passed,
            fail: counts.Failed,
            skip: counts.NotApplicable + counts.Blocked,
            screens: this.screens,
        };
    }
}

export { aggregateScreenStatus, computeSuitePass, emptyStatusCounts };
