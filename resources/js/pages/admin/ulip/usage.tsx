import { Head, router } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';

type Props = {
    filters: { days: number };
    totals: Record<string, number>;
    rows: {
        usage_date: string;
        environment: string;
        api_code: string;
        scope_type: string;
        dispatched_attempts: number;
        success_count: number;
        no_data_count: number;
        failed_count: number;
        internal_reject_count: number;
    }[];
};

export default function UlipUsage({ filters, totals, rows }: Props) {
    return (
        <PageShell title="ULIP Usage">
            <Head title="ULIP Usage" />
            <UlipSubnav active="/admin/ulip/usage" />

            <div className="mb-4 flex gap-2">
                {[7, 14, 30].map((days) => (
                    <Button
                        key={days}
                        size="sm"
                        variant={filters.days === days ? 'default' : 'outline'}
                        onClick={() =>
                            router.get('/admin/ulip/usage', { days })
                        }
                    >
                        {days}d
                    </Button>
                ))}
            </div>

            <div className="mb-4 grid gap-2 text-sm sm:grid-cols-3 lg:grid-cols-6">
                {Object.entries(totals).map(([key, value]) => (
                    <div key={key} className="rounded-md border p-2">
                        <div className="text-muted-foreground">{key}</div>
                        <div className="text-lg font-semibold">{value}</div>
                    </div>
                ))}
            </div>

            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b bg-muted/40 text-muted-foreground">
                            <th className="p-2">Date</th>
                            <th className="p-2">API</th>
                            <th className="p-2">Env</th>
                            <th className="p-2">Dispatched</th>
                            <th className="p-2">Success</th>
                            <th className="p-2">No data</th>
                            <th className="p-2">Failed</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, index) => (
                            <tr
                                key={`${row.usage_date}-${row.api_code}-${index}`}
                                className="border-b"
                            >
                                <td className="p-2">{row.usage_date}</td>
                                <td className="p-2 font-mono text-xs">
                                    {row.api_code}
                                </td>
                                <td className="p-2">{row.environment}</td>
                                <td className="p-2">
                                    {row.dispatched_attempts}
                                </td>
                                <td className="p-2">{row.success_count}</td>
                                <td className="p-2">{row.no_data_count}</td>
                                <td className="p-2">{row.failed_count}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </PageShell>
    );
}
