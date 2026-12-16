import { Head } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PageShell } from '@/components/page-shell';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type Props = {
    settings: {
        enabled: boolean;
        environment: string;
        production_enabled: boolean;
        mca_crm_purpose_enabled: boolean;
        force_mock: boolean;
        credentials_configured: boolean;
    };
    default_purpose: string;
    purposes: Record<string, string>;
};

export default function UlipSettings({
    settings,
    default_purpose,
    purposes,
}: Props) {
    return (
        <PageShell title="ULIP Settings">
            <Head title="ULIP Settings" />
            <UlipSubnav active="/admin/ulip/settings" />

            <div className="space-y-4 rounded-lg border p-4 text-sm">
                <div className="flex flex-wrap gap-2">
                    <WorkspaceStatusBadge
                        status={settings.enabled ? 'active' : 'disabled'}
                    />
                    <WorkspaceStatusBadge
                        status={`env ${settings.environment}`}
                    />
                    <WorkspaceStatusBadge
                        status={
                            settings.production_enabled
                                ? 'production on'
                                : 'production off'
                        }
                    />
                    <WorkspaceStatusBadge
                        status={
                            settings.mca_crm_purpose_enabled
                                ? 'mca crm enabled'
                                : 'mca crm disabled'
                        }
                    />
                    <WorkspaceStatusBadge
                        status={settings.force_mock ? 'mock' : 'live transport'}
                    />
                    <WorkspaceStatusBadge
                        status={
                            settings.credentials_configured
                                ? 'credentials set'
                                : 'no credentials'
                        }
                    />
                </div>

                <p className="text-muted-foreground">
                    Sensitive credentials (username, password, tokens) are never
                    exposed in this UI. Configure values through deployment
                    secrets only.
                </p>

                <div>
                    <p className="font-medium">Default purpose</p>
                    <p>{default_purpose}</p>
                </div>

                <div>
                    <p className="mb-2 font-medium">Approved purpose labels</p>
                    <ul className="list-disc pl-5 text-muted-foreground">
                        {Object.entries(purposes).map(([key, label]) => (
                            <li key={key}>
                                <span className="font-mono text-xs">{key}</span>{' '}
                                — {label}
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </PageShell>
    );
}
