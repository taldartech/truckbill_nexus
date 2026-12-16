import { Head, router } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDateSmart } from '@/lib/dates';

type LogRow = {
    id: string;
    api_code: string;
    environment: string;
    consumer_type: string;
    purpose: string;
    result_status: string;
    was_dispatched: boolean;
    http_status: number | null;
    duration_ms: number | null;
    request_identifier_masked: string | null;
    sanitized_message: string | null;
    requested_at: string | null;
    user: { name: string; email: string } | null;
};

type Paginated = {
    data: LogRow[];
    links: { url: string | null; label: string; active: boolean }[];
};

type Props = {
    filters: {
        api_code: string;
        result_status: string;
        environment: string;
    };
    logs: Paginated;
};

export default function UlipLogs({ filters, logs }: Props) {
    const apply = (patch: Partial<typeof filters>) => {
        router.get(
            '/admin/ulip/logs',
            { ...filters, ...patch },
            { preserveState: true },
        );
    };

    return (
        <PageShell title="ULIP Logs">
            <Head title="ULIP Logs" />
            <UlipSubnav active="/admin/ulip/logs" />

            <div className="mb-4 grid gap-3 rounded-lg border p-3 md:grid-cols-4">
                <div>
                    <Label>API code</Label>
                    <Input
                        defaultValue={filters.api_code}
                        onBlur={(e) => apply({ api_code: e.target.value })}
                    />
                </div>
                <div>
                    <Label>Result status</Label>
                    <Input
                        defaultValue={filters.result_status}
                        onBlur={(e) => apply({ result_status: e.target.value })}
                    />
                </div>
                <div>
                    <Label>Environment</Label>
                    <Input
                        defaultValue={filters.environment}
                        onBlur={(e) => apply({ environment: e.target.value })}
                    />
                </div>
                <div className="flex items-end">
                    <Button
                        variant="outline"
                        onClick={() =>
                            apply({
                                api_code: '',
                                result_status: '',
                                environment: '',
                            })
                        }
                    >
                        Clear
                    </Button>
                </div>
            </div>

            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b bg-muted/40 text-muted-foreground">
                            <th className="p-2">When</th>
                            <th className="p-2">API</th>
                            <th className="p-2">Status</th>
                            <th className="p-2">User</th>
                            <th className="p-2">Message</th>
                        </tr>
                    </thead>
                    <tbody>
                        {logs.data.map((row) => (
                            <tr key={row.id} className="border-b align-top">
                                <td className="p-2 whitespace-nowrap">
                                    {formatDisplayDateSmart(row.requested_at)}
                                </td>
                                <td className="p-2 font-mono text-xs">
                                    {row.api_code}
                                </td>
                                <td className="p-2">{row.result_status}</td>
                                <td className="p-2 text-xs">
                                    {row.user?.name ?? '—'}
                                </td>
                                <td className="p-2 text-xs text-muted-foreground">
                                    {row.sanitized_message ??
                                        row.request_identifier_masked ??
                                        '—'}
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
