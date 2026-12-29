import { router } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import type { DocumentCommunicationHistoryRow } from '@/components/communications/types';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateTime } from '@/lib/dates';

type Props = {
    history: DocumentCommunicationHistoryRow[];
};

const statusHint = (status: string, label: string): string => {
    if (status === 'accepted') {
        return 'Accepted by provider (awaiting delivery webhook)';
    }
    if (status === 'queued' || status === 'processing') {
        return `${label} (not yet delivered)`;
    }
    return label;
};

export function DocumentCommunicationHistory({ history }: Props) {
    if (history.length === 0) {
        return (
            <p className="text-xs text-muted-foreground">
                No communication deliveries recorded for this document yet.
            </p>
        );
    }

    return (
        <div className="overflow-x-auto rounded-md border">
            <table className="w-full text-left text-xs">
                <thead className="bg-muted/40 text-muted-foreground">
                    <tr>
                        <th className="px-3 py-2 font-medium">Channel</th>
                        <th className="px-3 py-2 font-medium">Recipient</th>
                        <th className="px-3 py-2 font-medium">Initiated by</th>
                        <th className="px-3 py-2 font-medium">Time</th>
                        <th className="px-3 py-2 font-medium">Template</th>
                        <th className="px-3 py-2 font-medium">Provider ref</th>
                        <th className="px-3 py-2 font-medium">Status</th>
                        <th className="px-3 py-2 font-medium">Credits</th>
                        <th className="px-3 py-2 text-right font-medium">
                            Action
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {history.map((row) => (
                        <tr key={row.id} className="align-top">
                            <td className="px-3 py-2 uppercase">
                                {row.channel}
                            </td>
                            <td className="px-3 py-2">{row.recipient}</td>
                            <td className="px-3 py-2">{row.initiated_by}</td>
                            <td className="px-3 py-2 whitespace-nowrap">
                                {row.created_at
                                    ? formatDisplayDateTime(row.created_at)
                                    : '—'}
                            </td>
                            <td className="px-3 py-2">
                                {row.template_name} (
                                {row.template_language.toUpperCase()}
                                {row.template_version
                                    ? ` v${row.template_version}`
                                    : ''}
                                )
                            </td>
                            <td className="px-3 py-2 font-mono text-[11px]">
                                {row.provider_reference ?? '—'}
                            </td>
                            <td className="px-3 py-2">
                                <div className="space-y-1">
                                    <WorkspaceStatusBadge
                                        status={statusHint(
                                            row.status,
                                            row.status_label,
                                        )}
                                    />
                                    {row.failure_reason ? (
                                        <p className="text-[11px] text-destructive">
                                            {row.failure_reason}
                                        </p>
                                    ) : null}
                                </div>
                            </td>
                            <td className="px-3 py-2 whitespace-nowrap">
                                {row.credit_micros > 0
                                    ? `${row.credit_micros} (${row.credit_state})`
                                    : 'Free'}
                            </td>
                            <td className="px-3 py-2 text-right">
                                {row.can_retry && row.retry_url ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="h-7 px-2 text-xs"
                                        onClick={() =>
                                            router.post(
                                                row.retry_url!,
                                                {},
                                                { preserveScroll: true },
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
                                    <span className="text-muted-foreground">
                                        —
                                    </span>
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
