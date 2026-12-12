import { type Page } from '@playwright/test';
import { loginAs } from '../../../fixtures/auth';
import { loginAndEnterBrokerBranch } from '../../../fixtures/broker-workflow';
import { DEMO_OWNER_EMAIL } from '../../../fixtures/demo-workspace';
import {
    companyContextUrl,
    postWorkspaceContext,
} from '../../../fixtures/owner-global-panel';
import {
    CertificationPersona,
    type CertificationPersonaId,
} from './certification-personas';
import { loadBrokerJourneyCompanyId } from './load-broker-journey';

const SUPER_ADMIN = 'sa.demo.lifecycle@demo.test';

function demoPassword(): string {
    return (
        process.env.LOCAL_DEMO_PASSWORD ?? process.env.E2E_USER_PASSWORD ?? ''
    );
}

export async function enterCertificationPersona(
    page: Page,
    persona: CertificationPersonaId,
): Promise<void> {
    const password = demoPassword();
    if (password === '') {
        throw new Error(
            'Set LOCAL_DEMO_PASSWORD for certification persona login.',
        );
    }

    switch (persona) {
        case CertificationPersona.BrokerBranch:
            await loginAndEnterBrokerBranch(page);
            return;
        case CertificationPersona.Owner: {
            await loginAs(page, DEMO_OWNER_EMAIL, password);
            const companyId = loadBrokerJourneyCompanyId();
            await postWorkspaceContext(
                page,
                companyContextUrl(companyId),
                '/management',
            );
            await page.goto('/management');
            return;
        }
        case CertificationPersona.SuperAdmin:
            await loginAs(page, SUPER_ADMIN, password);
            return;
        case CertificationPersona.Public:
            return;
        default: {
            const unsupported: string = String(persona);
            throw new Error(
                `Unsupported certification persona: ${unsupported}`,
            );
        }
    }
}
