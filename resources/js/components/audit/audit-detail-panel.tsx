import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { Button } from '@/components/ui/button';
import { formatDisplayDateSmart } from '@/lib/dates';
import { useMemo } from 'react';

export type AuditDetailEntry = {
    uuid: string;
    action: string;
    module: string | null;
    submodule: string | null;
    record_number: string | null;
    subject_label?: string;
    subject_type: string;
    subject_id: string;
    summary?: string;
    remark: string | null;
    cancellation_reason?: string | null;
    cancellation_at?: string | null;
    actor_label?: string | null;
    actor_type?: string;
    actor_role_snapshot?: string | null;
    created_at: string | null;
    company: { id: string | null; name: string };
    branch?: { id: string | null; name: string };
    correlation_id?: string | null;
    is_internal?: boolean;
    diff: {
        rows: Array<{
            field: string;
            previous: unknown;
            revised: unknown;
            kind: string;
        }>;
        changed_field_count: number;
    };
};

type DiffRow = AuditDetailEntry['diff']['rows'][number];

type Props = {
    entry: AuditDetailEntry;
    indexUrl: string;
    titlePrefix?: string;
};

function displayValue(value: unknown): string {
    if (value === null || value === undefined) {
        return '—';
    }
    if (typeof value === 'string' || typeof value === 'number') {
        return String(value);
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    return JSON.stringify(value);
}

export function AuditDetailPanel({
    entry,
    indexUrl,
    titlePrefix = 'Audit entry',
}: Props) {
    const columns = useMemo<DataTableColumn<DiffRow>[]>(
        () => [
            {
                id: 'field',
                header: 'Field',
                priority: 0,
                cell: (row) => row.field,
            },
            {
                id: 'previous',
                header: 'Previous',
                priority: 1,
                className: 'max-w-xs break-words text-muted-foreground',
                cell: (row) => displayValue(row.previous),
            },
            {
                id: 'revised',
                header: 'Revised',
                priority: 1,
                className: 'max-w-xs break-words',
                cell: (row) => displayValue(row.revised),
            },
            {
                id: 'kind',
                header: 'Change',
                priority: 2,
                cell: (row) => row.kind,
            },
        ],
        [],
    );

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-xl font-semibold tracking-tight">
                        {titlePrefix}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {entry.summary ??
                            `${entry.subject_label ?? entry.subject_type} · ${entry.action}`}
                    </p>
                </div>
                <Button asChild variant="outline" className="gap-2">
                    <Link href={indexUrl}>
                        <ArrowLeft className="size-4" aria-hidden />
                        Back to list
                    </Link>
                </Button>
            </div>

            <dl className="grid gap-3 rounded-xl border border-border bg-card p-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <dt className="text-xs text-muted-foreground">When</dt>
                    <dd>{formatDisplayDateSmart(entry.created_at)}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Company</dt>
                    <dd>{entry.company.name}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Branch</dt>
                    <dd>{entry.branch?.name ?? '—'}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Module</dt>
                    <dd className="capitalize">
                        {(entry.module ?? '—').replaceAll('_', ' ')}
                        {entry.submodule
                            ? ` / ${entry.submodule.replaceAll('_', ' ')}`
                            : ''}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Record</dt>
                    <dd>
                        {entry.record_number ?? entry.subject_id}
                        <div className="text-xs text-muted-foreground">
                            {entry.subject_type}
                        </div>
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Action</dt>
                    <dd>{entry.action}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Actor</dt>
                    <dd>
                        {entry.actor_label ?? '—'}
                        <div className="text-xs text-muted-foreground">
                            {[entry.actor_type, entry.actor_role_snapshot]
                                .filter(Boolean)
                                .join(' · ')}
                        </div>
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Reason</dt>
                    <dd>{entry.remark ?? '—'}</dd>
                </div>
                {entry.cancellation_reason ? (
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Cancellation
                        </dt>
                        <dd>
                            {entry.cancellation_reason}
                            {entry.cancellation_at
                                ? ` · ${formatDisplayDateSmart(entry.cancellation_at)}`
                                : ''}
                        </dd>
                    </div>
                ) : null}
                {entry.correlation_id ? (
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Correlation
                        </dt>
                        <dd className="font-mono text-xs">
                            {entry.correlation_id}
                        </dd>
                    </div>
                ) : null}
            </dl>

            <div className="space-y-2">
                <h2 className="text-sm font-medium">
                    Field changes ({entry.diff.changed_field_count})
                </h2>
                <ResponsiveDataTable
                    caption="Field diffs"
                    columns={columns}
                    rows={entry.diff.rows}
                    rowKey={(row) => `${row.field}-${row.kind}`}
                    emptyTitle="No field changes"
                    emptyDescription="This audit entry has no structured field differences."
                />
            </div>
        </div>
    );
}
