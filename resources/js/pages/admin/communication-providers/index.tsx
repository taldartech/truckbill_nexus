import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PageShell } from '@/components/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type ProviderRow = {
    id: string;
    channel: string;
    provider_key: string;
    display_name: string;
    is_enabled: boolean;
    is_sandbox: boolean;
    provider_account_ref: string | null;
    sender_identity: string | null;
    supported_channels: string[];
    capabilities: Record<string, unknown>;
    credentials_configured: boolean;
    configured_credential_keys: string[];
    health_status: string;
    last_health_check_at: string | null;
    last_health_message: string | null;
    update_url: string | null;
    health_url: string | null;
};

type ChannelAvailability = {
    available: boolean;
    provider_key: string;
    is_sandbox: boolean;
    reason: string | null;
};

type Props = {
    canManage: boolean;
    environment: string;
    sandboxAllowed: boolean;
    channelStatus: Record<string, ChannelAvailability>;
    providers: ProviderRow[];
};

const CREDENTIAL_FIELDS: Record<
    string,
    Array<{ key: string; label: string; secret?: boolean }>
> = {
    http_sms: [
        { key: 'endpoint', label: 'Gateway API Endpoint' },
        { key: 'api_key', label: 'API Token / Key', secret: true },
        { key: 'sender_id', label: 'DLT Sender ID' },
        {
            key: 'webhook_secret',
            label: 'Callback Signing Secret',
            secret: true,
        },
    ],
    meta_whatsapp: [
        { key: 'graph_base_url', label: 'Meta Graph Base URL' },
        { key: 'phone_number_id', label: 'Phone Number ID' },
        {
            key: 'access_token',
            label: 'System User Access Token',
            secret: true,
        },
        {
            key: 'app_secret',
            label: 'App Secret (X-Hub-Signature-256)',
            secret: true,
        },
    ],
    laravel_mail: [
        { key: 'webhook_secret', label: 'Mail Webhook Secret', secret: true },
    ],
};

function ProviderCard({
    provider,
    canManage,
    sandboxAllowed,
}: {
    provider: ProviderRow;
    canManage: boolean;
    sandboxAllowed: boolean;
}) {
    const [editing, setEditing] = useState(false);
    const form = useForm<{
        is_enabled: boolean;
        provider_account_ref: string;
        sender_identity: string;
        credentials: Record<string, string>;
    }>({
        is_enabled: provider.is_enabled,
        provider_account_ref: provider.provider_account_ref ?? '',
        sender_identity: provider.sender_identity ?? '',
        credentials: {},
    });

    const fields = CREDENTIAL_FIELDS[provider.provider_key] ?? [];
    const sandboxBlocked = provider.is_sandbox && !sandboxAllowed;

    const handleSave = (e: React.FormEvent) => {
        e.preventDefault();
        if (!provider.update_url) {
            return;
        }
        form.put(provider.update_url, {
            preserveScroll: true,
            onSuccess: () => {
                setEditing(false);
                form.setData('credentials', {});
            },
        });
    };

    const handleHealthCheck = () => {
        if (!provider.health_url) {
            return;
        }
        router.post(provider.health_url, {}, { preserveScroll: true });
    };

    return (
        <div className="space-y-3 rounded-xl border bg-card p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="space-y-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h3 className="text-sm font-semibold">
                            {provider.display_name}
                        </h3>
                        <Badge variant="outline" className="uppercase">
                            {provider.channel}
                        </Badge>
                        {provider.is_sandbox && (
                            <Badge variant="secondary">Sandbox</Badge>
                        )}
                        <Badge
                            variant={
                                provider.health_status === 'healthy'
                                    ? 'default'
                                    : 'destructive'
                            }
                        >
                            {provider.health_status}
                        </Badge>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Key: <code>{provider.provider_key}</code> · Account Ref:{' '}
                        <code>{provider.provider_account_ref || 'Unset'}</code>{' '}
                        · Sender:{' '}
                        <code>{provider.sender_identity || 'Unset'}</code>
                    </p>
                    <p className="text-xs text-muted-foreground">
                        Credentials:{' '}
                        {provider.credentials_configured
                            ? `Configured (${provider.configured_credential_keys.join(', ')})`
                            : 'Not stored in vault'}
                        {provider.last_health_message
                            ? ` · ${provider.last_health_message}`
                            : ''}
                    </p>
                </div>
                {canManage && (
                    <div className="flex gap-2">
                        {provider.health_url && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={handleHealthCheck}
                            >
                                Check Health
                            </Button>
                        )}
                        {!sandboxBlocked && provider.update_url && (
                            <Button
                                type="button"
                                size="sm"
                                variant={editing ? 'secondary' : 'default'}
                                onClick={() => setEditing((v) => !v)}
                            >
                                {editing ? 'Cancel' : 'Configure'}
                            </Button>
                        )}
                    </div>
                )}
            </div>

            {editing && (
                <form
                    onSubmit={handleSave}
                    className="space-y-3 border-t pt-3 text-sm"
                >
                    <label className="flex items-center gap-2 text-xs font-medium">
                        <input
                            type="checkbox"
                            checked={form.data.is_enabled}
                            onChange={(e) =>
                                form.setData('is_enabled', e.target.checked)
                            }
                        />
                        Provider enabled for live channel selection
                    </label>
                    {form.errors.is_enabled && (
                        <p className="text-xs text-destructive">
                            {form.errors.is_enabled}
                        </p>
                    )}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label className="text-xs">Account Reference</Label>
                            <Input
                                value={form.data.provider_account_ref}
                                onChange={(e) =>
                                    form.setData(
                                        'provider_account_ref',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label className="text-xs">Sender Identity</Label>
                            <Input
                                value={form.data.sender_identity}
                                onChange={(e) =>
                                    form.setData(
                                        'sender_identity',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                    </div>

                    {fields.length > 0 && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            {fields.map((field) => (
                                <div key={field.key} className="space-y-1">
                                    <Label className="text-xs">
                                        {field.label}{' '}
                                        {provider.configured_credential_keys.includes(
                                            field.key,
                                        ) && (
                                            <span className="text-muted-foreground">
                                                (saved — leave blank to keep)
                                            </span>
                                        )}
                                    </Label>
                                    <Input
                                        type={
                                            field.secret ? 'password' : 'text'
                                        }
                                        autoComplete="off"
                                        value={
                                            form.data.credentials[field.key] ??
                                            ''
                                        }
                                        onChange={(e) =>
                                            form.setData('credentials', {
                                                ...form.data.credentials,
                                                [field.key]: e.target.value,
                                            })
                                        }
                                    />
                                </div>
                            ))}
                        </div>
                    )}

                    <Button type="submit" size="sm" disabled={form.processing}>
                        {form.processing ? 'Saving...' : 'Save Configuration'}
                    </Button>
                </form>
            )}
        </div>
    );
}

export default function CommunicationProvidersIndex({
    canManage,
    environment,
    sandboxAllowed,
    channelStatus,
    providers,
}: Props) {
    return (
        <PageShell
            title="Communication providers"
            description="Internal Admin · channel availability, sender identities, and encrypted provider credentials"
        >
            <Head title="Communication providers" />
            <div className="space-y-6">
                <div className="grid gap-3 sm:grid-cols-3">
                    {Object.entries(channelStatus).map(([channel, status]) => (
                        <div
                            key={channel}
                            className="rounded-xl border bg-card p-4 text-sm"
                        >
                            <div className="flex items-center justify-between">
                                <span className="font-semibold uppercase">
                                    {channel}
                                </span>
                                <Badge
                                    variant={
                                        status.available
                                            ? 'default'
                                            : 'destructive'
                                    }
                                >
                                    {status.available
                                        ? status.is_sandbox
                                            ? 'Sandbox'
                                            : 'Active'
                                        : 'Unavailable'}
                                </Badge>
                            </div>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Adapter: <code>{status.provider_key}</code>
                                {status.reason ? ` — ${status.reason}` : ''}
                            </p>
                        </div>
                    ))}
                </div>

                <p className="text-xs text-muted-foreground">
                    Environment: <code>{environment}</code> · Sandbox fallback:{' '}
                    <strong>
                        {sandboxAllowed
                            ? 'Allowed (non-production)'
                            : 'Strictly blocked'}
                    </strong>
                </p>

                <div className="space-y-4">
                    {providers.map((provider) => (
                        <ProviderCard
                            key={provider.id}
                            provider={provider}
                            canManage={canManage}
                            sandboxAllowed={sandboxAllowed}
                        />
                    ))}
                </div>
            </div>
        </PageShell>
    );
}
