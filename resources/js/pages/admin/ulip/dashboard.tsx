import { Head, Link } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { MetricCard } from '@/components/ui/metric-card';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';

type Props = {
    settings: {
        enabled: boolean;
        environment: string;
        production_enabled: boolean;
        mca_crm_purpose_enabled: boolean;
        credentials_configured: boolean;
    };
    summary: {
        api_total: number;
        api_enabled: number;
        api_implemented: number;
        requests_today: number;
        success_today: number;
        failed_today: number;
    };
    recent_requests: {
        id: string;
        api_code: string;
        environment: string;
        result_status: string;
        requested_at: string | null;
        was_dispatched: boolean;
    }[];
    urls: Record<string, string>;
};

export default function UlipDashboard({
    settings,
    summary,
    recent_requests,
    urls,
}: Props) {
    return (
        <PageShell title="ULIP">
            <Head title="ULIP Dashboard" />
            <UlipSubnav active="/admin/ulip" />
            <PortalFlashBanner />

            <div className="mb-4 flex flex-wrap gap-2">
                <WorkspaceStatusBadge
                    status={settings.enabled ? 'active' : 'disabled'}
                />
                <WorkspaceStatusBadge status={settings.environment} />
                <WorkspaceStatusBadge
                    status={
                        settings.credentials_configured
                            ? 'configured'
                            : 'pending'
                    }
                />
            </div>

            <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <MetricCard label="APIs" value={summary.api_total} />
                <MetricCard label="Enabled" value={summary.api_enabled} />
                <MetricCard
                    label="Dispatched today"
                    value={summary.requests_today}
                />
                <MetricCard
                    label="Success today"
                    value={summary.success_today}
                />
            </div>

            <section className="rounded-lg border p-4">
                <div className="mb-3 flex items-center justify-between">
                    <h2 className="text-sm font-semibold">Recent requests</h2>
                    <Link href={urls.logs} className="text-sm text-primary">
                        View logs
                    </Link>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr className="border-b text-muted-foreground">
                                <th className="py-2 pr-2">API</th>
                                <th className="py-2 pr-2">Status</th>
                                <th className="py-2 pr-2">Env</th>
                                <th className="py-2">Requested</th>
                            </tr>
                        </thead>
                        <tbody>
                            {recent_requests.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={4}
                                        className="py-4 text-muted-foreground"
                                    >
                                        No ULIP requests recorded yet.
                                    </td>
                                </tr>
                            ) : (
                                recent_requests.map((row) => (
                                    <tr key={row.id} className="border-b">
                                        <td className="py-2 pr-2 font-mono text-xs">
                                            {row.api_code}
                                        </td>
                                        <td className="py-2 pr-2">
                                            {row.result_status}
                                        </td>
                                        <td className="py-2 pr-2">
                                            {row.environment}
                                        </td>
                                        <td className="py-2">
                                            {formatDisplayDateSmart(
                                                row.requested_at,
                                            )}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>
        </PageShell>
    );
}
