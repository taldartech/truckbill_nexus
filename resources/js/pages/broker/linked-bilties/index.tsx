import { Head, Link, router } from '@inertiajs/react';
import { Eye, Plus } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type GroupRow = {
    id: string;
    group_number: string;
    group_date: string | null;
    status: string;
    vehicle_registration: string | null;
    member_count: number;
    urls: { show: string };
};

type Props = {
    filters: { status: string };
    permissions: { can_create: boolean };
    groups: {
        data: GroupRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    urls: { index: string; create: string };
};

const STATUS_OPTIONS = [
    { value: '', label: 'All statuses' },
    { value: 'open', label: 'Open' },
    { value: 'closed', label: 'Closed' },
] as const;

export default function LinkedBiltiesIndex({
    filters,
    permissions,
    groups,
    urls,
}: Props) {
    const filterQuery = {
        status: filters.status || undefined,
    };

    return (
        <>
            <Head title="Linked bilties" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Linked bilties"
                    toolbar={
                        <>
                            <AppIndexFilters
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    const form = event.currentTarget;
                                    const data = new FormData(form);
                                    router.get(
                                        urls.index,
                                        {
                                            status:
                                                (data.get(
                                                    'status',
                                                ) as string) || undefined,
                                        },
                                        { preserveState: true },
                                    );
                                }}
                            >
                                <select
                                    name="status"
                                    className="h-9 w-52 rounded-md border border-input bg-background px-3 text-sm"
                                    defaultValue={filters.status}
                                    aria-label="Status"
                                >
                                    {STATUS_OPTIONS.map((option) => (
                                        <option
                                            key={option.value || 'all'}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="secondary"
                                >
                                    Filter
                                </Button>
                            </AppIndexFilters>
                            {permissions.can_create ? (
                                <Link
                                    href={urls.create}
                                    className="app-index-header-btn"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Add Linked Bilty
                                </Link>
                            ) : null}
                        </>
                    }
                >
                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
                            <thead>
                                <tr>
                                    <th>Linked Bilty No</th>
                                    <th>Date</th>
                                    <th>Truck Number</th>
                                    <th className="text-center">Bilties</th>
                                    <th>Status</th>
                                    <th className="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {groups.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={6}>
                                            <p className="app-index-empty">
                                                No Linked Bilties yet.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    groups.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                {row.group_number}
                                            </td>
                                            <td>{row.group_date ?? '—'}</td>
                                            <td>
                                                {row.vehicle_registration ??
                                                    '—'}
                                            </td>
                                            <td className="text-center">
                                                {row.member_count}
                                            </td>
                                            <td>
                                                <WorkspaceStatusBadge
                                                    status={row.status}
                                                />
                                            </td>
                                            <td>
                                                <div className="flex justify-center">
                                                    <AppIconAction
                                                        icon={Eye}
                                                        label="Open Linked Bilty"
                                                        href={row.urls.show}
                                                        variant="info"
                                                    />
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    <TablePagination
                        baseUrl={urls.index}
                        meta={groups.meta}
                        query={filterQuery}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
