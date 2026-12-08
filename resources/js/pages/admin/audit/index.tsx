import { Head } from '@inertiajs/react';
import { AuditWorkspace } from '@/components/audit/audit-workspace';
import { PageShell } from '@/components/page-shell';

type Props = {
    filters: Record<string, string>;
    filterOptions: {
        modules: string[];
        submodules: string[];
        subject_types: { value: string; label: string }[];
        actions: string[];
        actor_types: string[];
        scopes?: string[];
        companies: { id: string; name: string }[];
        branches: { id: string; name: string; company_id?: string }[];
        owners?: { id: string; name: string; email?: string }[];
    };
    entries: {
        data: Array<{
            id: number;
            uuid: string;
            action: string;
            module: string | null;
            submodule: string | null;
            record_number: string | null;
            subject_type: string;
            subject_label?: string;
            summary?: string;
            changed_fields?: string[];
            changed_field_count?: number;
            remark: string | null;
            actor_label?: string | null;
            actor_type?: string;
            created_at: string | null;
            company: { id: string | null; name: string };
            branch?: { id: string | null; name: string };
            detail_url?: string | null;
        }>;
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    links: { index: string; export: string };
    canExport: boolean;
};

export default function AdminAuditIndex({
    filters,
    filterOptions,
    entries,
    links,
    canExport,
}: Props) {
    return (
        <>
            <Head title="Admin · Platform Audit" />
            <PageShell
                title="Platform Audit"
                description="Internal audit workspace across platform and company activity. Secrets remain redacted at write and export."
            >
                <AuditWorkspace
                    filters={filters}
                    filterOptions={filterOptions}
                    entries={entries}
                    links={links}
                    canExport={canExport}
                    showInternalFilters
                />
            </PageShell>
        </>
    );
}
