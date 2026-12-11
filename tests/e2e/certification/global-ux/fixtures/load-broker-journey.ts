import fs from 'node:fs';
import path from 'node:path';

type BrokerJourneyFixture = {
    company_id?: string;
    branch_id?: string;
};

export function loadBrokerJourneyCompanyId(): string {
    const file = path.resolve(
        process.cwd(),
        'storage/app/e2e/broker-journey-auth.json',
    );
    if (!fs.existsSync(file)) {
        throw new Error(
            'Missing broker-journey-auth.json — run php artisan e2e:ensure-broker-journey.',
        );
    }
    const fixture = JSON.parse(
        fs.readFileSync(file, 'utf8'),
    ) as BrokerJourneyFixture;
    if (!fixture.company_id) {
        throw new Error('broker-journey-auth.json missing company_id.');
    }

    return fixture.company_id;
}
