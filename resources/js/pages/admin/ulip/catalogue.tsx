import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type ApiRow = {
    id: string;
    code: string;
    name: string;
    category: string;
    description: string | null;
    implementation_status: string;
    is_enabled: boolean;
    default_daily_limit: number | null;
    default_monthly_limit: number | null;
    update_url: string | null;
};

type Props = { canManage: boolean; apis: ApiRow[] };

export default function UlipCatalogue({ canManage, apis }: Props) {
    const [savingId, setSavingId] = useState<string | null>(null);

    const save = (row: ApiRow, patch: Record<string, unknown>) => {
        if (!row.update_url) {
            return;
        }
        setSavingId(row.id);
        router.post(
            row.update_url,
            { _method: 'patch', ...patch },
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
                            <th className="p-2">Code</th>
                            <th className="p-2">Name</th>
                            <th className="p-2">Status</th>
                            <th className="p-2">Enabled</th>
                            <th className="p-2">Daily</th>
                            <th className="p-2">Monthly</th>
                        </tr>
                    </thead>
                    <tbody>
                        {apis.map((row) => (
                            <tr key={row.id} className="border-b align-top">
                                <td className="p-2 font-mono text-xs">
                                    {row.code}
                                </td>
                                <td className="p-2">
                                    <div className="font-medium">
                                        {row.name}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {row.description}
                                    </div>
                                </td>
                                <td className="p-2">
                                    <WorkspaceStatusBadge
                                        status={row.implementation_status}
                                    />
                                </td>
                                <td className="p-2">
                                    {canManage ? (
                                        <Button
                                            size="sm"
                                            variant={
                                                row.is_enabled
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            disabled={savingId === row.id}
                                            onClick={() =>
                                                save(row, {
                                                    is_enabled: !row.is_enabled,
                                                })
                                            }
                                        >
                                            {row.is_enabled ? 'On' : 'Off'}
                                        </Button>
                                    ) : row.is_enabled ? (
                                        'Yes'
                                    ) : (
                                        'No'
                                    )}
                                </td>
                                <td className="p-2">
                                    {canManage ? (
                                        <Input
                                            type="number"
                                            className="h-8 w-24"
                                            defaultValue={
                                                row.default_daily_limit ?? ''
                                            }
                                            onBlur={(e) =>
                                                save(row, {
                                                    default_daily_limit:
                                                        e.target.value === ''
                                                            ? null
                                                            : Number(
                                                                  e.target
                                                                      .value,
                                                              ),
                                                })
                                            }
                                        />
                                    ) : (
                                        (row.default_daily_limit ?? '—')
                                    )}
                                </td>
                                <td className="p-2">
                                    {canManage ? (
                                        <Input
                                            type="number"
                                            className="h-8 w-24"
                                            defaultValue={
                                                row.default_monthly_limit ?? ''
                                            }
                                            onBlur={(e) =>
                                                save(row, {
                                                    default_monthly_limit:
                                                        e.target.value === ''
                                                            ? null
                                                            : Number(
                                                                  e.target
                                                                      .value,
                                                              ),
                                                })
                                            }
                                        />
                                    ) : (
                                        (row.default_monthly_limit ?? '—')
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
