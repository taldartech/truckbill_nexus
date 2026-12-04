import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type ChannelSummaryRow = {
    channel: string;
    available: boolean;
    provider_key: string;
    is_sandbox: boolean;
    reason: string | null;
    granted_micros: number;
    consumed_micros: number;
};

type DeliveryRow = {
    id: string;
    company_name: string;
    event_code: string;
    channel: string;
    provider_key: string;
    status: string;
    recipient: string;
    subject_type: string | null;
    subject_id: string | null;
    attempt_count: number;
    credit_micros: number;
    credit_state: string;
    provider_message_id: string | null;
    last_error_message: string | null;
    created_at: string | null;
    can_reconcile: boolean;
    reconcile_url: string | null;
};

type Props = {
    canManage: boolean;
    filters: { status: string; channel: string };
    summary: Record<string, number>;
    channelSummary: ChannelSummaryRow[];
    deliveries: DeliveryRow[];
};

export default function AdminCommunicationDeliveriesIndex({
    filters,
    summary,
    channelSummary,
    deliveries,
}: Props) {
    const [reconcileTarget, setReconcileTarget] = useState<DeliveryRow | null>(
        null,
    );
    const form = useForm({
        resolution: 'delivered',
        remark: '',
    });

    const applyFilters = (status: string, channel: string) => {
        router.get(
            '/admin/communication-deliveries',
            { status, channel },
            { preserveState: true, replace: true },
        );
    };

    return (
        <PageShell
            title="Communication Deliveries & Usage"
            description="Internal Administration · provider availability, platform credit usage, pending/failed queues, and manual reconciliation"
        >
            <Head title="Communication deliveries" />
            <PortalFlashBanner />

            <div className="grid gap-3 md:grid-cols-4">
                {[
                    ['Queued', summary.queued ?? 0],
                    ['Accepted', summary.accepted ?? 0],
                    ['Delivered', summary.delivered ?? 0],
                    [
                        'Failed / Reconcile',
                        (summary.failed ?? 0) +
                            (summary.reconciliation_required ?? 0),
                    ],
                ].map(([label, value]) => (
                    <div key={label} className="rounded-xl border bg-card p-4">
                        <p className="text-xs text-muted-foreground">{label}</p>
                        <p className="mt-1 text-2xl font-semibold">{value}</p>
                    </div>
                ))}
            </div>

            <div className="grid gap-3 md:grid-cols-3">
                {channelSummary.map((row) => (
                    <div
                        key={row.channel}
                        className="space-y-1.5 rounded-xl border bg-card p-4 text-sm"
                    >
                        <div className="flex items-center justify-between">
                            <span className="font-semibold uppercase">
                                {row.channel}
                            </span>
                            <WorkspaceStatusBadge
                                status={
                                    row.available ? 'Available' : 'Unavailable'
                                }
                            />
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Adapter: {row.provider_key}
                            {row.is_sandbox ? ' (Sandbox)' : ''}
                        </p>
                        {row.reason ? (
                            <p className="text-xs text-destructive">
                                {row.reason}
                            </p>
                        ) : null}
                        <p className="text-xs text-muted-foreground">
                            Granted: {row.granted_micros} · Consumed:{' '}
                            {row.consumed_micros} micros
                        </p>
                    </div>
                ))}
            </div>

            <div className="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-4">
                <div className="grid gap-1">
                    <Label htmlFor="adm-status">Status</Label>
                    <select
                        id="adm-status"
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                        value={filters.status}
                        onChange={(e) =>
                            applyFilters(e.target.value, filters.channel)
                        }
                    >
                        <option value="">All statuses</option>
                        <option value="queued">Queued</option>
                        <option value="processing">Processing</option>
                        <option value="accepted">Accepted</option>
                        <option value="sent">Sent</option>
                        <option value="delivered">Delivered</option>
                        <option value="failed">Failed</option>
                        <option value="reconciliation_required">
                            Reconciliation Required
                        </option>
                    </select>
                </div>
                <div className="grid gap-1">
                    <Label htmlFor="adm-channel">Channel</Label>
                    <select
                        id="adm-channel"
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                        value={filters.channel}
                        onChange={(e) =>
                            applyFilters(filters.status, e.target.value)
                        }
                    >
                        <option value="">All channels</option>
                        <option value="in_app">In-app</option>
                        <option value="email">Email</option>
                        <option value="sms">SMS</option>
                        <option value="whatsapp">WhatsApp</option>
                    </select>
                </div>
            </div>

            <div className="overflow-x-auto rounded-xl border bg-card">
                <table className="w-full text-left text-xs">
                    <thead className="bg-muted/40 text-muted-foreground">
                        <tr>
                            <th className="px-4 py-2.5">Company</th>
                            <th className="px-4 py-2.5">Event</th>
                            <th className="px-4 py-2.5">Channel</th>
                            <th className="px-4 py-2.5">Recipient</th>
                            <th className="px-4 py-2.5">Provider Ref</th>
                            <th className="px-4 py-2.5">Status</th>
                            <th className="px-4 py-2.5">Credits</th>
                            <th className="px-4 py-2.5 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {deliveries.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={8}
                                    className="px-4 py-6 text-center text-muted-foreground"
                                >
                                    No communication deliveries match this
                                    filter.
                                </td>
                            </tr>
                        ) : (
                            deliveries.map((row) => (
                                <tr key={row.id} className="align-top">
                                    <td className="px-4 py-3 font-medium">
                                        {row.company_name}
                                    </td>
                                    <td className="px-4 py-3 font-mono">
                                        {row.event_code}
                                    </td>
                                    <td className="px-4 py-3 uppercase">
                                        {row.channel} ({row.attempt_count})
                                    </td>
                                    <td className="px-4 py-3">
                                        {row.recipient}
                                    </td>
                                    <td className="px-4 py-3 font-mono">
                                        {row.provider_message_id ?? '—'}
                                    </td>
                                    <td className="px-4 py-3">
                                        <WorkspaceStatusBadge
                                            status={row.status}
                                        />
                                        {row.last_error_message ? (
                                            <p className="mt-1 text-[11px] text-destructive">
                                                {row.last_error_message}
                                            </p>
                                        ) : null}
                                    </td>
                                    <td className="px-4 py-3">
                                        {row.credit_micros} ({row.credit_state})
                                    </td>
                                    <td className="px-4 py-3 text-right">
                                        {row.can_reconcile &&
                                        row.reconcile_url ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() => {
                                                    form.reset();
                                                    setReconcileTarget(row);
                                                }}
                                            >
                                                Reconcile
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

            <Dialog
                open={reconcileTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setReconcileTarget(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Reconcile delivery state</DialogTitle>
                        <DialogDescription>
                            Update ambiguous or failed delivery outcomes cleanly
                            with a mandatory operational remark.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="rec-resolution">
                                Target status
                            </Label>
                            <select
                                id="rec-resolution"
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                                value={form.data.resolution}
                                onChange={(e) =>
                                    form.setData('resolution', e.target.value)
                                }
                            >
                                <option value="delivered">Delivered</option>
                                <option value="sent">Sent</option>
                                <option value="queued">Re-queue</option>
                                <option value="failed">Failed</option>
                                <option value="cancelled">Cancelled</option>
                            </select>
                            {form.errors.resolution ? (
                                <p className="text-xs text-destructive">
                                    {form.errors.resolution}
                                </p>
                            ) : null}
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="rec-remark">Audit remark</Label>
                            <Input
                                id="rec-remark"
                                placeholder="Confirmed from provider console..."
                                value={form.data.remark}
                                onChange={(e) =>
                                    form.setData('remark', e.target.value)
                                }
                            />
                            {form.errors.remark ? (
                                <p className="text-xs text-destructive">
                                    {form.errors.remark}
                                </p>
                            ) : null}
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            disabled={form.processing}
                            onClick={() => {
                                if (!reconcileTarget?.reconcile_url) {
                                    return;
                                }
                                form.post(reconcileTarget.reconcile_url, {
                                    onSuccess: () => setReconcileTarget(null),
                                });
                            }}
                        >
                            Apply reconciliation
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </PageShell>
    );
}
