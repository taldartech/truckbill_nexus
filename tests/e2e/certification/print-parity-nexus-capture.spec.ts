import { expect, test } from '@playwright/test';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { demoCredentials, loginAs } from '../fixtures/auth';
import { enterDemoAlphaBranch } from '../fixtures/demo-workspace';

/**
 * Captures Nexus print surfaces for certification evidence (15 applicable formats).
 * Resolves demo record IDs via artisan, then hits print URLs directly.
 */
const EVIDENCE_ROOT = path.resolve(
    process.cwd(),
    'docs/implementation/evidence/print-parity',
);

type DemoIds = {
    lr?: string | null;
    hire?: string | null;
    voucher?: string | null;
    invoice?: string | null;
    pl_lr?: string | null;
    challan?: string | null;
    main_challan?: string | null;
    delivery?: string | null;
    pl_invoice?: string | null;
};

type CaptureSpec = {
    id: string;
    module: 'broker' | 'ownfleet' | 'partload';
    label: string;
    documentType?: string;
    templateKey?: string;
    url: (ids: DemoIds) => string | null;
};

function resolveDemoIds(): DemoIds {
    const raw = execSync(
        `php artisan tinker --execute '${[
            '$c=App\\Models\\Company::query()->where("name","like","%Alpha%")->value("id");',
            'echo json_encode([',
            '"lr"=>App\\Models\\LorryReceipt::query()->where("company_id",$c)->whereNull("deleted_at")->where("workflow_context","!=","partload")->latest()->value("id"),',
            '"hire"=>App\\Models\\LorryHire::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            '"voucher"=>App\\Models\\TransporterVoucher::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            '"invoice"=>App\\Models\\BrokerInvoice::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            '"pl_lr"=>App\\Models\\LorryReceipt::query()->where("company_id",$c)->where("workflow_context","partload")->whereNull("deleted_at")->latest()->value("id"),',
            '"challan"=>App\\Models\\PartloadChallan::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            '"main_challan"=>App\\Models\\PartloadMainChallan::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            '"delivery"=>App\\Models\\PartloadDeliveryReceipt::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            '"pl_invoice"=>App\\Models\\PartloadInvoice::query()->where("company_id",$c)->whereNull("deleted_at")->latest()->value("id"),',
            ']);',
        ].join('')}'`,
        {
            cwd: process.cwd(),
            encoding: 'utf8',
            timeout: 60_000,
        },
    );

    const match = raw.match(/\{[\s\S]*\}/);
    if (!match) {
        return {};
    }

    return JSON.parse(match[0]) as DemoIds;
}

function setCompanyPrintTemplate(
    documentType: string,
    templateKey: string,
): void {
    const php = [
        '$c=App\\Models\\Company::query()->where("name","like","%Alpha%")->first();',
        '$owner=App\\Models\\User::query()->find($c->owner_user_id);',
        `app(App\\Domains\\Print\\PrintTemplateConfigurationService::class)->save($owner,$c,null,"${documentType}","${templateKey}");`,
        'echo "ok";',
    ].join('');

    execSync(`php artisan tinker --execute '${php}'`, {
        cwd: process.cwd(),
        encoding: 'utf8',
        timeout: 60_000,
    });
}

const CAPTURES: CaptureSpec[] = [
    {
        id: '01-bilty-standard',
        module: 'broker',
        label: 'Bilty / LR classic',
        documentType: 'bilty',
        templateKey: 'standard',
        url: ({ lr }) => (lr ? `/branch/lorry-receipts/${lr}/print` : null),
    },
    {
        id: '02-bilty-modern-a',
        module: 'broker',
        label: 'Bilty / LR Modern A',
        documentType: 'bilty',
        templateKey: 'legacy_modern_a',
        url: ({ lr }) => (lr ? `/branch/lorry-receipts/${lr}/print` : null),
    },
    {
        id: '03-bilty-modern-c',
        module: 'broker',
        label: 'Bilty / LR Modern C',
        documentType: 'bilty',
        templateKey: 'legacy_modern_c',
        url: ({ lr }) => (lr ? `/branch/lorry-receipts/${lr}/print` : null),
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
        url: ({ invoice }) =>
            invoice ? `/broker/invoices/${invoice}/print` : null,
    },
    {
        id: '07-invoice-modern',
        module: 'broker',
        label: 'Customer invoice PDF modern',
        documentType: 'customer_invoice',
        templateKey: 'legacy_modern',
        url: ({ invoice }) =>
            invoice ? `/broker/invoices/${invoice}/print` : null,
    },
    {
        id: '08-invoice-compact',
        module: 'broker',
        label: 'Customer invoice PDF compact',
        documentType: 'customer_invoice',
        templateKey: 'legacy_compact',
        url: ({ invoice }) =>
            invoice ? `/broker/invoices/${invoice}/print` : null,
    },
    {
        id: '09-memo',
        module: 'broker',
        label: 'Memo / hire memo PDF',
        documentType: 'memo_pod',
        templateKey: 'standard',
        url: ({ hire }) =>
            hire ? `/broker/lorry-hires/${hire}/memo-print` : null,
    },
    {
        id: '10-partload-bilty',
        module: 'partload',
        label: 'Partload bilty',
        documentType: 'bilty',
        templateKey: 'partload',
        url: ({ pl_lr }) =>
            pl_lr ? `/partload/bilties/${pl_lr}/print` : null,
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
        url: ({ pl_invoice }) =>
            pl_invoice ? `/partload/invoices/${pl_invoice}/print` : null,
    },
    {
        id: '15-partload-loading-report',
        module: 'partload',
        label: 'Partload loading report',
        url: () => '/partload/loading-reports/create',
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

test.describe('Print parity — Nexus capture (15 formats)', () => {
    test.beforeEach(() => {
        test.skip(
            process.env.E2E_REQUIRE_DEMO !== '1',
            'Set E2E_REQUIRE_DEMO=1 after LocalDemoWorkspaceSeeder.',
        );
    });

    test('capture all applicable Nexus print previews and PDFs', async ({
        page,
    }) => {
        test.setTimeout(600_000);
        resetManifest();
        const ids = resolveDemoIds();
        expect(ids.lr, 'demo FTL LR required').toBeTruthy();

        const { email, password } = demoCredentials();
        await loginAs(page, email, password);
        await enterDemoAlphaBranch(page);

        const results: Array<{ id: string; ok: boolean; reason?: string }> =
            [];

        for (const capture of CAPTURES) {
            const outDir = path.join(EVIDENCE_ROOT, capture.module);
            ensureDir(outDir);
            const printUrl = capture.url(ids);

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
                    setCompanyPrintTemplate(
                        capture.documentType,
                        capture.templateKey,
                    );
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

                const ok =
                    fs.existsSync(shot) &&
                    fs.existsSync(pdf) &&
                    fs.statSync(pdf).size > 1000;

                results.push({
                    id: capture.id,
                    ok,
                    reason: ok ? undefined : `empty output for ${printUrl}`,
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

        fs.writeFileSync(
            path.join(EVIDENCE_ROOT, 'CAPTURE_SUMMARY.json'),
            JSON.stringify(results, null, 2),
        );

        const okCount = results.filter((r) => r.ok).length;
        const failed = results.filter((r) => !r.ok);
        expect(
            okCount,
            `Captured ${okCount}/15. Failures: ${JSON.stringify(failed)}`,
        ).toBeGreaterThanOrEqual(12);
    });
});
