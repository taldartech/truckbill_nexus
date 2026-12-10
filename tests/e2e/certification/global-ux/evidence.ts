import fs from 'node:fs';
import path from 'node:path';
import type { Page } from '@playwright/test';

export const GLOBAL_UX_EVIDENCE_ROOT = path.resolve(
    process.cwd(),
    'storage/app/e2e/global-ux-certification',
);

export function evidenceDirectory(
    module: string,
    screen: string,
    viewportName: string,
): string {
    return path.join(GLOBAL_UX_EVIDENCE_ROOT, module, screen, viewportName);
}

export async function captureLayoutEvidence(
    page: Page,
    module: string,
    screen: string,
    viewportName: string,
    options?: { fullPage?: boolean; label?: string },
): Promise<string> {
    const dir = evidenceDirectory(module, screen, viewportName);
    fs.mkdirSync(dir, { recursive: true });
    const suffix = options?.label ? `-${options.label}` : '';
    const filePath = path.join(dir, `layout${suffix}.png`);
    await page.screenshot({
        path: filePath,
        fullPage: options?.fullPage ?? true,
        timeout: 15_000,
    });

    return filePath;
}
