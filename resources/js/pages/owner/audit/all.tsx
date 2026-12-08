import { Head, Link } from '@inertiajs/react';
import { AuditWorkspace } from '@/components/audit/audit-workspace';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';

type Props = {
    filters: Record<string, string>;
    filterOptions: {
        modules: string[];
        submodules: string[];
        subject_types: { value: string; label: string }[];
        actions: string[];
        actor_types: string[];
        companies: { id: string; name: string }[];
        branches: { id: string; name: string; company_id?: string }[];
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
            company_audit_url?: string | null;
        }>;
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    links: { index: string; export: string; companies: string };
    canExport: boolean;
};

export default function OwnerAuditAll({
    filters,
    filterOptions,
    entries,
    links,
    canExport,
}: Props) {
    return (
        <>
            <Head title="Owner · Audit" />
            <OwnerPageHeader
                title="Audit"
                description="Audited actions across your owned companies. Filter, inspect field changes, and export matching history."
                actions={
                    <Button asChild variant="outline">
                        <Link href={links.companies}>Companies</Link>
                    </Button>
                }
            >
                <AuditWorkspace
                    filters={filters}
                    filterOptions={filterOptions}
                    entries={entries}
                    links={{ index: links.index, export: links.export }}
                    canExport={canExport}
                />
            </OwnerPageHeader>
        </>
    );
}
