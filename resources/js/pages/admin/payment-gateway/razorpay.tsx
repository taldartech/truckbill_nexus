import { Head, useForm } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type GatewaySummary = {
    id: string;
    provider_key: string;
    display_name: string;
    is_enabled: boolean;
    key_id_masked: string | null;
    key_secret_configured: boolean;
    webhook_secret_configured: boolean;
    credentials_complete: boolean;
    configuration_status: string;
    health_status: string;
    last_health_check_at: string | null;
    last_health_message: string | null;
};

type Runtime = {
    online_checkout_available: boolean;
    configuration_status: string;
    unavailable_reason: string | null;
    webhook_endpoint_url: string;
    webhook_endpoint_enabled: boolean;
};

type Props = {
    canManage: boolean;
    gateway: GatewaySummary;
    runtime: Runtime;
    updateUrl: string | null;
    healthUrl: string | null;
};

export default function RazorpayPaymentGatewayPage({
    canManage,
    gateway,
    runtime,
    updateUrl,
    healthUrl,
}: Props) {
    const form = useForm({
        is_enabled: gateway.is_enabled,
        key_id: '',
        key_secret: '',
        webhook_secret: '',
    });

    const healthForm = useForm({});

    return (
        <>
            <Head title="Razorpay Configuration" />
            <PageShell
                title="Razorpay"
                description="Credential-driven online payments. Razorpay determines test or live behaviour from the API keys you configure."
            >
                <div className="mx-auto flex max-w-2xl flex-col gap-6">
                    <section className="space-y-3 border-b border-border pb-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-sm text-muted-foreground">
                                Configuration status
                            </span>
                            <Badge variant="outline">
                                {gateway.configuration_status}
                            </Badge>
                            <Badge
                                variant={
                                    runtime.online_checkout_available
                                        ? 'default'
                                        : 'secondary'
                                }
                            >
                                {runtime.online_checkout_available
                                    ? 'Checkout available'
                                    : 'Checkout unavailable'}
                            </Badge>
                            <Badge variant="outline">
                                Connection: {gateway.health_status}
                            </Badge>
                        </div>
                        {runtime.unavailable_reason ? (
                            <p className="text-sm text-muted-foreground">
                                {runtime.unavailable_reason}
                            </p>
                        ) : null}
                        {gateway.last_health_message ? (
                            <p className="text-sm text-muted-foreground">
                                {gateway.last_health_message}
                                {gateway.last_health_check_at
                                    ? ` (${gateway.last_health_check_at})`
                                    : ''}
                            </p>
                        ) : null}
                        <div className="text-sm">
                            <span className="text-muted-foreground">
                                Webhook endpoint:{' '}
                            </span>
                            <code className="text-xs break-all">
                                {runtime.webhook_endpoint_url}
                            </code>
                            <span className="ml-2 text-muted-foreground">
                                (
                                {runtime.webhook_endpoint_enabled
                                    ? 'enabled'
                                    : 'disabled'}
                                )
                            </span>
                        </div>
                    </section>

                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (!updateUrl || !canManage) {
                                return;
                            }
                            form.put(updateUrl, { preserveScroll: true });
                        }}
                    >
                        <div className="flex items-center gap-3">
                            <input
                                id="is_enabled"
                                type="checkbox"
                                className="size-4"
                                checked={form.data.is_enabled}
                                disabled={!canManage}
                                onChange={(event) =>
                                    form.setData(
                                        'is_enabled',
                                        event.target.checked,
                                    )
                                }
                            />
                            <Label htmlFor="is_enabled">Enable Razorpay</Label>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="key_id">Razorpay Key ID</Label>
                            <Input
                                id="key_id"
                                autoComplete="off"
                                disabled={!canManage}
                                placeholder={
                                    gateway.key_id_masked ??
                                    'Enter Key ID (rzp_…)'
                                }
                                value={form.data.key_id}
                                onChange={(event) =>
                                    form.setData('key_id', event.target.value)
                                }
                            />
                            {gateway.key_id_masked ? (
                                <p className="text-xs text-muted-foreground">
                                    Current: {gateway.key_id_masked}. Leave
                                    blank to keep.
                                </p>
                            ) : null}
                            {form.errors.key_id ? (
                                <p className="text-sm text-destructive">
                                    {form.errors.key_id}
                                </p>
                            ) : null}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="key_secret">
                                Razorpay Key Secret
                            </Label>
                            <Input
                                id="key_secret"
                                type="password"
                                autoComplete="new-password"
                                disabled={!canManage}
                                placeholder={
                                    gateway.key_secret_configured
                                        ? '•••••••• (leave blank to keep)'
                                        : 'Enter Key Secret'
                                }
                                value={form.data.key_secret}
                                onChange={(event) =>
                                    form.setData(
                                        'key_secret',
                                        event.target.value,
                                    )
                                }
                            />
                            {form.errors.key_secret ? (
                                <p className="text-sm text-destructive">
                                    {form.errors.key_secret}
                                </p>
                            ) : null}
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="webhook_secret">
                                Razorpay Webhook Secret
                            </Label>
                            <Input
                                id="webhook_secret"
                                type="password"
                                autoComplete="new-password"
                                disabled={!canManage}
                                placeholder={
                                    gateway.webhook_secret_configured
                                        ? '•••••••• (leave blank to keep)'
                                        : 'Enter Webhook Secret'
                                }
                                value={form.data.webhook_secret}
                                onChange={(event) =>
                                    form.setData(
                                        'webhook_secret',
                                        event.target.value,
                                    )
                                }
                            />
                            {form.errors.webhook_secret ? (
                                <p className="text-sm text-destructive">
                                    {form.errors.webhook_secret}
                                </p>
                            ) : null}
                            {form.errors.is_enabled ? (
                                <p className="text-sm text-destructive">
                                    {form.errors.is_enabled}
                                </p>
                            ) : null}
                        </div>

                        {canManage && updateUrl ? (
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    Save configuration
                                </Button>
                                {healthUrl ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={healthForm.processing}
                                        onClick={() =>
                                            healthForm.post(healthUrl, {
                                                preserveScroll: true,
                                            })
                                        }
                                    >
                                        Test connection
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                    </form>
                </div>
            </PageShell>
        </>
    );
}
