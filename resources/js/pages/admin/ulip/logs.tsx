import { Head, router } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDateSmart } from '@/lib/dates';

type LogRow = {
    id: string;
    attempt_id: string;
    api_code: string;
    environment: string;
    result_status: string;
    duration_ms: number | null;
    requested_at: string | null;
    user: { name: string } | null;
};

type Paginated = {
    data: LogRow[];
    links: { url: string | null; label: string; active: boolean }[];
};

type Props = {
    filters: {
        api_code: string;
        result_status: string;
        user_id: string;
        date_from: string;
        date_to: string;
    };
    totals: {
        total: number;
        success: number;
        no_data: number;
        failed: number;
    };
    logs: Paginated;
};

export default function UlipLogs({ filters, totals, logs }: Props) {
    const apply = (patch: Partial<typeof filters>) => {
        router.get(
            '/admin/ulip/logs',
            { ...filters, ...patch },
            { preserveState: true },
        );
    };

    return (
        <PageShell title="ULIP Request Logs">
            <Head title="ULIP Request Logs" />
            <UlipSubnav active="/admin/ulip/logs" />

            <div className="mb-4 grid gap-3 sm:grid-cols-4">
                <div className="rounded-lg border p-3">
                    <div className="text-xs text-muted-foreground">Total</div>
                    <div className="text-xl font-semibold">{totals.total}</div>
                </div>
                <div className="rounded-lg border p-3">
                    <div className="text-xs text-muted-foreground">Success</div>
                    <div className="text-xl font-semibold">
                        {totals.success}
                    </div>
                </div>
                <div className="rounded-lg border p-3">
                    <div className="text-xs text-muted-foreground">No data</div>
                    <div className="text-xl font-semibold">
                        {totals.no_data}
                    </div>
                </div>
                <div className="rounded-lg border p-3">
                    <div className="text-xs text-muted-foreground">Failed</div>
                    <div className="text-xl font-semibold">{totals.failed}</div>
                </div>
            </div>

            <div className="mb-4 grid gap-3 rounded-lg border p-3 md:grid-cols-5">
                <div>
                    <Label>Date from</Label>
                    <Input
                        type="date"
                        defaultValue={filters.date_from}
                        onBlur={(e) => apply({ date_from: e.target.value })}
                    />
                </div>
                <div>
                    <Label>Date to</Label>
                    <Input
                        type="date"
                        defaultValue={filters.date_to}
                        onBlur={(e) => apply({ date_to: e.target.value })}
                    />
                </div>
                <div>
                    <Label>API</Label>
                    <Input
                        defaultValue={filters.api_code}
                        onBlur={(e) => apply({ api_code: e.target.value })}
                    />
                </div>
                <div>
                    <Label>Status</Label>
                    <Input
                        defaultValue={filters.result_status}
                        onBlur={(e) => apply({ result_status: e.target.value })}
                    />
                </div>
                <div>
                    <Label>User ID</Label>
                    <Input
                        defaultValue={filters.user_id}
                        onBlur={(e) => apply({ user_id: e.target.value })}
                    />
                </div>
            </div>

            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b bg-muted/40 text-muted-foreground">
                            <th className="p-2">Date & Time</th>
                            <th className="p-2">API</th>
                            <th className="p-2">User</th>
                            <th className="p-2">Environment</th>
                            <th className="p-2">Status</th>
                            <th className="p-2">Response Time</th>
                            <th className="p-2">Request Reference</th>
                        </tr>
                    </thead>
                    <tbody>
                        {logs.data.map((row) => (
                            <tr key={row.id} className="border-b">
                                <td className="p-2 whitespace-nowrap">
                                    {formatDisplayDateSmart(row.requested_at)}
                                </td>
                                <td className="p-2 font-mono text-xs">
                                    {row.api_code}
                                </td>
                                <td className="p-2 text-xs">
                                    {row.user?.name ?? '—'}
                                </td>
                                <td className="p-2">{row.environment}</td>
                                <td className="p-2">{row.result_status}</td>
                                <td className="p-2">
                                    {row.duration_ms != null
                                        ? `${row.duration_ms} ms`
                                        : '—'}
                                </td>
                                <td className="p-2 font-mono text-xs">
                                    {row.attempt_id.slice(0, 8)}…
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="mt-3 flex flex-wrap gap-2">
                {logs.links.map((link, index) => (
                    <Button
                        key={`${link.label}-${index}`}
                        size="sm"
                        variant={link.active ? 'default' : 'outline'}
                        disabled={!link.url}
                        onClick={() => link.url && router.get(link.url)}
                    >
                        <span
                            dangerouslySetInnerHTML={{ __html: link.label }}
                        />
                    </Button>
                ))}
            </div>
        </PageShell>
    );
}
