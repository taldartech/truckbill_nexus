import { Head, Link, router } from '@inertiajs/react';
import { Plus, Settings2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TablePagination } from '@/components/table-pagination';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type MembershipRow = {
    id: string;
    status: string;
    is_owner: boolean;
    user: { id: number | null; name: string | null; email: string | null };
    company: { id: string | null; name: string | null };
    branches: string[];
    roles: string[];
    urls: { manage: string | null; show: string | null };
};

type Props = {
    filters: { q: string; status: string; company: string };
    companyOptions: { id: string; name: string }[];
    memberships: {
        data: MembershipRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    links: { index: string; companies: string; create: string };
    canManage: boolean;
};

export default function OwnerUsersAll({
    filters,
    companyOptions,
    memberships,
    links,
    canManage,
}: Props) {
    const [search, setSearch] = useState(filters.q);
    const [status, setStatus] = useState(filters.status);
    const [company, setCompany] = useState(filters.company);

    const applyFilters = (event: React.FormEvent) => {
        event.preventDefault();
        router.get(
            links.index,
            {
                q: search || undefined,
                status,
                company: company || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const columns = useMemo<DataTableColumn<MembershipRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Name',
                priority: 0,
                cell: (row) => (
                    <>
                        {row.user.name ?? '—'}
                        {row.is_owner ? (
                            <span className="ml-2 text-xs text-muted-foreground">
                                Owner
                            </span>
                        ) : null}
                    </>
                ),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => <WorkspaceStatusBadge status={row.status} />,
            },
            {
                id: 'email',
                header: 'Email',
                priority: 2,
                className: 'text-muted-foreground',
                cell: (row) => row.user.email ?? '—',
            },
            {
                id: 'company',
                header: 'Company',
                priority: 2,
                cell: (row) => row.company.name ?? '—',
            },
            {
                id: 'branches',
                header: 'Branches',
                priority: 3,
                cell: (row) =>
                    row.branches.length > 0 ? row.branches.join(', ') : '—',
            },
            {
                id: 'roles',
                header: 'Roles',
                priority: 3,
                cell: (row) =>
                    row.roles.length > 0 ? row.roles.join(', ') : '—',
            },
        ],
        [],
    );

    return (
        <>
            <Head title="Owner · Users" />
            <OwnerPageHeader
                title="Users"
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        {canManage ? (
                            <AppIconAction
                                icon={Plus}
                                label="Add user"
                                href={
                                    filters.company
                                        ? `${links.create}?company=${encodeURIComponent(filters.company)}`
                                        : links.create
                                }
                                variant="default"
                                size="default"
                                className="gap-2 px-3"
                            >
                                <span className="text-sm font-medium">
                                    Add user
                                </span>
                            </AppIconAction>
                        ) : null}
                        <Button asChild variant="outline">
                            <Link href={links.companies}>Companies</Link>
                        </Button>
                    </div>
                }
            >
                <form
                    onSubmit={applyFilters}
                    className="grid gap-3 rounded-xl border border-border bg-card p-4 md:grid-cols-4"
                >
                    <div className="space-y-2 md:col-span-2">
                        <Label htmlFor="q">Search</Label>
                        <Input
                            id="q"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Name or email"
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="company">Company</Label>
                        <select
                            id="company"
                            value={company}
                            onChange={(event) => setCompany(event.target.value)}
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                        >
                            <option value="">All owned companies</option>
                            {companyOptions.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="status">Status</Label>
                        <select
                            id="status"
                            value={status}
                            onChange={(event) => setStatus(event.target.value)}
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                        >
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                            <option value="all">All</option>
                        </select>
                    </div>
                    <div className="md:col-span-4">
                        <Button type="submit" variant="secondary">
                            Apply filters
                        </Button>
                    </div>
                </form>

                <ResponsiveDataTable
                    caption="User memberships"
                    columns={columns}
                    rows={memberships.data}
                    rowKey={(row) => row.id}
                    emptyTitle="No memberships found"
                    emptyDescription="Add a user or adjust filters to find memberships."
                    actions={(row) =>
                        row.urls.manage ? (
                            <AppIconAction
                                icon={Settings2}
                                label="Manage user"
                                href={row.urls.manage}
                                variant="info"
                            />
                        ) : null
                    }
                />

                <TablePagination
                    baseUrl={links.index}
                    meta={memberships.meta}
                    query={{
                        q: filters.q || undefined,
                        status: filters.status || undefined,
                        company: filters.company || undefined,
                    }}
                />
            </OwnerPageHeader>
        </>
    );
}
