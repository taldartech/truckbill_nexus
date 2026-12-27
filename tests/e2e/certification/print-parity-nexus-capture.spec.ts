import { expect, test, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { e2eArtisanEnv } from '../e2e-environment';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { leaveBranchPanelIfActive } from '../fixtures/branch-entry';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';
import { selectOptionAt } from '../fixtures/partload-workflow';

/**
 * Captures ALL applicable Nexus print surfaces for certification evidence (22 formats/variants).
 * Resolves demo record IDs via artisan, exercises real browser print previews & PDF exports,
 * verifies template variant/override resolution, and asserts finalized invoices have no sample banners.
 */
const EVIDENCE_ROOT = path.resolve(
    process.cwd(),
    'docs/implementation/evidence/print-parity',
);

type DemoIds = {
    company_id?: string | null;
    branch_id?: string | null;
    lr?: string | null;
    hire?: string | null;
    hire_with_memo?: string | null;
    voucher?: string | null;
    invoice?: string | null;
    broker_payment_id?: string | null;
    broker_payment_invoice_id?: string | null;
    of_lr?: string | null;
    of_trip?: string | null;
    of_invoice?: string | null;
    pl_lr?: string | null;
    challan?: string | null;
    main_challan?: string | null;
    delivery?: string | null;
    pl_invoice?: string | null;
    acct_voucher?: string | null;
    sub_invoice?: string | null;
};

type CaptureSpec = {
    id: string;
    module: 'broker' | 'ownfleet' | 'partload' | 'accounting' | 'subscription';
    label: string;
    documentType?: string;
    templateKey?: string;
    branchOverride?: boolean;
    assertFinalizedInvoice?: boolean;
    assertBranchOverride?: boolean;
    url?: (ids: DemoIds) => string | null;
    customVisit?: (page: Page, ids: DemoIds) => Promise<void>;
};

function resolveDemoIds(): DemoIds {
    const raw = execSync(
        `php artisan tinker --execute '${[
            '$c=App\\Models\\Company::query()->where("name","like","%Alpha%")->first();',
            '$lr=App\\Models\\LorryReceipt::query()->where("company_id",$c?->id)->whereNull("deleted_at")->where("workflow_context","broker")->latest()->first();',
            '$bp=App\\Models\\BrokerInvoicePayment::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->first();',
            'echo json_encode([',
            '"company_id"=>$c?->id,',
            '"branch_id"=>$lr?->branch_id,',
            '"lr"=>$lr?->id,',
            '"hire"=>App\\Models\\LorryHire::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"hire_with_memo"=>App\\Models\\LorryHire::query()->where("company_id",$c?->id)->whereNull("deleted_at")->whereHas("delivery",fn($q)=>$q->whereNotNull("memo_number"))->latest()->value("id"),',
            '"voucher"=>App\\Models\\TransporterVoucher::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"invoice"=>App\\Models\\BrokerInvoice::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"broker_payment_id"=>$bp?->id,',
            '"broker_payment_invoice_id"=>$bp?->broker_invoice_id,',
            '"of_lr"=>App\\Models\\LorryReceipt::query()->where("company_id",$c?->id)->whereNull("deleted_at")->where("workflow_context","own_fleet")->latest()->value("id"),',
            '"of_trip"=>App\\Models\\Trip::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"of_invoice"=>App\\Models\\BrokerInvoice::query()->where("company_id",$c?->id)->whereNull("deleted_at")->whereHas("lines.lorryReceipt",fn($q)=>$q->where("workflow_context","own_fleet"))->latest()->value("id"),',
            '"pl_lr"=>App\\Models\\LorryReceipt::query()->where("company_id",$c?->id)->whereNull("deleted_at")->where("workflow_context","partload")->latest()->value("id"),',
            '"challan"=>App\\Models\\PartloadChallan::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"main_challan"=>App\\Models\\PartloadMainChallan::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"delivery"=>App\\Models\\PartloadDeliveryReceipt::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"pl_invoice"=>App\\Models\\BrokerInvoice::query()->where("company_id",$c?->id)->whereNull("deleted_at")->whereHas("lines.lorryReceipt",fn($q)=>$q->where("workflow_context","partload"))->latest()->value("id"),',
            '"acct_voucher"=>App\\Models\\AccountingVoucher::query()->where("company_id",$c?->id)->whereNull("deleted_at")->latest()->value("id"),',
            '"sub_invoice"=>App\\Models\\SubscriptionInvoice::query()->where("company_id",$c?->id)->whereIn("status",["approved","issued"])->latest()->value("id"),',
            ']);',
        ].join('')}'`,
        {
            cwd: process.cwd(),
            encoding: 'utf8',
            timeout: 60_000,
            env: e2eArtisanEnv(),
        },
    );

    const match = raw.match(/\{[\s\S]*\}/);
    if (!match) {
        return {};
    }

    return JSON.parse(match[0]) as DemoIds;
}

function setPrintTemplate(
    documentType: string,
    templateKey: string,
    branchId: string | null = null,
): void {
    const branchExpr = branchId
        ? `App\\Models\\Branch::query()->find("${branchId}")`
        : 'null';
    const php = [
        '$c=App\\Models\\Company::query()->where("name","like","%Alpha%")->first();',
        '$owner=App\\Models\\User::query()->find($c->owner_user_id);',
        `app(App\\Domains\\Print\\PrintTemplateConfigurationService::class)->save($owner,$c,${branchExpr},"${documentType}","${templateKey}");`,
        'echo "ok";',
    ].join('');

    execSync(`php artisan tinker --execute '${php}'`, {
        cwd: process.cwd(),
        encoding: 'utf8',
        timeout: 60_000,
        env: e2eArtisanEnv(),
    });
}

function resetBranchPrintTemplate(
    documentType: string,
    branchId: string,
): void {
    const php = [
        '$c=App\\Models\\Company::query()->where("name","like","%Alpha%")->first();',
        '$owner=App\\Models\\User::query()->find($c->owner_user_id);',
        `$b=App\\Models\\Branch::query()->find("${branchId}");`,
        `app(App\\Domains\\Print\\PrintTemplateConfigurationService::class)->reset($owner,$c,$b,"${documentType}");`,
        'echo "ok";',
    ].join('');

    execSync(`php artisan tinker --execute '${php}'`, {
        cwd: process.cwd(),
        encoding: 'utf8',
        timeout: 60_000,
        env: e2eArtisanEnv(),
    });
}

const CAPTURES: CaptureSpec[] = [
    {
        id: '01-bilty-standard',
        module: 'broker',
        label: 'Bilty / LR classic',
        documentType: 'bilty',
        templateKey: 'standard',
        url: ({ lr }) => (lr ? `/lorry-receipts/${lr}/print` : null),
    },
    {
        id: '02-bilty-modern-a',
        module: 'broker',
        label: 'Bilty / LR Modern A',
        documentType: 'bilty',
        templateKey: 'legacy_modern_a',
        url: ({ lr }) => (lr ? `/lorry-receipts/${lr}/print` : null),
    },
    {
        id: '03-bilty-modern-c',
        module: 'broker',
        label: 'Bilty / LR Modern C',
        documentType: 'bilty',
        templateKey: 'legacy_modern_c',
        url: ({ lr }) => (lr ? `/lorry-receipts/${lr}/print` : null),
    },
    {
        id: '04-voucher',
        module: 'broker',
        label: 'Freight challan / voucher',
        documentType: 'voucher_payment',
        templateKey: 'standard',
        url: ({ voucher }) =>
            voucher ? `/broker/vouchers/${voucher}/print` : null,
    },
    {
        id: '05-lorry-hire-detailed',
        module: 'broker',
        label: 'Freight challan Form B / hire detailed',
        documentType: 'lorry_hire',
        templateKey: 'detailed',
        url: ({ hire }) => (hire ? `/broker/lorry-hires/${hire}/print` : null),
    },
    {
        id: '06-invoice-standard',
        module: 'broker',
        label: 'Customer invoice PDF default',
        documentType: 'customer_invoice',
        templateKey: 'standard',
        assertFinalizedInvoice: true,
        url: ({ invoice }) =>
            invoice ? `/broker/invoices/${invoice}/print` : null,
    },
    {
        id: '07-invoice-modern',
        module: 'broker',
        label: 'Customer invoice PDF modern',
        documentType: 'customer_invoice',
        templateKey: 'legacy_modern',
        assertFinalizedInvoice: true,
        url: ({ invoice }) =>
            invoice ? `/broker/invoices/${invoice}/print` : null,
    },
    {
        id: '08-invoice-compact',
        module: 'broker',
        label: 'Customer invoice PDF compact',
        documentType: 'customer_invoice',
        templateKey: 'legacy_compact',
        assertFinalizedInvoice: true,
        url: ({ invoice }) =>
            invoice ? `/broker/invoices/${invoice}/print` : null,
    },
    {
        id: '09-memo',
        module: 'broker',
        label: 'Memo / hire memo PDF',
        documentType: 'memo_pod',
        templateKey: 'standard',
        url: ({ hire_with_memo, hire }) =>
            hire_with_memo || hire
                ? `/broker/lorry-hires/${hire_with_memo || hire}/memo-print`
                : null,
    },
    {
        id: '10-partload-bilty',
        module: 'partload',
        label: 'Partload bilty',
        documentType: 'bilty',
        templateKey: 'partload',
        url: ({ pl_lr }) => (pl_lr ? `/partload/bilties/${pl_lr}/print` : null),
    },
    {
        id: '11-partload-challan',
        module: 'partload',
        label: 'Partload challan',
        documentType: 'challan',
        templateKey: 'standard',
        url: ({ challan }) =>
            challan ? `/partload/challans/${challan}/print` : null,
    },
    {
        id: '12-partload-main-challan',
        module: 'partload',
        label: 'Partload main challan',
        documentType: 'main_challan',
        templateKey: 'standard',
        url: ({ main_challan }) =>
            main_challan
                ? `/partload/main-challans/${main_challan}/print`
                : null,
    },
    {
        id: '13-partload-delivery-receipt',
        module: 'partload',
        label: 'Partload delivery receipt',
        documentType: 'delivery_receipt',
        templateKey: 'standard',
        url: ({ delivery }) =>
            delivery ? `/partload/delivery-receipts/${delivery}/print` : null,
    },
    {
        id: '14-partload-invoice',
        module: 'partload',
        label: 'Partload customer invoice',
        documentType: 'customer_invoice',
        templateKey: 'partload',
        assertFinalizedInvoice: true,
        url: ({ pl_invoice }) =>
            pl_invoice ? `/broker/invoices/${pl_invoice}/print` : null,
    },
    {
        id: '15-partload-loading-report',
        module: 'partload',
        label: 'Partload loading report (actual POST print view)',
        documentType: 'loading_report',
        templateKey: 'standard',
        customVisit: async (page) => {
            await page.goto('/partload/loading-reports/create', {
                waitUntil: 'domcontentloaded',
                timeout: 30_000,
            });
            await expect(
                page.getByText('Generate Loading Report').first(),
            ).toBeVisible({ timeout: 20_000 });
            await selectOptionAt(page, '#from_station_id', 0);
            await selectOptionAt(page, '#to_station_id', 1).catch(async () => {
                await selectOptionAt(page, '#to_station_id', 0);
            });
            await selectOptionAt(page, '#vehicle_id', 0);
            await selectOptionAt(page, '#driver_control', 0);
            await selectOptionAt(page, '#add_for_station_id', 0);
            await page
                .getByRole('button', { name: 'Print', exact: true })
                .click();
            await page
                .getByRole('button', { name: 'Print Loading Report' })
                .click();
            await page.waitForURL(/\/partload\/loading-reports\/print/, {
                timeout: 30_000,
            });
            await page.waitForTimeout(400);
        },
    },
    {
        id: '16-ownfleet-bilty',
        module: 'ownfleet',
        label: 'OwnFleet Bilty / LR',
        documentType: 'bilty',
        templateKey: 'standard',
        url: ({ of_lr }) => (of_lr ? `/lorry-receipts/${of_lr}/print` : null),
    },
    {
        id: '17-ownfleet-invoice',
        module: 'ownfleet',
        label: 'OwnFleet Trip Tax Invoice',
        documentType: 'trip_invoice',
        templateKey: 'standard',
        assertFinalizedInvoice: true,
        url: ({ of_invoice }) =>
            of_invoice ? `/broker/invoices/${of_invoice}/print` : null,
    },
    {
        id: '18-ownfleet-driver-settlement',
        module: 'ownfleet',
        label: 'OwnFleet Driver Settlement',
        documentType: 'driver_settlement',
        templateKey: 'detailed',
        url: ({ of_trip }) =>
            of_trip ? `/trips/${of_trip}/driver-settlement/print` : null,
    },
    {
        id: '19-payment-receipt',
        module: 'broker',
        label: 'Customer Payment Receipt',
        documentType: 'payment_receipt',
        templateKey: 'standard',
        url: ({ broker_payment_invoice_id, broker_payment_id }) =>
            broker_payment_invoice_id && broker_payment_id
                ? `/broker/invoices/${broker_payment_invoice_id}/payments/${broker_payment_id}/print`
                : null,
    },
    {
        id: '20-accounting-voucher',
        module: 'accounting',
        label: 'Accounting Voucher Print',
        documentType: 'accounting_voucher',
        templateKey: 'standard',
        url: ({ acct_voucher }) =>
            acct_voucher ? `/accounting/vouchers/${acct_voucher}` : null,
    },
    {
        id: '21-subscription-invoice',
        module: 'subscription',
        label: 'Approved Subscription Tax Invoice',
        assertFinalizedInvoice: true,
        url: ({ company_id, sub_invoice }) =>
            company_id && sub_invoice
                ? `/companies/${company_id}/subscription/invoices/${sub_invoice}/download`
                : null,
    },
    {
        id: '22-branch-override-bilty',
        module: 'broker',
        label: 'Bilty with Branch Override',
        documentType: 'bilty',
        templateKey: 'legacy_modern_c',
        branchOverride: true,
        assertBranchOverride: true,
        url: ({ lr }) => (lr ? `/lorry-receipts/${lr}/print` : null),
    },
];

function ensureDir(dir: string): void {
    fs.mkdirSync(dir, { recursive: true });
}

function resetManifest(): void {
    ensureDir(EVIDENCE_ROOT);
    fs.writeFileSync(
        path.join(EVIDENCE_ROOT, 'CAPTURE_MANIFEST.md'),
        '# Print parity capture manifest\n\n| Id | Module | Label | Screenshot | PDF | Captured at |\n| --- | --- | --- | --- | --- | --- |\n',
    );
}

test.describe('Print parity — Full Nexus Operational & Subscription Capture', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('capture all applicable Nexus print previews and PDFs without sample wording on finalized invoices', async ({
        page,
    }) => {
        test.setTimeout(600_000);
        resetManifest();
        const ids = resolveDemoIds();
        expect(ids.lr, 'demo FTL LR required').toBeTruthy();

        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        const results: Array<{ id: string; ok: boolean; reason?: string }> = [];

        try {
            for (const capture of CAPTURES) {
                const outDir = path.join(EVIDENCE_ROOT, capture.module);
                ensureDir(outDir);
                const printUrl = capture.url ? capture.url(ids) : 'custom';

                try {
                    if (!printUrl) {
                        results.push({
                            id: capture.id,
                            ok: false,
                            reason: 'missing demo record id',
                        });
                        continue;
                    }

                    if (capture.documentType && capture.templateKey) {
                        setPrintTemplate(
                            capture.documentType,
                            capture.templateKey,
                            capture.branchOverride
                                ? (ids.branch_id ?? null)
                                : null,
                        );
                    }

                    if (capture.customVisit) {
                        await enterDemoAlphaBranch(page);
                        await capture.customVisit(page, ids);
                    } else {
                        if (printUrl.startsWith('/companies/')) {
                            await leaveBranchPanelIfActive(page);
                        } else {
                            await enterDemoAlphaBranch(page);
                        }
                        const response = await page.goto(printUrl, {
                            waitUntil: 'domcontentloaded',
                            timeout: 30_000,
                        });
                        await page.reload({ waitUntil: 'domcontentloaded' });
                        await page.waitForTimeout(400);

                        if (!response || response.status() >= 400) {
                            results.push({
                                id: capture.id,
                                ok: false,
                                reason: `HTTP ${response?.status() ?? 'none'} for ${printUrl}`,
                            });
                            continue;
                        }
                    }

                    if (capture.assertFinalizedInvoice) {
                        const bodyText = await page.locator('body').innerText();
                        expect(bodyText).not.toMatch(
                            /\bSAMPLE\b|NON-PRODUCTION|Demo-only|Print sample|not a legally operative tax invoice/i,
                        );
                    }

                    if (capture.assertBranchOverride) {
                        const resAttr = await page
                            .locator('[data-print-resolution]')
                            .first()
                            .getAttribute('data-print-resolution');
                        expect(resAttr).toBe('branch_override');
                    }

                    const shot = path.join(
                        outDir,
                        `${capture.id}-nexus-preview.png`,
                    );
                    const pdf = path.join(outDir, `${capture.id}-nexus.pdf`);
                    await page.screenshot({ path: shot, fullPage: true });
                    await page.pdf({
                        path: pdf,
                        format: 'A4',
                        printBackground: true,
                    });

                    const buf = fs.readFileSync(pdf);
                    const ok =
                        fs.existsSync(shot) &&
                        buf.byteLength > 1000 &&
                        buf.subarray(0, 4).toString('utf8') === '%PDF';

                    results.push({
                        id: capture.id,
                        ok,
                        reason: ok
                            ? undefined
                            : `empty/invalid output for ${printUrl}`,
                    });

                    if (ok) {
                        fs.appendFileSync(
                            path.join(EVIDENCE_ROOT, 'CAPTURE_MANIFEST.md'),
                            `| ${capture.id} | ${capture.module} | ${capture.label} | \`${shot.replace(`${process.cwd()}/`, '')}\` | \`${pdf.replace(`${process.cwd()}/`, '')}\` | ${new Date().toISOString()} |\n`,
                        );
                    }
                } catch (error) {
                    results.push({
                        id: capture.id,
                        ok: false,
                        reason:
                            error instanceof Error
                                ? error.message
                                : String(error),
                    });
                }
            }
        } finally {
            if (ids.branch_id) {
                resetBranchPrintTemplate('bilty', ids.branch_id);
            }
            setPrintTemplate('bilty', 'standard');
            setPrintTemplate('customer_invoice', 'standard');
        }

        fs.writeFileSync(
            path.join(EVIDENCE_ROOT, 'CAPTURE_SUMMARY.json'),
            JSON.stringify(results, null, 2),
        );

        const okCount = results.filter((r) => r.ok).length;
        const failed = results.filter((r) => !r.ok);
        expect(
            okCount,
            `Captured ${okCount}/${CAPTURES.length}. Failures: ${JSON.stringify(failed)}`,
        ).toBe(CAPTURES.length);
    });
});
