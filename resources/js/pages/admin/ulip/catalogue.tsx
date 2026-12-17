import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type ApiRow = {
    id: string;
    code: string;
    name: string;
    category: string;
    implementation_status: string;
    is_enabled: boolean;
    can_toggle: boolean;
    update_url: string | null;
};

type Props = { canManage: boolean; apis: ApiRow[] };

export default function UlipCatalogue({ apis }: Props) {
    const [savingId, setSavingId] = useState<string | null>(null);

    const toggle = (row: ApiRow) => {
        if (!row.update_url || !row.can_toggle) {
            return;
        }
        setSavingId(row.id);
        router.post(
            row.update_url,
            { _method: 'patch', is_enabled: !row.is_enabled },
            {
                preserveScroll: true,
                onFinish: () => setSavingId(null),
            },
        );
    };

    return (
        <PageShell title="ULIP Catalogue">
            <Head title="ULIP Catalogue" />
            <UlipSubnav active="/admin/ulip/catalogue" />
            <PortalFlashBanner />

            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b bg-muted/40 text-muted-foreground">
                            <th className="p-2">API Code</th>
                            <th className="p-2">API Name</th>
                            <th className="p-2">Category</th>
                            <th className="p-2">Implementation</th>
                            <th className="p-2">Status</th>
                            <th className="p-2">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {apis.map((row) => (
                            <tr key={row.id} className="border-b">
                                <td className="p-2 font-mono text-xs">
                                    {row.code}
                                </td>
                                <td className="p-2 font-medium">{row.name}</td>
                                <td className="p-2">{row.category}</td>
                                <td className="p-2">
                                    <WorkspaceStatusBadge
                                        status={row.implementation_status}
                                    />
                                </td>
                                <td className="p-2">
                                    {row.is_enabled ? 'Enabled' : 'Disabled'}
                                </td>
                                <td className="p-2">
                                    {row.can_toggle ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={savingId === row.id}
                                            onClick={() => toggle(row)}
                                        >
                                            {row.is_enabled
                                                ? 'Disable'
                                                : 'Enable'}
                                        </Button>
                                    ) : (
                                        <span className="text-xs text-muted-foreground">
                                            —
                                        </span>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </PageShell>
    );
}
