import fs from 'node:fs';
import path from 'node:path';
import { expect, type Page } from '@playwright/test';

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

const METER_STORAGE_KEY = 'truckbill-ux-journey-meter-v1';
const METER_ACTIVE_KEY = 'truckbill-ux-journey-meter-active-v1';

declare global {
    interface Window {
        __uxJourney?: DomUxCounters & {
            fieldTouches: Record<string, number>;
        };
        __uxJourneyListenersAttached?: boolean;
        __uxJourneyMeterActive?: boolean;
    }
}

export type UxJourneyMeterHandles = {
    startedAt: number;
    inertiaVisits: { count: number };
    networkRequests: { count: number };
};

/**
 * Idempotent browser-side meter: listeners attach once per document; counters persist in sessionStorage across Inertia visits.
 */
export async function installUxJourneyMeter(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const storageKey = 'truckbill-ux-journey-meter-v1';
        const activeKey = 'truckbill-ux-journey-meter-active-v1';

        type JourneyState = {
            clicks: number;
            keyPresses: number;
            fieldEntries: number;
            repeatedFieldTouches: number;
            fieldTouches: Record<string, number>;
        };

        const emptyState = (): JourneyState => ({
            clicks: 0,
            keyPresses: 0,
            fieldEntries: 0,
            repeatedFieldTouches: 0,
            fieldTouches: {},
        });

        const isActive = (): boolean => {
            try {
                return sessionStorage.getItem(activeKey) === '1';
            } catch {
                return window.__uxJourneyMeterActive === true;
            }
        };

        const loadState = (): JourneyState => {
            if (window.__uxJourney) {
                return {
                    clicks: window.__uxJourney.clicks,
                    keyPresses: window.__uxJourney.keyPresses,
                    fieldEntries: window.__uxJourney.fieldEntries,
                    repeatedFieldTouches:
                        window.__uxJourney.repeatedFieldTouches,
                    fieldTouches: window.__uxJourney.fieldTouches ?? {},
                };
            }

            try {
                const raw = sessionStorage.getItem(storageKey);
                if (raw) {
                    return JSON.parse(raw) as JourneyState;
                }
            } catch {
                // ignore corrupt or unavailable session storage
            }

            return emptyState();
        };

        const persistState = (state: JourneyState): void => {
            window.__uxJourney = state;
            try {
                sessionStorage.setItem(storageKey, JSON.stringify(state));
            } catch {
                // isolated documents may block sessionStorage
            }
        };

        persistState(loadState());

        if (window.__uxJourneyListenersAttached) {
            return;
        }

        window.__uxJourneyListenersAttached = true;

        const ignoredKeys = new Set([
            'Shift',
            'Control',
            'Meta',
            'Alt',
            'CapsLock',
            'Tab',
        ]);

        const bumpClick = (): void => {
            if (!isActive()) {
                return;
            }
            const next = loadState();
            next.clicks += 1;
            persistState(next);
        };

        document.addEventListener('click', bumpClick, true);

        document.addEventListener(
            'keydown',
            (event) => {
                if (!isActive() || ignoredKeys.has(event.key)) {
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
                if (!isActive()) {
                    return;
                }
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
}

async function setMeterActive(page: Page, active: boolean): Promise<void> {
    await page.evaluate(
        ({ activeKey, activeValue, isActive }) => {
            window.__uxJourneyMeterActive = isActive;
            try {
                sessionStorage.setItem(activeKey, activeValue);
            } catch {
                // sessionStorage unavailable on this document
            }
        },
        {
            activeKey: METER_ACTIVE_KEY,
            activeValue: active ? '1' : '0',
            isActive: active,
        },
    );
}

async function clearMeterState(page: Page): Promise<void> {
    await page.evaluate(
        ({ storageKey }) => {
            const empty = {
                clicks: 0,
                keyPresses: 0,
                fieldEntries: 0,
                repeatedFieldTouches: 0,
                fieldTouches: {},
            };
            window.__uxJourney = empty;
            try {
                sessionStorage.setItem(storageKey, JSON.stringify(empty));
            } catch {
                // sessionStorage unavailable on this document
            }
        },
        { storageKey: METER_STORAGE_KEY },
    );
}

/**
 * Prepare metering on a page. Counting stays off until {@link activateUxJourneyMeter}.
 */
export async function startUxJourneyMeter(
    page: Page,
): Promise<UxJourneyMeterHandles> {
    const startedAt = Date.now();
    const inertiaVisits = { count: 0 };
    const networkRequests = { count: 0 };

    await installUxJourneyMeter(page);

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

    try {
        await setMeterActive(page, false);
        await clearMeterState(page);
    } catch {
        // Document not ready; init script will hydrate on first navigation.
    }

    return { startedAt, inertiaVisits, networkRequests };
}

/**
 * Reset DOM counters and begin counting user interactions (after fixture setup / login).
 */
export async function activateUxJourneyMeter(page: Page): Promise<void> {
    await clearMeterState(page);
    await setMeterActive(page, true);
}

export async function readDomUxCounters(page: Page): Promise<DomUxCounters> {
    return page.evaluate(
        ({ storageKey }) => {
            try {
                const raw = sessionStorage.getItem(storageKey);
                if (raw) {
                    const parsed = JSON.parse(raw) as DomUxCounters;
                    window.__uxJourney = {
                        ...parsed,
                        fieldTouches:
                            (
                                parsed as DomUxCounters & {
                                    fieldTouches?: Record<string, number>;
                                }
                            ).fieldTouches ?? {},
                    };

                    return {
                        clicks: parsed.clicks,
                        keyPresses: parsed.keyPresses,
                        fieldEntries: parsed.fieldEntries,
                        repeatedFieldTouches: parsed.repeatedFieldTouches,
                    };
                }
            } catch {
                // fall through
            }

            return {
                clicks: 0,
                keyPresses: 0,
                fieldEntries: 0,
                repeatedFieldTouches: 0,
            };
        },
        { storageKey: METER_STORAGE_KEY },
    );
}

/**
 * Deterministic harness self-check (5 clicks, 4 keys, 3 fields, 1 repeat touch).
 */
export async function assertUxJourneyMeterSelfTest(page: Page): Promise<void> {
    const meter = await startUxJourneyMeter(page);

    const baseUrl = process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8000';
    await page.goto(`${baseUrl}/login`, { waitUntil: 'domcontentloaded' });
    await page.evaluate(() => {
        document.body.innerHTML = `
          <button type="button" id="b1">1</button>
          <button type="button" id="b2">2</button>
          <button type="button" id="b3">3</button>
          <button type="button" id="b4">4</button>
          <button type="button" id="b5">5</button>
          <input id="field-a" name="field-a" />
          <input id="field-b" name="field-b" />
          <input id="field-c" name="field-c" />
        `;
    });

    await activateUxJourneyMeter(page);

    for (let index = 1; index <= 5; index += 1) {
        await page.locator(`#b${index}`).click();
    }

    await page.locator('#field-a').fill('a');
    await page.locator('#field-b').type('xy');
    await page.locator('#field-c').fill('two');
    await page.locator('#field-a').fill('repeat');

    const dom = await readDomUxCounters(page);

    expect(dom.clicks, 'click counter self-test').toBe(5);
    expect(dom.keyPresses, 'keyboard counter self-test').toBeGreaterThanOrEqual(
        2,
    );
    expect(dom.fieldEntries, 'field entry self-test').toBeGreaterThanOrEqual(3);
    expect(
        dom.repeatedFieldTouches,
        'repeated field touch self-test',
    ).toBeGreaterThanOrEqual(1);

    await setMeterActive(page, false);

    const measurement = await collectUxJourneyMetrics(
        page,
        'meter-self-test',
        'after',
        meter.startedAt,
        meter.inertiaVisits,
        meter.networkRequests,
    );

    expect(measurement.source).toBe('measured');
    expect(measurement.clicks, 'collected click counter').toBe(5);
    expect(
        measurement.keyboardInteractions,
        'collected keyboard counter',
    ).toBeGreaterThanOrEqual(2);
    expect(
        measurement.manualFieldEntries,
        'collected field entry counter',
    ).toBeGreaterThanOrEqual(3);
    expect(
        measurement.repeatedDataEntry,
        'collected repeated field touch counter',
    ).toBeGreaterThanOrEqual(1);
    expect(measurement.networkRequests).toBeGreaterThanOrEqual(1);
    expect(measurement.journeyDurationMs).toBeGreaterThanOrEqual(0);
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
    const dom = await readDomUxCounters(page);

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
            'DOM counters collected from sessionStorage after activateUxJourneyMeter.',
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

export function writeUxMeasurementRow(row: UxJourneyMeasurement): string {
    fs.mkdirSync(EVIDENCE_DIR, { recursive: true });
    const target = path.join(EVIDENCE_DIR, `after-${row.scenario}.json`);
    fs.writeFileSync(
        target,
        `${JSON.stringify({ capturedAt: new Date().toISOString(), row }, null, 2)}\n`,
    );

    return target;
}

export function loadMergedUxMeasurements(): UxJourneyMeasurement[] {
    if (!fs.existsSync(EVIDENCE_DIR)) {
        return [];
    }

    const rows: UxJourneyMeasurement[] = [];
    for (const entry of fs.readdirSync(EVIDENCE_DIR)) {
        if (!entry.startsWith('after-') || !entry.endsWith('.json')) {
            continue;
        }
        const raw = fs.readFileSync(path.join(EVIDENCE_DIR, entry), 'utf8');
        const parsed = JSON.parse(raw) as { row: UxJourneyMeasurement };
        rows.push(parsed.row);
    }

    rows.sort((left, right) => left.scenario.localeCompare(right.scenario));

    writeUxMeasurements('measurements-after.json', rows);

    return rows;
}
