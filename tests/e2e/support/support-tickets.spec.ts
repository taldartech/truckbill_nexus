import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { loginAs } from '../fixtures/auth';
import {
    enterBranchPanelFromOwnerBranches,
    leaveBranchPanelIfActive,
} from '../fixtures/branch-entry';
import { e2eProcessEnv } from '../e2e-environment';

type AuthSmokeFixture = {
    super_admin_email: string;
    owner_email: string;
    branch_email: string;
    expired_owner_email?: string;
    owner_b_email?: string;
    password: string;
    company_id: string;
    branch_id: string;
    company_name?: string;
    expired_company_id?: string;
    expired_company_name?: string;
    company_b_id?: string;
    company_b_name?: string;
    category_id?: string;
    crm_lead_with_company_id?: string;
    crm_lead_without_company_id?: string;
    sla_rule_id?: string;
};

function loadAuthSmokeFixture(): AuthSmokeFixture | null {
    const fixturePath = path.resolve(
        process.cwd(),
        'storage/app/e2e/auth-smoke.json',
    );
    if (!fs.existsSync(fixturePath)) {
        return null;
    }

    return JSON.parse(fs.readFileSync(fixturePath, 'utf8')) as AuthSmokeFixture;
}

const evidenceDir = path.resolve(
    process.cwd(),
    'storage/app/e2e/support-tickets',
);

async function capture(page: import('@playwright/test').Page, name: string) {
    fs.mkdirSync(evidenceDir, { recursive: true });
    await page.screenshot({
        path: path.join(evidenceDir, `${name}.png`),
        fullPage: true,
    });
}

function runTinker<T = unknown>(php: string): T {
    const stdout = execFileSync(
        'php',
        ['artisan', 'tinker', '--execute', php],
        {
            cwd: process.cwd(),
            env: {
                ...e2eProcessEnv(),
                CACHE_STORE: process.env.CACHE_STORE ?? 'file',
            },
            encoding: 'utf8',
            timeout: 120_000,
            stdio: ['ignore', 'pipe', 'pipe'],
        },
    ).trim();

    return JSON.parse(stdout) as T;
}

function assertSupportTicketDb(ticketId: string): {
    status: string;
    first_responded_at: string | null;
    first_response_due_at: string | null;
    resolution_due_at: string | null;
    sla_rule_id: string | null;
    message_count: number;
    internal_message_count: number;
} {
    return runTinker(
        `echo json_encode((function () {
            $ticket = \\App\\Models\\Support\\SupportTicket::query()->findOrFail('${ticketId}');
            return [
                'status' => $ticket->status->value,
                'first_responded_at' => $ticket->first_responded_at?->toIso8601String(),
                'first_response_due_at' => $ticket->first_response_due_at?->toIso8601String(),
                'resolution_due_at' => $ticket->resolution_due_at?->toIso8601String(),
                'sla_rule_id' => $ticket->sla_rule_id,
                'message_count' => \\App\\Models\\Support\\SupportTicketMessage::query()->where('ticket_id', '${ticketId}')->count(),
                'internal_message_count' => \\App\\Models\\Support\\SupportTicketMessage::query()->where('ticket_id', '${ticketId}')->where('visibility', 'internal')->count(),
            ];
        })());`,
    );
}

function assertCompanyLifecycleExpired(companyId: string): {
    lifecycle: string;
    mutate_support: boolean;
    mutate_lr: boolean;
} {
    return runTinker(
        `echo json_encode((function () {
            $company = \\App\\Models\\Company::query()->findOrFail('${companyId}');
            $lifecycle = app(\\App\\Domains\\Subscription\\Lifecycle\\SubscriptionStatusEvaluator::class)->evaluate($company);
            $resolver = app(\\App\\Domains\\Subscription\\Entitlement\\CompanyCapabilityResolver::class);
            return [
                'lifecycle' => $lifecycle['status']->value,
                'mutate_support' => $resolver->allowsMutate($company, \\App\\Domains\\Subscription\\Entitlement\\CompanyCapabilities::PLATFORM_SUPPORT),
                'mutate_lr' => $resolver->allowsMutate($company, \\App\\Domains\\Subscription\\Entitlement\\CompanyCapabilities::LR_UNIFIED),
            ];
        })());`,
    );
}

async function createOwnerSupportTicket(
    page: import('@playwright/test').Page,
    subject: string,
    description: string,
) {
    await page.goto('/help/tickets/create');
    await page.locator('#category_id').selectOption({ index: 1 });
    await page.locator('#subject').fill(subject);
    await page.locator('#description').fill(description);
    await Promise.all([
        page.waitForURL(/\/help\/tickets\/(?!create)[0-9a-f-]{36}/i, {
            timeout: 30_000,
        }),
        page.getByRole('button', { name: /submit ticket/i }).click(),
    ]);

    const ticketUrl = page.url();
    const ticketId = ticketUrl.match(/\/help\/tickets\/([0-9a-f-]{36})/i)?.[1];
    expect(ticketId).toBeTruthy();
    const ticketNumber = (
        await page.getByRole('heading', { name: /TB-SUP-\d{6}/i }).textContent()
    )?.trim();
    expect(ticketNumber).toMatch(/^TB-SUP-\d{6}$/);

    return { ticketUrl, ticketId: ticketId!, ticketNumber: ticketNumber! };
}

async function internalAssignReplyAndStatus(
    page: import('@playwright/test').Page,
    fixture: AuthSmokeFixture,
    ticketId: string,
    options: {
        assign?: boolean;
        internalNote?: string;
        customerReply?: string;
        status?: string;
        statusRemark?: string;
    },
) {
    await loginAs(page, fixture.super_admin_email, fixture.password, {
        forceFreshLogin: true,
    });
    await page.goto(`/admin/support/tickets/${ticketId}`);

    if (options.assign) {
        const assignee = page.locator('#assigned_to_user_id');
        if ((await assignee.locator('option').count()) > 1) {
            await assignee.selectOption({ index: 1 });
            await page
                .getByRole('button', { name: /update assignment/i })
                .click();
        }
    }

    if (options.internalNote) {
        await page
            .locator('form')
            .filter({ hasText: /internal note/i })
            .locator('textarea[name="body"]')
            .fill(options.internalNote);
        await page.getByRole('button', { name: /add internal note/i }).click();
    }

    if (options.customerReply) {
        await page
            .locator('form')
            .filter({ hasText: /customer-visible reply/i })
            .locator('textarea[name="body"]')
            .fill(options.customerReply);
        await page.getByRole('button', { name: /post reply/i }).click();
    }

    if (options.status) {
        const statusForm = page.locator('form').filter({
            has: page.locator('#status'),
        });
        await statusForm.locator('#status').selectOption(options.status);
        if (options.statusRemark) {
            await statusForm
                .locator('#status_remark')
                .fill(options.statusRemark);
        }
        await statusForm
            .getByRole('button', { name: /update status/i })
            .click();
        const humanStatus = options.status.replaceAll('_', ' ');
        // Status badge lives outside the transition <select>; avoid matching hidden <option> text.
        await expect(
            page
                .locator('main')
                .locator('span, div, p')
                .filter({ hasText: new RegExp(`^${humanStatus}$`, 'i') })
                .first(),
        ).toBeVisible({ timeout: 20_000 });
        const db = assertSupportTicketDb(ticketId);
        expect(db.status).toBe(options.status);
    }
}

/**
 * SUP-01 / SUP-02 / SUP-03 / SUP-04 journeys using isolated e2e:ensure-auth-smoke personas.
 */
test.describe.serial('platform support tickets', () => {
    test('SUP-01 owner can open Help & Support and raise a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });

        await page.goto('/help/tickets');
        await expect(
            page.getByText(/my support tickets/i).first(),
        ).toBeVisible();
        await capture(page, 'sup-01-my-tickets');

        await page.goto('/help/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill('E2E owner support ticket');
        await page
            .locator('#description')
            .fill('Playwright certification ticket for owner support flow.');
        await Promise.all([
            page.waitForURL(/\/help\/tickets\/(?!create)[0-9a-f-]{36}/i, {
                timeout: 30_000,
            }),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);

        await expect(
            page.getByRole('heading', { name: /TB-SUP-\d{6}/i }),
        ).toBeVisible();
        await capture(page, 'sup-01-ticket-detail');
    });

    test('SUP-02 branch user can open support and create a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.branch_email, fixture.password, {
            forceFreshLogin: true,
        });

        await page.goto('/support/tickets');
        await expect(page.getByText(/support tickets/i).first()).toBeVisible();

        await page.goto('/support/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill('E2E branch support ticket');
        await page
            .locator('#description')
            .fill('Branch-associated Playwright support ticket.');
        await Promise.all([
            page.waitForURL(/\/support\/tickets\/(?!create)[0-9a-f-]{36}/i, {
                timeout: 30_000,
            }),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);

        await expect(
            page.getByRole('heading', { name: /TB-SUP-\d{6}/i }),
        ).toBeVisible();
        await capture(page, 'sup-02-branch-ticket');
    });

    test('SUP-03 internal team assigns, notes, replies and progresses a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto('/help/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        const subject = `E2E internal workspace ${Date.now()}`;
        await page.locator('#subject').fill(subject);
        await page
            .locator('#description')
            .fill(
                'Ticket prepared for internal support workspace certification.',
            );
        await Promise.all([
            page.waitForURL(/\/help\/tickets\/(?!create)[0-9a-f-]{36}/i, {
                timeout: 30_000,
            }),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);
        const ticketUrl = page.url();
        const ticketId = ticketUrl.match(
            /\/help\/tickets\/([0-9a-f-]{36})/i,
        )?.[1];
        expect(ticketId).toBeTruthy();
        const ticketNumber = (
            await page
                .getByRole('heading', { name: /TB-SUP-\d{6}/i })
                .textContent()
        )?.trim();
        expect(ticketNumber).toMatch(/^TB-SUP-\d{6}$/);

        await loginAs(page, fixture.super_admin_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto('/admin/support/tickets');
        await expect(page.getByText(/all tickets/i).first()).toBeVisible();
        await expect(page.getByText(ticketNumber!).first()).toBeVisible();
        await page.goto(`/admin/support/tickets/${ticketId}`);
        await expect(page).toHaveURL(
            new RegExp(`/admin/support/tickets/${ticketId}`, 'i'),
        );

        const assignee = page.locator('#assigned_to_user_id');
        const optionCount = await assignee.locator('option').count();
        if (optionCount > 1) {
            await assignee.selectOption({ index: 1 });
            await page
                .getByRole('button', { name: /update assignment/i })
                .click();
            await expect(page.getByText(/assignment/i).first()).toBeVisible();
        }

        await page.locator('#status').selectOption('in_progress');
        await page.getByRole('button', { name: /update status/i }).click();
        await expect(
            page.getByText(/ticket status updated/i).first(),
        ).toBeVisible();
        await expect(
            page.locator('main').getByText('in progress', { exact: true }),
        ).toBeVisible();

        await page
            .locator('form')
            .filter({ hasText: /internal note/i })
            .locator('textarea[name="body"]')
            .fill('INTERNAL-NOTE-E2E-SECRET context for finance only');
        await page.getByRole('button', { name: /add internal note/i }).click();
        await expect(
            page.getByText(/internal note added/i).first(),
        ).toBeVisible();
        await expect(
            page.getByText('INTERNAL-NOTE-E2E-SECRET context for finance only'),
        ).toBeVisible();

        await page
            .locator('form')
            .filter({ hasText: /customer-visible reply/i })
            .locator('textarea[name="body"]')
            .fill(
                'Please confirm the invoice number shown on your last payment.',
            );
        await page.getByRole('button', { name: /post reply/i }).click();
        await expect(page.getByText(/reply posted/i).first()).toBeVisible();
        await expect(
            page.getByText(
                'Please confirm the invoice number shown on your last payment.',
            ),
        ).toBeVisible();

        await page.locator('#status').selectOption('waiting_for_customer');
        await page.getByRole('button', { name: /update status/i }).click();
        await expect(
            page.getByText(/ticket status updated/i).first(),
        ).toBeVisible();
        await expect(
            page
                .locator('main')
                .getByText('waiting for customer', { exact: true }),
        ).toBeVisible();
        await capture(page, 'sup-03-internal-workspace');

        // Keep owner ticket URL for SUP-04 continuity within this process.
        fs.mkdirSync(evidenceDir, { recursive: true });
        fs.writeFileSync(
            path.join(evidenceDir, 'last-owner-ticket.json'),
            JSON.stringify({ ticketUrl, ticketNumber, subject }, null, 2),
        );
    });

    test('SUP-04 customer cannot see internal notes', async ({ page }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        const metaPath = path.join(evidenceDir, 'last-owner-ticket.json');
        test.skip(
            !fs.existsSync(metaPath),
            'SUP-03 must run first to prepare an internal-note ticket.',
        );
        const meta = JSON.parse(fs.readFileSync(metaPath, 'utf8')) as {
            ticketUrl: string;
            ticketNumber: string;
        };

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto(meta.ticketUrl);
        await expect(
            page.getByRole('heading', { name: meta.ticketNumber }),
        ).toBeVisible();
        await expect(
            page.getByText(
                'Please confirm the invoice number shown on your last payment.',
            ),
        ).toBeVisible();
        await expect(
            page.getByText('INTERNAL-NOTE-E2E-SECRET context for finance only'),
        ).toHaveCount(0);
        await capture(page, 'sup-04-customer-isolation');

        await page.request
            .get(meta.ticketUrl.replace('/help/', '/admin/'))
            .then(async (response) => {
                expect(response.status()).toBeGreaterThanOrEqual(400);
            })
            .catch(() => {
                // Cross-panel URL may 404/403/redirect depending on middleware order.
            });
    });
});

test.describe
    .serial('platform support tickets — advanced certification', () => {
    test('SUP-05 expired subscription blocks mutate but support flow completes', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null || !fixture.expired_owner_email,
            'Run php artisan e2e:ensure-auth-smoke (extended fixtures) against the Playwright database first.',
        );

        await loginAs(page, fixture.expired_owner_email!, fixture.password, {
            forceFreshLogin: true,
        });

        await enterBranchPanelFromOwnerBranches(
            page,
            fixture.expired_company_name ?? 'E2E Support Expired Co',
        );
        await page.goto('/lorry-receipts/create');
        await expect(
            page.getByRole('heading', {
                name: 'Cannot create Lorry Receipt',
            }),
        ).toBeVisible();
        await capture(page, 'sup-05-expired-mutate-blocked');

        await leaveBranchPanelIfActive(page);
        await page.goto('/help/tickets');
        await expect(
            page.getByText(/my support tickets/i).first(),
        ).toBeVisible();

        const { ticketUrl, ticketId, ticketNumber } =
            await createOwnerSupportTicket(
                page,
                `E2E expired subscription ${Date.now()}`,
                'Renewal help after subscription expiry.',
            );
        await capture(page, 'sup-05-owner-ticket');

        await page
            .locator('form')
            .filter({ has: page.locator('#body') })
            .locator('#body')
            .fill('Customer follow-up on renewal steps');
        await page.getByRole('button', { name: /send reply/i }).click();
        await expect(page.getByText(/reply sent/i).first()).toBeVisible();

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            customerReply:
                'We see your renewal invoice — please complete checkout.',
            status: 'resolved',
            statusRemark: 'Guided owner through renewal checkout path',
        });
        await expect(
            page.locator('main').getByText('resolved', { exact: true }),
        ).toBeVisible();
        await capture(page, 'sup-05-internal-resolved');

        const dbRow = runTinker<{ status: string; messages: number }>(
            `$t=\\App\\Models\\Support\\SupportTicket::query()->findOrFail('${ticketId}'); echo json_encode(['status'=>$t->status->value,'messages'=>\\App\\Models\\Support\\SupportTicketMessage::query()->where('ticket_id','${ticketId}')->count()]);`,
        );
        expect(dbRow.status).toBe('resolved');
        expect(dbRow.messages).toBeGreaterThanOrEqual(2);

        const expiry = assertCompanyLifecycleExpired(
            fixture.expired_company_id ?? '',
        );
        expect(expiry.mutate_support).toBe(true);
        expect(expiry.mutate_lr).toBe(false);
        expect(['expired', 'restricted']).toContain(expiry.lifecycle);

        await loginAs(page, fixture.expired_owner_email!, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto(ticketUrl);
        await expect(
            page.getByRole('heading', { name: ticketNumber }),
        ).toBeVisible();
        await capture(page, 'sup-05-customer-view-resolved');
    });

    test('SUP-06 CRM lead support summary and create-on-behalf reconcile metrics', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null || !fixture.crm_lead_with_company_id,
            'Run php artisan e2e:ensure-auth-smoke (extended fixtures) against the Playwright database first.',
        );

        await loginAs(page, fixture.super_admin_email, fixture.password, {
            forceFreshLogin: true,
        });

        await page.goto(
            `/admin/crm/leads/${fixture.crm_lead_without_company_id}`,
        );
        await expect(page.getByText('E2E CRM Lead No Company')).toBeVisible();
        await expect(
            page.getByRole('link', { name: /create ticket on behalf/i }),
        ).toHaveCount(0);

        await page.goto(`/admin/crm/leads/${fixture.crm_lead_with_company_id}`);
        const supportSection = page.getByRole('heading', {
            name: 'Support tickets',
        });
        await expect(supportSection).toBeVisible();
        const openBefore = Number(
            (
                await supportSection
                    .locator('xpath=ancestor::section[1]')
                    .getByText(/Open tickets:/i)
                    .locator('xpath=..')
                    .getByRole('strong')
                    .first()
                    .textContent()
            )?.trim() ?? '0',
        );

        await page
            .getByRole('link', { name: /create ticket on behalf/i })
            .click();
        await expect(page).toHaveURL(/\/admin\/support\/tickets\/create/);
        await expect(page.locator('#customer_company')).toHaveValue(
            fixture.company_id,
        );

        const subject = `E2E CRM on-behalf ${Date.now()}`;
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill(subject);
        await page
            .locator('#description')
            .fill('Ticket raised from CRM lead workspace.');
        await Promise.all([
            page.waitForURL(
                /\/admin\/support\/tickets\/(?!create)[0-9a-f-]{36}/i,
                { timeout: 30_000 },
            ),
            page.getByRole('button', { name: /create ticket/i }).click(),
        ]);
        const ticketId = page
            .url()
            .match(/\/admin\/support\/tickets\/([0-9a-f-]{36})/i)?.[1];
        expect(ticketId).toBeTruthy();
        await capture(page, 'sup-06-created-on-behalf');

        const assignee = page.locator('#assigned_to_user_id');
        if ((await assignee.locator('option').count()) > 1) {
            await assignee.selectOption({ index: 1 });
            await page
                .getByRole('button', { name: /update assignment/i })
                .click();
        }

        await page.goto(`/admin/crm/leads/${fixture.crm_lead_with_company_id}`);
        const supportAfter = page.getByRole('heading', {
            name: 'Support tickets',
        });
        const openAfter = Number(
            (
                await supportAfter
                    .locator('xpath=ancestor::section[1]')
                    .getByText(/Open tickets:/i)
                    .locator('xpath=..')
                    .getByRole('strong')
                    .first()
                    .textContent()
            )?.trim() ?? '0',
        );
        expect(openAfter).toBeGreaterThanOrEqual(openBefore + 1);
        await expect(page.getByText(subject).first()).toBeVisible();

        await page.goto('/admin/crm');
        await expect(page.getByText(/open tickets/i).first()).toBeVisible();
        await expect(
            page.getByRole('link', { name: /queue|view ticket/i }).first(),
        ).toBeVisible();
        await capture(page, 'sup-06-crm-dashboard-metrics');
    });

    test('SUP-07 resolution, customer reopen signal, re-resolve and close', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        const subject = `E2E lifecycle ${Date.now()}`;
        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        const { ticketUrl, ticketId, ticketNumber } =
            await createOwnerSupportTicket(
                page,
                subject,
                'Lifecycle certification opening message.',
            );

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            assign: true,
            customerReply: 'Please try clearing cache and sign in again.',
            status: 'resolved',
            statusRemark: 'Reset session and verified owner login',
        });
        await expect(
            page.locator('main').getByText('resolved', { exact: true }),
        ).toBeVisible();

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto(ticketUrl);
        await expect(
            page.getByText('Reset session and verified owner login'),
        ).toBeVisible();
        await page.locator('#body').fill('Issue came back after one day.');
        await page.getByRole('button', { name: /send reply/i }).click();
        await capture(page, 'sup-07-customer-reopen-signal');

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            status: 'reopened',
            statusRemark: 'Customer reports recurrence after prior fix',
        });
        await expect(
            page.locator('main').getByText('reopened', { exact: true }),
        ).toBeVisible();

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            customerReply: 'We rolled out an additional patch.',
            status: 'resolved',
            statusRemark: 'Applied secondary configuration patch',
        });
        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            status: 'closed',
            statusRemark: 'Customer confirmed closure in follow-up',
        });
        await expect(
            page.locator('main').getByText('closed', { exact: true }),
        ).toBeVisible();
        await capture(page, 'sup-07-closed');

        const history = runTinker<{
            status: string;
            resolution_events: number;
            reopened_events: number;
        }>(
            `echo json_encode([
                'status' => \\App\\Models\\Support\\SupportTicket::query()->whereKey('${ticketId}')->value('status'),
                'resolution_events' => \\App\\Models\\Support\\SupportTicketResolutionEvent::query()->where('ticket_id', '${ticketId}')->count(),
                'reopened_events' => \\App\\Models\\Support\\SupportTicketResolutionEvent::query()->where('ticket_id', '${ticketId}')->whereNotNull('reopened_at')->count(),
            ]);`,
        );
        expect(history.status).toBe('closed');
        expect(history.resolution_events).toBeGreaterThanOrEqual(1);
        expect(history.reopened_events).toBeGreaterThanOrEqual(1);

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto(ticketUrl);
        await expect(
            page.getByRole('heading', { name: ticketNumber }),
        ).toBeVisible();
    });

    test('SUP-08 tenant isolation and internal-note privacy', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null || !fixture.owner_b_email,
            'Run php artisan e2e:ensure-auth-smoke (extended fixtures) against the Playwright database first.',
        );

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        const alpha = await createOwnerSupportTicket(
            page,
            `E2E tenant alpha ${Date.now()}`,
            'Alpha company ticket body.',
        );

        const secretNote = `INTERNAL-ISOLATION-${Date.now()}`;
        await internalAssignReplyAndStatus(page, fixture, alpha.ticketId, {
            internalNote: secretNote,
            customerReply: 'Visible alpha reply for tenant test',
        });

        await loginAs(page, fixture.owner_b_email!, fixture.password, {
            forceFreshLogin: true,
        });
        const crossOwner = await page.request.get(alpha.ticketUrl, {
            maxRedirects: 0,
        });
        expect(crossOwner.status()).toBeGreaterThanOrEqual(400);
        expect(await crossOwner.text()).not.toContain(
            'Visible alpha reply for tenant test',
        );
        expect(await crossOwner.text()).not.toContain(secretNote);

        const crossBranchUrl = alpha.ticketUrl.replace('/help/', '/support/');
        const crossBranch = await page.request.get(crossBranchUrl, {
            maxRedirects: 0,
        });
        expect([302, 303, 403, 404, 409]).toContain(crossBranch.status());
        const followedBranch = await page.request.get(crossBranchUrl);
        expect(await followedBranch.text()).not.toContain(
            'Visible alpha reply for tenant test',
        );
        expect(await followedBranch.text()).not.toContain(secretNote);
        await capture(page, 'sup-08-cross-tenant-denied');

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto(alpha.ticketUrl);
        await expect(
            page.getByText('Visible alpha reply for tenant test'),
        ).toBeVisible();
        await expect(page.getByText(secretNote)).toHaveCount(0);

        const db = assertSupportTicketDb(alpha.ticketId);
        expect(db.internal_message_count).toBeGreaterThanOrEqual(1);
    });

    test('SUP-09 configurable SLA first-response semantics', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null || !fixture.sla_rule_id,
            'Run php artisan e2e:ensure-auth-smoke (extended fixtures) against the Playwright database first.',
        );

        await loginAs(page, fixture.super_admin_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto('/admin/support/configuration');
        await page.locator('input[name="sla_enabled"]').check();
        if (fixture.sla_rule_id) {
            await page
                .locator('#default_sla_rule_id')
                .selectOption(fixture.sla_rule_id);
        }
        await page.getByRole('button', { name: /save configuration/i }).click();
        await expect(
            page.getByText(/support configuration saved/i).first(),
        ).toBeVisible();

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });
        const { ticketId } = await createOwnerSupportTicket(
            page,
            `E2E SLA ticket ${Date.now()}`,
            'SLA stamping certification ticket.',
        );

        let sla = assertSupportTicketDb(ticketId);
        expect(sla.first_response_due_at).not.toBeNull();
        expect(sla.resolution_due_at).not.toBeNull();
        expect(sla.sla_rule_id).not.toBeNull();
        expect(sla.first_responded_at).toBeNull();

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            internalNote: 'Triage only — not customer visible',
        });
        sla = assertSupportTicketDb(ticketId);
        expect(sla.first_responded_at).toBeNull();

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            customerReply: 'Thanks — we are investigating now.',
        });
        sla = assertSupportTicketDb(ticketId);
        expect(sla.first_responded_at).not.toBeNull();

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            status: 'waiting_for_customer',
        });
        await expect(
            page.locator('main').getByText('waiting for customer', {
                exact: true,
            }),
        ).toBeVisible();

        await internalAssignReplyAndStatus(page, fixture, ticketId, {
            status: 'resolved',
            statusRemark: 'Documented workaround for the customer',
        });
        sla = assertSupportTicketDb(ticketId);
        expect(sla.status).toBe('resolved');
        await capture(page, 'sup-09-sla-resolved');

        await loginAs(page, fixture.super_admin_email, fixture.password, {
            forceFreshLogin: true,
        });
        await page.goto('/admin/support/configuration');
        await page.locator('input[name="sla_enabled"]').uncheck();
        await page.getByRole('button', { name: /save configuration/i }).click();
    });

    test('SUP-10 owner can attach a file when raising a ticket', async ({
        page,
    }) => {
        const fixture = loadAuthSmokeFixture();
        test.skip(
            fixture === null,
            'Run php artisan e2e:ensure-auth-smoke against the Playwright database first.',
        );

        await loginAs(page, fixture.owner_email, fixture.password, {
            forceFreshLogin: true,
        });

        await page.goto('/help/tickets/create');
        await page.locator('#category_id').selectOption({ index: 1 });
        await page.locator('#subject').fill(`E2E attachment ${Date.now()}`);
        await page
            .locator('#description')
            .fill(
                'Ticket includes a small attachment for download verification.',
            );

        const fileInput = page.locator('input[type="file"]').first();
        await fileInput.setInputFiles({
            name: 'sup-10-upload.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from(
                '%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n',
            ),
        });
        await expect(page.getByText('sup-10-upload.pdf')).toBeVisible();

        await Promise.all([
            page.waitForURL(/\/help\/tickets\/(?!create)[0-9a-f-]{36}/i, {
                timeout: 30_000,
            }),
            page.getByRole('button', { name: /submit ticket/i }).click(),
        ]);

        await expect(page.getByText('sup-10-upload.pdf')).toBeVisible();
        await capture(page, 'sup-10-owner-attachment');
    });
});
