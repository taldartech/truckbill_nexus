import { Head } from '@inertiajs/react';
import {
    AuditDetailPanel,
    type AuditDetailEntry,
} from '@/components/audit/audit-detail-panel';
import { PageShell } from '@/components/page-shell';

type Props = {
    entry: AuditDetailEntry;
    links: { index: string };
};

export default function AdminAuditShow({ entry, links }: Props) {
    return (
        <>
            <Head title="Admin · Audit detail" />
            <PageShell
                title="Audit detail"
                description="Structured previous / revised field changes for this platform audit entry."
                backHref={links.index}
                backLabel="Back to list"
            >
                <AuditDetailPanel
                    entry={entry}
                    titlePrefix="Platform audit entry"
                />
            </PageShell>
        </>
    );
}
