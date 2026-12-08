import { Head } from '@inertiajs/react';
import {
    AuditDetailPanel,
    type AuditDetailEntry,
} from '@/components/audit/audit-detail-panel';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';

type Props = {
    entry: AuditDetailEntry;
    links: { index: string };
};

export default function OwnerAuditShow({ entry, links }: Props) {
    return (
        <>
            <Head title="Owner · Audit detail" />
            <OwnerPageHeader
                title="Audit detail"
                description="Structured previous / revised field changes for this audited action."
            >
                <AuditDetailPanel entry={entry} indexUrl={links.index} />
            </OwnerPageHeader>
        </>
    );
}
