import { Form, Head } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { testConnection } from '@/routes/admin/whatsapp';

type Connection = {
    connected: boolean;
    checked_at: string;
    message?: string;
    display_phone_number?: string;
    verified_name?: string;
    quality_rating?: string;
};

type Props = {
    connection: Connection | null;
    configuration: Array<{ label: string; ready: boolean }>;
    graphVersion: string;
    webhookUrl: string;
    customerMessagesEnabled: boolean;
};

export default function WhatsAppSettings({
    connection,
    configuration,
    graphVersion,
    webhookUrl,
    customerMessagesEnabled,
}: Props) {
    return (
        <PageShell
            title="WhatsApp Settings"
            actions={
                <Form
                    {...testConnection.form()}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button type="submit" size="sm" disabled={processing}>
                            {processing ? 'Testing…' : 'Test connection'}
                        </Button>
                    )}
                </Form>
            }
        >
            <Head title="WhatsApp Settings" />

            <section className="rounded-xl border bg-card p-4 text-sm">
                <div className="flex items-center justify-between gap-3">
                    <h2 className="font-semibold">Connection</h2>
                    <WorkspaceStatusBadge
                        status={
                            connection === null
                                ? 'Not tested'
                                : connection.connected
                                  ? 'Active'
                                  : 'Failed'
                        }
                    />
                </div>
                {connection === null ? (
                    <p className="mt-2 text-muted-foreground">
                        Test the connection to load the business number.
                    </p>
                ) : (
                    <dl className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        {connection.connected ? (
                            <>
                                <Detail
                                    label="Business number"
                                    value={connection.display_phone_number}
                                />
                                <Detail
                                    label="Display name"
                                    value={connection.verified_name}
                                />
                                <Detail
                                    label="Quality"
                                    value={connection.quality_rating}
                                />
                            </>
                        ) : (
                            <Detail
                                label="Problem"
                                value={connection.message}
                            />
                        )}
                        <Detail
                            label="Last tested"
                            value={formatDisplayDateSmart(
                                connection.checked_at,
                            )}
                        />
                    </dl>
                )}
            </section>

            <section className="rounded-xl border bg-card p-4 text-sm">
                <h2 className="font-semibold">Server configuration</h2>
                <p className="mt-1 text-muted-foreground">
                    Credentials are set in the server environment and are never
                    shown here.
                </p>
                <ul className="mt-3 divide-y">
                    {configuration.map((entry) => (
                        <li
                            key={entry.label}
                            className="flex items-center justify-between gap-3 py-2"
                        >
                            <span>{entry.label}</span>
                            <span
                                className={
                                    entry.ready
                                        ? 'text-muted-foreground'
                                        : 'text-destructive'
                                }
                            >
                                {entry.ready ? 'Set' : 'Missing'}
                            </span>
                        </li>
                    ))}
                </ul>
                <dl className="mt-3 grid gap-3 border-t pt-3 sm:grid-cols-2">
                    <Detail label="Webhook URL" value={webhookUrl} />
                    <Detail label="Graph API version" value={graphVersion} />
                    <Detail
                        label="Messages to companies' customers"
                        value={customerMessagesEnabled ? 'On' : 'Off'}
                    />
                </dl>
            </section>
        </PageShell>
    );
}

function Detail({ label, value }: { label: string; value?: string | null }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 font-medium break-words">{value || '—'}</dd>
        </div>
    );
}
