import { Head, router, useForm } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type ChannelAvailabilityEntry = {
    available: boolean;
    provider_key: string;
    is_sandbox: boolean;
    reason: string | null;
};

type PolicyRow = {
    event_code: string;
    channel: string;
    enabled: boolean;
    dispatch_mode: string;
    recipient_roles: string[];
    is_branch_override: boolean;
};

type DeliveryRow = {
    id: string;
    branch_id: string | null;
    event_code: string;
    channel: string;
    status: string;
    status_label: string;
    recipient: string;
    provider_reference: string | null;
    attempt_count: number;
    credit_micros: number;
    credit_state: string;
    last_error_message: string | null;
    created_at: string | null;
    can_retry: boolean;
    retry_url: string | null;
};

type Props = {
    company: { id: string; name: string };
    branches: Array<{ id: string; name: string; is_active: boolean }>;
    selected_branch_id: string | null;
    events: Array<{
        code: string;
        name: string;
        category: string;
        mandatory: boolean;
    }>;
    policies: PolicyRow[];
    channel_availability: Record<string, ChannelAvailabilityEntry>;
    credit_balances: Array<{ channel: string; available_micros: number }>;
    credit_ledger: Array<{
        id: string;
        channel: string;
        entry_type: string;
        amount_micros: number;
        reference_type: string | null;
        created_at: string | null;
    }>;
    recent_deliveries: DeliveryRow[];
    recipient_role_options: string[];
    urls: {
        index: string;
        save_preferences: string;
    };
};

export default function OwnerCommunicationSettingsIndex({
    company,
    branches,
    selected_branch_id,
    events,
    policies,
    channel_availability,
    credit_balances,
    credit_ledger,
    recent_deliveries,
    recipient_role_options,
    urls,
}: Props) {
    const form = useForm({
        branch_scope: selected_branch_id,
        preferences: policies.map((p) => ({
            event_code: p.event_code,
            channel: p.channel,
            enabled: p.enabled,
            dispatch_mode: p.dispatch_mode,
            recipient_roles: p.recipient_roles,
        })),
    });

    const eventNames = new Map(events.map((e) => [e.code, e]));

    return (
        <>
            <Head title={`Communication · ${company.name}`} />
            <OwnerPageHeader
                title="Notification & Communication Settings"
                description={`${company.name} · session-independent company & branch communication controls, provider status, credits, and retry queue`}
            >
                <section className="grid gap-4 md:grid-cols-3">
                    {(['email', 'sms', 'whatsapp'] as const).map((channel) => {
                        const avail = channel_availability[channel];
                        const credit = credit_balances.find(
                            (c) => c.channel === channel,
                        );
                        return (
                            <div
                                key={channel}
                                className="space-y-1.5 rounded-xl border bg-card p-4 text-sm"
                            >
                                <div className="flex items-center justify-between">
                                    <span className="font-semibold uppercase">
                                        {channel}
                                    </span>
                                    <WorkspaceStatusBadge
                                        status={
                                            avail?.available
                                                ? 'Available'
                                                : 'Unavailable'
                                        }
                                    />
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Credits:{' '}
                                    <strong>
                                        {credit?.available_micros ?? 0}
                                    </strong>{' '}
                                    micros
                                </p>
                                {avail?.reason ? (
                                    <p className="text-xs text-destructive">
                                        {avail.reason}
                                    </p>
                                ) : null}
                            </div>
                        );
                    })}
                </section>

                <form
                    className="mt-6 space-y-4 rounded-xl border bg-card p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(urls.save_preferences, {
                            preserveScroll: true,
                        });
                    }}
                >
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="font-medium">
                                Company &amp; Branch Policy Matrix
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Configure enabled status, dispatch mode (auto vs
                                manual), and allowed recipient roles.
                            </p>
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="owner-comm-branch">
                                Policy scope
                            </Label>
                            <select
                                id="owner-comm-branch"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={selected_branch_id ?? ''}
                                onChange={(e) => {
                                    const next = e.target.value;
                                    router.get(
                                        urls.index,
                                        next ? { branch_scope: next } : {},
                                        { preserveScroll: true },
                                    );
                                }}
                            >
                                <option value="">
                                    Company Default (All Branches)
                                </option>
                                {branches.map((b) => (
                                    <option key={b.id} value={b.id}>
                                        Branch Override: {b.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="max-h-96 overflow-auto rounded-md border">
                        <table className="w-full text-left text-xs">
                            <thead className="sticky top-0 bg-muted/80 text-muted-foreground backdrop-blur">
                                <tr>
                                    <th className="px-3 py-2">Event</th>
                                    <th className="px-3 py-2">Channel</th>
                                    <th className="px-3 py-2">Enabled</th>
                                    <th className="px-3 py-2">Mode</th>
                                    <th className="px-3 py-2">
                                        Target Recipients
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {form.data.preferences.map((row, index) => {
                                    const evMeta = eventNames.get(
                                        row.event_code,
                                    );
                                    return (
                                        <tr
                                            key={`${row.event_code}-${row.channel}`}
                                        >
                                            <td className="px-3 py-2">
                                                <p className="font-medium">
                                                    {evMeta?.name ??
                                                        row.event_code}
                                                </p>
                                                <p className="font-mono text-[11px] text-muted-foreground">
                                                    {row.event_code}
                                                    {evMeta?.mandatory
                                                        ? ' · Mandatory'
                                                        : ''}
                                                </p>
                                            </td>
                                            <td className="px-3 py-2 uppercase">
                                                {row.channel}
                                            </td>
                                            <td className="px-3 py-2">
                                                <input
                                                    type="checkbox"
                                                    checked={row.enabled}
                                                    disabled={
                                                        evMeta?.mandatory &&
                                                        row.channel === 'in_app'
                                                    }
                                                    onChange={(e) => {
                                                        const next = [
                                                            ...form.data
                                                                .preferences,
                                                        ];
                                                        next[index] = {
                                                            ...row,
                                                            enabled:
                                                                e.target
                                                                    .checked,
                                                        };
                                                        form.setData(
                                                            'preferences',
                                                            next,
                                                        );
                                                    }}
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                <select
                                                    className="h-7 rounded border bg-background px-1.5 text-xs"
                                                    value={row.dispatch_mode}
                                                    onChange={(e) => {
                                                        const next = [
                                                            ...form.data
                                                                .preferences,
                                                        ];
                                                        next[index] = {
                                                            ...row,
                                                            dispatch_mode:
                                                                e.target.value,
                                                        };
                                                        form.setData(
                                                            'preferences',
                                                            next,
                                                        );
                                                    }}
                                                >
                                                    <option value="auto">
                                                        Automatic
                                                    </option>
                                                    <option value="manual">
                                                        Manual
                                                    </option>
                                                </select>
                                            </td>
                                            <td className="px-3 py-2">
                                                <div className="flex flex-wrap gap-2">
                                                    {recipient_role_options.map(
                                                        (role) => {
                                                            const checked =
                                                                row.recipient_roles.includes(
                                                                    role,
                                                                );
                                                            return (
                                                                <label
                                                                    key={role}
                                                                    className="flex items-center gap-1 text-[11px]"
                                                                >
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={
                                                                            checked
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) => {
                                                                            const nextRoles =
                                                                                e
                                                                                    .target
                                                                                    .checked
                                                                                    ? [
                                                                                          ...row.recipient_roles,
                                                                                          role,
                                                                                      ]
                                                                                    : row.recipient_roles.filter(
                                                                                          (
                                                                                              r,
                                                                                          ) =>
                                                                                              r !==
                                                                                              role,
                                                                                      );
                                                                            const next =
                                                                                [
                                                                                    ...form
                                                                                        .data
                                                                                        .preferences,
                                                                                ];
                                                                            next[
                                                                                index
                                                                            ] =
                                                                                {
                                                                                    ...row,
                                                                                    recipient_roles:
                                                                                        nextRoles,
                                                                                };
                                                                            form.setData(
                                                                                'preferences',
                                                                                next,
                                                                            );
                                                                        }}
                                                                    />
                                                                    {role}
                                                                </label>
                                                            );
                                                        },
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>

                    <Button type="submit" disabled={form.processing}>
                        Save{' '}
                        {selected_branch_id
                            ? 'branch override'
                            : 'company defaults'}
                    </Button>
                </form>

                <section className="mt-6 grid gap-6 lg:grid-cols-2">
                    <div className="space-y-3 rounded-xl border bg-card p-4">
                        <h2 className="font-medium">
                            Recent Deliveries &amp; Failure Recovery
                        </h2>
                        <div className="max-h-72 overflow-auto rounded-md border">
                            <table className="w-full text-left text-xs">
                                <thead className="bg-muted/40 text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2">Event</th>
                                        <th className="px-3 py-2">Recipient</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">
                                            Retry
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {recent_deliveries.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={4}
                                                className="px-3 py-4 text-center text-muted-foreground"
                                            >
                                                No deliveries recorded yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        recent_deliveries.map((row) => (
                                            <tr key={row.id}>
                                                <td className="px-3 py-2">
                                                    <p className="font-mono">
                                                        {row.event_code}
                                                    </p>
                                                    <p className="text-[11px] text-muted-foreground uppercase">
                                                        {row.channel}
                                                    </p>
                                                </td>
                                                <td className="px-3 py-2">
                                                    {row.recipient}
                                                </td>
                                                <td className="px-3 py-2">
                                                    <WorkspaceStatusBadge
                                                        status={
                                                            row.status_label
                                                        }
                                                    />
                                                    {row.last_error_message ? (
                                                        <p className="mt-0.5 text-[11px] text-destructive">
                                                            {
                                                                row.last_error_message
                                                            }
                                                        </p>
                                                    ) : null}
                                                </td>
                                                <td className="px-3 py-2 text-right">
                                                    {row.can_retry &&
                                                    row.retry_url ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            className="h-7 px-2 text-xs"
                                                            onClick={() =>
                                                                router.post(
                                                                    row.retry_url!,
                                                                    {},
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            <RefreshCw
                                                                className="mr-1 size-3"
                                                                aria-hidden
                                                            />
                                                            Retry
                                                        </Button>
                                                    ) : (
                                                        '—'
                                                    )}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className="space-y-3 rounded-xl border bg-card p-4">
                        <h2 className="font-medium">Credit Usage Ledger</h2>
                        <div className="max-h-72 overflow-auto rounded-md border">
                            <table className="w-full text-left text-xs">
                                <thead className="bg-muted/40 text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2">Channel</th>
                                        <th className="px-3 py-2">Type</th>
                                        <th className="px-3 py-2">Amount</th>
                                        <th className="px-3 py-2">Timestamp</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {credit_ledger.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={4}
                                                className="px-3 py-4 text-center text-muted-foreground"
                                            >
                                                No credit ledger entries yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        credit_ledger.map((row) => (
                                            <tr key={row.id}>
                                                <td className="px-3 py-2 uppercase">
                                                    {row.channel}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {row.entry_type}
                                                </td>
                                                <td className="px-3 py-2 font-mono">
                                                    {row.amount_micros}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {row.created_at
                                                        ? new Date(
                                                              row.created_at,
                                                          ).toLocaleString()
                                                        : '—'}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </OwnerPageHeader>
        </>
    );
}
