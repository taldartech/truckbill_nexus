import { router } from '@inertiajs/react';
import { Download, Eye, FilterX, Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDateSmart } from '@/lib/dates';

export type AuditListEntry = {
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
    is_internal?: boolean;
    detail_url?: string | null;
    company_audit_url?: string | null;
};

export type AuditFilterState = Record<string, string>;

type FilterOption = { value: string; label: string };

type Props = {
    filters: AuditFilterState;
    filterOptions: {
        modules: string[];
        submodules: string[];
        subject_types: FilterOption[];
        actions: string[];
        actor_types: string[];
        scopes?: string[];
        companies: { id: string; name: string }[];
        branches: { id: string; name: string; company_id?: string }[];
        owners?: { id: string; name: string; email?: string }[];
    };
    entries: {
        data: AuditListEntry[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    links: { index: string; export: string };
    canExport: boolean;
    showInternalFilters?: boolean;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function compactQuery(filters: AuditFilterState): Record<string, string> {
    const query: Record<string, string> = {};
    for (const [key, value] of Object.entries(filters)) {
        const trimmed = value.trim();
        if (trimmed !== '') {
            query[key] = trimmed;
        }
    }
    return query;
}

export function AuditWorkspace({
    filters,
    filterOptions,
    entries,
    links,
    canExport,
    showInternalFilters = false,
}: Props) {
    const [form, setForm] = useState<AuditFilterState>({ ...filters });

    const setField = (key: string, value: string) => {
        setForm((current) => ({ ...current, [key]: value }));
    };

    const applyFilters = (event: React.FormEvent) => {
        event.preventDefault();
        router.get(links.index, compactQuery(form), {
            preserveState: true,
            replace: true,
        });
    };

    const resetFilters = () => {
        const blank = Object.fromEntries(
            Object.keys(filters).map((key) => [key, '']),
        ) as AuditFilterState;
        setForm(blank);
        router.get(links.index, {}, { preserveState: true, replace: true });
    };

    const exportHref = (format: 'csv' | 'excel') => {
        const params = new URLSearchParams(compactQuery(form));
        params.set('format', format);
        return `${links.export}?${params.toString()}`;
    };

    const columns = useMemo<DataTableColumn<AuditListEntry>[]>(
        () => [
            {
                id: 'when',
                header: 'When',
                priority: 0,
                className: 'whitespace-nowrap text-xs text-muted-foreground',
                cell: (row) => formatDisplayDateSmart(row.created_at),
            },
            {
                id: 'company',
                header: 'Company',
                priority: 2,
                cell: (row) => (
                    <div>
                        <div>{row.company.name}</div>
                        {row.branch?.name && row.branch.name !== '—' ? (
                            <div className="text-xs text-muted-foreground">
                                {row.branch.name}
                            </div>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'module',
                header: 'Module',
                priority: 2,
                cell: (row) => (
                    <div>
                        <div className="capitalize">
                            {(row.module ?? '—').replaceAll('_', ' ')}
                        </div>
                        {row.submodule ? (
                            <div className="text-xs text-muted-foreground capitalize">
                                {row.submodule.replaceAll('_', ' ')}
                            </div>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'record',
                header: 'Record',
                priority: 1,
                cell: (row) => (
                    <div>
                        <div className="font-medium">
                            {row.subject_label ?? row.subject_type}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            {row.record_number ?? row.summary ?? '—'}
                        </div>
                    </div>
                ),
            },
            {
                id: 'action',
                header: 'Action',
                priority: 1,
                cell: (row) => row.action,
            },
            {
                id: 'actor',
                header: 'Actor',
                priority: 3,
                cell: (row) => (
                    <div>
                        <div>{row.actor_label ?? '—'}</div>
                        <div className="text-xs text-muted-foreground">
                            {row.actor_type ?? ''}
                        </div>
                    </div>
                ),
            },
            {
                id: 'changes',
                header: 'Changes',
                priority: 3,
                cell: (row) => row.changed_field_count ?? 0,
            },
            {
                id: 'reason',
                header: 'Reason',
                priority: 3,
                className: 'max-w-[14rem] truncate text-muted-foreground',
                cell: (row) => row.remark ?? '—',
            },
        ],
        [],
    );

    return (
        <div className="space-y-4">
            <form
                onSubmit={applyFilters}
                className="grid gap-3 rounded-xl border border-border bg-card p-4 md:grid-cols-3 xl:grid-cols-4"
            >
                <div className="space-y-2">
                    <Label htmlFor="date_from">From</Label>
                    <Input
                        id="date_from"
                        type="date"
                        value={form.date_from ?? ''}
                        onChange={(event) =>
                            setField('date_from', event.target.value)
                        }
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="date_to">To</Label>
                    <Input
                        id="date_to"
                        type="date"
                        value={form.date_to ?? ''}
                        onChange={(event) =>
                            setField('date_to', event.target.value)
                        }
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="company">Company</Label>
                    <select
                        id="company"
                        className={selectClass}
                        value={form.company ?? ''}
                        onChange={(event) =>
                            setField('company', event.target.value)
                        }
                    >
                        <option value="">All companies</option>
                        {filterOptions.companies.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="branch">Branch</Label>
                    <select
                        id="branch"
                        className={selectClass}
                        value={form.branch ?? ''}
                        onChange={(event) =>
                            setField('branch', event.target.value)
                        }
                    >
                        <option value="">All branches</option>
                        {filterOptions.branches.map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.name}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="module">Module</Label>
                    <select
                        id="module"
                        className={selectClass}
                        value={form.module ?? ''}
                        onChange={(event) =>
                            setField('module', event.target.value)
                        }
                    >
                        <option value="">All modules</option>
                        {filterOptions.modules.map((module) => (
                            <option key={module} value={module}>
                                {module.replaceAll('_', ' ')}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="submodule">Submodule</Label>
                    <select
                        id="submodule"
                        className={selectClass}
                        value={form.submodule ?? ''}
                        onChange={(event) =>
                            setField('submodule', event.target.value)
                        }
                    >
                        <option value="">All submodules</option>
                        {filterOptions.submodules.map((submodule) => (
                            <option key={submodule} value={submodule}>
                                {submodule.replaceAll('_', ' ')}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="subject_type">Record type</Label>
                    <select
                        id="subject_type"
                        className={selectClass}
                        value={form.subject_type ?? ''}
                        onChange={(event) =>
                            setField('subject_type', event.target.value)
                        }
                    >
                        <option value="">All types</option>
                        {filterOptions.subject_types.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="action">Action</Label>
                    <select
                        id="action"
                        className={selectClass}
                        value={form.action ?? ''}
                        onChange={(event) =>
                            setField('action', event.target.value)
                        }
                    >
                        <option value="">All actions</option>
                        {filterOptions.actions.map((action) => (
                            <option key={action} value={action}>
                                {action}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="actor">Actor</Label>
                    <Input
                        id="actor"
                        value={form.actor ?? ''}
                        onChange={(event) =>
                            setField('actor', event.target.value)
                        }
                        placeholder="Name or id"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="actor_type">Actor type</Label>
                    <select
                        id="actor_type"
                        className={selectClass}
                        value={form.actor_type ?? ''}
                        onChange={(event) =>
                            setField('actor_type', event.target.value)
                        }
                    >
                        <option value="">All actor types</option>
                        {filterOptions.actor_types.map((type) => (
                            <option key={type} value={type}>
                                {type}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="space-y-2">
                    <Label htmlFor="record_number">Record number</Label>
                    <Input
                        id="record_number"
                        value={form.record_number ?? ''}
                        onChange={(event) =>
                            setField('record_number', event.target.value)
                        }
                        placeholder="LR / voucher / invoice"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="changed_field">Changed field</Label>
                    <Input
                        id="changed_field"
                        value={form.changed_field ?? ''}
                        onChange={(event) =>
                            setField('changed_field', event.target.value)
                        }
                        placeholder="e.g. freight_total"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="remark">Remark / reason</Label>
                    <Input
                        id="remark"
                        value={form.remark ?? ''}
                        onChange={(event) =>
                            setField('remark', event.target.value)
                        }
                        placeholder="Search remarks"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="q">Search</Label>
                    <Input
                        id="q"
                        value={form.q ?? ''}
                        onChange={(event) => setField('q', event.target.value)}
                        placeholder="Action, remark, record…"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="lr_number">Exact LR number</Label>
                    <Input
                        id="lr_number"
                        value={form.lr_number ?? ''}
                        onChange={(event) =>
                            setField('lr_number', event.target.value)
                        }
                        placeholder="e.g. 369"
                    />
                </div>

                {showInternalFilters ? (
                    <>
                        <div className="space-y-2">
                            <Label htmlFor="owner">Owner</Label>
                            <select
                                id="owner"
                                className={selectClass}
                                value={form.owner ?? ''}
                                onChange={(event) =>
                                    setField('owner', event.target.value)
                                }
                            >
                                <option value="">All owners</option>
                                {(filterOptions.owners ?? []).map((owner) => (
                                    <option key={owner.id} value={owner.id}>
                                        {owner.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="is_internal">Internal flag</Label>
                            <select
                                id="is_internal"
                                className={selectClass}
                                value={form.is_internal ?? ''}
                                onChange={(event) =>
                                    setField('is_internal', event.target.value)
                                }
                            >
                                <option value="">Any</option>
                                <option value="1">Internal only</option>
                                <option value="0">Company only</option>
                            </select>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="scope">Scope</Label>
                            <select
                                id="scope"
                                className={selectClass}
                                value={form.scope ?? ''}
                                onChange={(event) =>
                                    setField('scope', event.target.value)
                                }
                            >
                                <option value="">All scopes</option>
                                {(filterOptions.scopes ?? []).map((scope) => (
                                    <option key={scope} value={scope}>
                                        {scope}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="correlation_id">
                                Correlation ID
                            </Label>
                            <Input
                                id="correlation_id"
                                value={form.correlation_id ?? ''}
                                onChange={(event) =>
                                    setField(
                                        'correlation_id',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                    </>
                ) : null}

                <div className="flex flex-wrap items-end gap-2 md:col-span-3 xl:col-span-4">
                    <Button type="submit" variant="secondary" className="gap-2">
                        <Search className="size-4" aria-hidden />
                        Apply filters
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        className="gap-2"
                        onClick={resetFilters}
                    >
                        <FilterX className="size-4" aria-hidden />
                        Reset filters
                    </Button>
                    {canExport ? (
                        <>
                            <Button asChild variant="outline" className="gap-2">
                                <a href={exportHref('csv')}>
                                    <Download className="size-4" aria-hidden />
                                    Export CSV
                                </a>
                            </Button>
                            <Button asChild variant="outline" className="gap-2">
                                <a href={exportHref('excel')}>
                                    <Download className="size-4" aria-hidden />
                                    Export Excel
                                </a>
                            </Button>
                        </>
                    ) : null}
                </div>
            </form>

            <ResponsiveDataTable
                caption="Audit entries"
                columns={columns}
                rows={entries.data}
                rowKey={(row) => row.uuid || String(row.id)}
                emptyTitle="No audit entries"
                emptyDescription="No audited actions match the current filters."
                actions={(entry) =>
                    entry.detail_url ? (
                        <AppIconAction
                            icon={Eye}
                            label="View details"
                            href={entry.detail_url}
                            variant="info"
                        />
                    ) : null
                }
            />

            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                <p>
                    Page {entries.meta.current_page} of {entries.meta.last_page}{' '}
                    · {entries.meta.total} total
                </p>
                <div className="flex gap-2">
                    {entries.meta.current_page > 1 ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                router.get(
                                    links.index,
                                    {
                                        ...compactQuery(form),
                                        page: String(
                                            entries.meta.current_page - 1,
                                        ),
                                    },
                                    { preserveState: true },
                                )
                            }
                        >
                            Previous
                        </Button>
                    ) : null}
                    {entries.meta.current_page < entries.meta.last_page ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                router.get(
                                    links.index,
                                    {
                                        ...compactQuery(form),
                                        page: String(
                                            entries.meta.current_page + 1,
                                        ),
                                    },
                                    { preserveState: true },
                                )
                            }
                        >
                            Next
                        </Button>
                    ) : null}
                </div>
            </div>
        </div>
    );
}
