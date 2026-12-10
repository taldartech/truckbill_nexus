import fs from 'node:fs';
import path from 'node:path';
import type { Page } from '@playwright/test';

export type UxMetricSource = 'measured' | 'estimated' | 'unchanged' | 'n/a';

export type DomUxCounters = {
    clicks: number;
    keyPresses: number;
    fieldEntries: number;
    repeatedFieldTouches: number;
};

export type UxJourneyMeasurement = {
    scenario: string;
    tree: 'after' | 'baseline';
    source: 'measured';
    clicks: number;
    keyboardInteractions: number;
    manualFieldEntries: number;
    repeatedDataEntry: number;
    pageTransitions: number;
    inertiaVisits: number;
    networkRequests: number;
    journeyDurationMs: number;
    notes: string[];
};

const EVIDENCE_DIR = path.resolve(
    process.cwd(),
    'storage/app/e2e/ux-before-after',
);

declare global {
    interface Window {
        __uxJourney?: DomUxCounters & {
            fieldTouches: Record<string, number>;
        };
    }
}

/**
 * Attach DOM listeners (via init script) and Playwright response hooks for one journey slice.
 * Call before the first navigation in the measured segment; call {@link collectUxJourneyMetrics} at the end.
 */
export async function startUxJourneyMeter(page: Page): Promise<{
    startedAt: number;
    inertiaVisits: { count: number };
    networkRequests: { count: number };
}> {
    const startedAt = Date.now();
    const inertiaVisits = { count: 0 };
    const networkRequests = { count: 0 };

    try {
        await page.evaluate(() => {
            sessionStorage.removeItem('truckbill-ux-journey-meter-v1');
            sessionStorage.removeItem('truckbill-ux-journey-listeners-v1');
        });
    } catch {
        // Page not ready yet — the next navigation will still attach listeners.
    }

    await page.addInitScript(() => {
        const storageKey = 'truckbill-ux-journey-meter-v1';
        const listenersKey = 'truckbill-ux-journey-listeners-v1';

        type JourneyState = {
            clicks: number;
            keyPresses: number;
            fieldEntries: number;
            repeatedFieldTouches: number;
            fieldTouches: Record<string, number>;
        };

        const loadState = (): JourneyState => {
            try {
                const raw = sessionStorage.getItem(storageKey);
                if (raw) {
                    return JSON.parse(raw) as JourneyState;
                }
            } catch {
                // ignore corrupt session storage
            }

            return {
                clicks: 0,
                keyPresses: 0,
                fieldEntries: 0,
                repeatedFieldTouches: 0,
                fieldTouches: {},
            };
        };

        const persistState = (state: JourneyState): void => {
            window.__uxJourney = state;
            sessionStorage.setItem(storageKey, JSON.stringify(state));
        };

        persistState(loadState());

        if (sessionStorage.getItem(listenersKey) === '1') {
            return;
        }

        sessionStorage.setItem(listenersKey, '1');

        const ignoredKeys = new Set([
            'Shift',
            'Control',
            'Meta',
            'Alt',
            'CapsLock',
            'Tab',
        ]);

        const bumpClick = (): void => {
            const next = loadState();
            next.clicks += 1;
            persistState(next);
        };

        document.addEventListener('click', bumpClick, true);
        document.addEventListener('pointerup', bumpClick, true);

        document.addEventListener(
            'keydown',
            (event) => {
                if (ignoredKeys.has(event.key)) {
                    return;
                }
                const next = loadState();
                next.keyPresses += 1;
                persistState(next);
            },
            true,
        );

        document.addEventListener(
            'input',
            (event) => {
                const target = event.target;
                if (!(target instanceof HTMLElement)) {
                    return;
                }
                const name =
                    (target instanceof HTMLInputElement ||
                        target instanceof HTMLTextAreaElement ||
                        target instanceof HTMLSelectElement) &&
                    (target.name || target.id)
                        ? target.name || target.id
                        : (target.getAttribute('data-testid') ??
                          'anonymous-field');

                const next = loadState();
                next.fieldEntries += 1;
                const touches = (next.fieldTouches[name] ?? 0) + 1;
                next.fieldTouches[name] = touches;
                if (touches > 1) {
                    next.repeatedFieldTouches += 1;
                }
                persistState(next);
            },
            true,
        );
    });

    page.on('response', (response) => {
        const request = response.request();
        const type = request.resourceType();
        if (type !== 'document' && type !== 'xhr' && type !== 'fetch') {
            return;
        }
        networkRequests.count += 1;
        if (response.headers()['x-inertia']) {
            inertiaVisits.count += 1;
        }
    });

    return { startedAt, inertiaVisits, networkRequests };
}

export async function collectUxJourneyMetrics(
    page: Page,
    scenario: string,
    tree: 'after' | 'baseline',
    startedAt: number,
    inertiaVisits: { count: number },
    networkRequests: { count: number },
    notes: string[] = [],
): Promise<UxJourneyMeasurement> {
    const dom = await page.evaluate(() => {
        const journey = window.__uxJourney;
        if (!journey) {
            return {
                clicks: 0,
                keyPresses: 0,
                fieldEntries: 0,
                repeatedFieldTouches: 0,
            };
        }

        return {
            clicks: journey.clicks,
            keyPresses: journey.keyPresses,
            fieldEntries: journey.fieldEntries,
            repeatedFieldTouches: journey.repeatedFieldTouches,
        };
    });

    return {
        scenario,
        tree,
        source: 'measured',
        clicks: dom.clicks,
        keyboardInteractions: dom.keyPresses,
        manualFieldEntries: dom.fieldEntries,
        repeatedDataEntry: dom.repeatedFieldTouches,
        pageTransitions: inertiaVisits.count,
        inertiaVisits: inertiaVisits.count,
        networkRequests: networkRequests.count,
        journeyDurationMs: Date.now() - startedAt,
        notes: [
            ...notes,
            'Duration is Playwright wall time (includes explicit waits), not human operator time.',
        ],
    };
}

export function writeUxMeasurements(
    filename: string,
    rows: UxJourneyMeasurement[],
): string {
    fs.mkdirSync(EVIDENCE_DIR, { recursive: true });
    const target = path.join(EVIDENCE_DIR, filename);
    fs.writeFileSync(
        target,
        `${JSON.stringify({ capturedAt: new Date().toISOString(), rows }, null, 2)}\n`,
    );

    return target;
}
