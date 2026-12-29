import { expect, type Page } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { loadBrokerJourneyAuth } from './broker-journey-auth';

function sessionCachePath(email: string): string {
    const hash = crypto
        .createHash('sha1')
        .update(email.toLowerCase())
        .digest('hex')
        .slice(0, 12);
    return path.resolve(process.cwd(), `storage/app/e2e/session-${hash}.json`);
}

export async function loginAs(
    page: Page,
    email: string,
    password: string,
    options?: { forceFreshLogin?: boolean },
): Promise<void> {
    const cacheFile = sessionCachePath(email);

    if (!options?.forceFreshLogin && fs.existsSync(cacheFile)) {
        try {
            const cached = JSON.parse(fs.readFileSync(cacheFile, 'utf8')) as {
                cookies: Parameters<
                    ReturnType<Page['context']>['addCookies']
                >[0];
                savedAt: number;
            };
            if (
                Array.isArray(cached.cookies) &&
                cached.cookies.length > 0 &&
                Date.now() - cached.savedAt < 25 * 60 * 1000
            ) {
                await page.context().addCookies(cached.cookies);
                const res = await page.goto('/dashboard', {
                    waitUntil: 'networkidle',
                });
                const html = res ? await res.text().catch(() => '') : '';
                const expectedSnippet = `"email":${JSON.stringify(email.toLowerCase())}`;
                const cachedSession = await page
                    .evaluate((expectedEmail: string) => {
                        const raw =
                            document.querySelector('script[data-page]')
                                ?.textContent ??
                            document
                                .getElementById('app')
                                ?.getAttribute('data-page');
                        if (!raw) {
                            return {
                                matchedEmail: false,
                                activeBranchId: null as string | null,
                            };
                        }
                        try {
                            const parsed = JSON.parse(raw) as {
                                props?: {
                                    auth?: { user?: { email?: string } };
                                    workspace?: {
                                        active_branch_id?: string | null;
                                    };
                                };
                            };
                            return {
                                matchedEmail:
                                    parsed.props?.auth?.user?.email?.toLowerCase() ===
                                    expectedEmail.toLowerCase(),
                                activeBranchId:
                                    parsed.props?.workspace?.active_branch_id ??
                                    null,
                            };
                        } catch {
                            return {
                                matchedEmail: false,
                                activeBranchId: null as string | null,
                            };
                        }
                    }, email)
                    .catch(() => ({
                        matchedEmail: false,
                        activeBranchId: null as string | null,
                    }));

                // Cached cookies reuse the Laravel session. A previous journey
                // may have entered a branch, which blocks Owner /branches.
                if (
                    !/\/login(?:\?|$)/.test(page.url()) &&
                    (cachedSession.matchedEmail ||
                        html.toLowerCase().includes(expectedSnippet)) &&
                    (cachedSession.activeBranchId === null ||
                        cachedSession.activeBranchId === '')
                ) {
                    return;
                }
                try {
                    fs.unlinkSync(cacheFile);
                } catch {
                    // Best-effort cleanup of stale session cache.
                }
                await page.context().clearCookies();
            }
        } catch {
            // Fall through to interactive login when cached cookies are invalid.
        }
    }

    if (options?.forceFreshLogin) {
        await page.context().clearCookies();
        try {
            fs.unlinkSync(cacheFile);
        } catch {
            // Cache may not exist yet for this persona.
        }
    }

    for (let attempt = 0; attempt < 3; attempt++) {
        await page.goto('/login', { waitUntil: 'networkidle' });
        const emailField = page.locator('#email');
        await expect(emailField).toBeVisible({ timeout: 30_000 });
        await emailField.fill(email);
        await page.locator('#password').fill(password);

        const [response] = await Promise.all([
            page.waitForResponse(
                (res) =>
                    res.url().includes('/login') &&
                    res.request().method() === 'POST',
            ),
            page.getByRole('button', { name: /log in|sign in/i }).click(),
        ]);

        if (response.status() === 429 && attempt < 2) {
            const retryAfter = Number(
                response.headers()['retry-after'] ?? '62',
            );
            await page.waitForTimeout(
                Math.min(Math.max(retryAfter, 5), 65) * 1000 + 500,
            );
            continue;
        }

        await expect(page).not.toHaveURL(/\/login$/, { timeout: 15_000 });

        try {
            fs.mkdirSync(path.dirname(cacheFile), { recursive: true });
            const cookies = await page.context().cookies();
            fs.writeFileSync(
                cacheFile,
                JSON.stringify({ cookies, savedAt: Date.now() }),
                'utf8',
            );
        } catch {
            // Best-effort E2E cookie reuse.
        }
        return;
    }
}

export function demoCredentials(): { email: string; password: string } {
    try {
        const fixture = loadBrokerJourneyAuth();

        return {
            email: fixture.email,
            password: fixture.password,
        };
    } catch {
        const password =
            process.env.E2E_USER_PASSWORD ??
            process.env.LOCAL_DEMO_PASSWORD ??
            '';

        if (password === '') {
            throw new Error(
                'Run php artisan e2e:ensure-broker-journey or set LOCAL_DEMO_PASSWORD for Broker Playwright journeys.',
            );
        }

        return {
            email: process.env.E2E_USER_EMAIL ?? 'owner.alpha@demo.test',
            password,
        };
    }
}
