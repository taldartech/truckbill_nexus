import fs from 'node:fs';
import path from 'node:path';
import { GLOBAL_UX_EVIDENCE_ROOT } from './evidence';

export type CertificationCheckStatus = 'pass' | 'fail' | 'skip';

export type CertificationCheckResult = {
    id: string;
    status: CertificationCheckStatus;
    message?: string;
};

export type CertificationViewportResult = {
    viewport: string;
    status: CertificationCheckStatus;
    checks: CertificationCheckResult[];
    evidencePath?: string;
    error?: string;
};

export type CertificationScreenResult = {
    module: string;
    screen: string;
    path: string;
    suite: 'high-frequency' | 'route-sweep' | 'panel-sweep';
    viewports: CertificationViewportResult[];
    status: CertificationCheckStatus;
    finishedAt: string;
};

export type CertificationRunSummary = {
    runId: string;
    startedAt: string;
    finishedAt: string;
    suite: 'high-frequency' | 'route-sweep' | 'panel-sweep' | 'combined';
    pass: number;
    fail: number;
    skip: number;
    screens: CertificationScreenResult[];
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

    recordScreen(result: Omit<CertificationScreenResult, 'finishedAt'>): void {
        this.screens.push({
            ...result,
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
        let pass = 0;
        let fail = 0;
        let skip = 0;

        for (const screen of this.screens) {
            if (screen.status === 'pass') {
                pass += 1;
            } else if (screen.status === 'fail') {
                fail += 1;
            } else {
                skip += 1;
            }
        }

        return {
            runId: this.runId,
            startedAt: this.startedAt,
            finishedAt: finishedAt ?? this.startedAt,
            suite: this.suite,
            pass,
            fail,
            skip,
            screens: this.screens,
        };
    }
}
