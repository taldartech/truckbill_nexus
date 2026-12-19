import { Link } from '@inertiajs/react';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate } from '@/lib/dates';
import { workflowContextLabel } from '@/lib/workflow-context-label';
import type { QuickBiltyHit } from '@/components/quick-bilty/types';

export function QuickBiltyResultsTable({
    results,
}: {
    results: QuickBiltyHit[];
}) {
    if (results.length === 0) {
        return (
            <p
                className="rounded-xl border border-dashed border-border bg-muted/40 px-3 py-6 text-center text-base text-muted-foreground"
                data-testid="quick-bilty-empty"
            >
                No matching bilties for this search.
            </p>
        );
    }

    return (
        <div className="overflow-hidden rounded-xl border border-border bg-card">
            <table
                className="min-w-full text-base"
                data-testid="quick-bilty-results"
            >
                <thead className="bg-muted/40 text-left text-sm tracking-wide text-muted-foreground uppercase">
                    <tr>
                        <th className="px-3 py-2 font-semibold">Bilty #</th>
                        <th className="px-3 py-2 font-semibold">Model</th>
                        <th className="px-3 py-2 font-semibold">
                            Company / Branch
                        </th>
                        <th className="px-3 py-2 font-semibold">Date</th>
                        <th className="px-3 py-2 font-semibold">Status</th>
                    </tr>
                </thead>
                <tbody>
                    {results.map((hit) => (
                        <tr
                            key={hit.id}
                            className="border-t border-border hover:bg-[color-mix(in_srgb,var(--brand-blue)_6%,white)]"
                        >
                            <td className="px-3 py-2 font-semibold">
                                <Link
                                    href={hit.overview_url}
                                    className="text-brand-blue no-underline hover:no-underline"
                                >
                                    {hit.lr_number}
                                </Link>
                            </td>
                            <td className="px-3 py-2">
                                {workflowContextLabel(hit.workflow_context)}
                            </td>
                            <td className="px-3 py-2 text-foreground/80">
                                {hit.company.name} · {hit.branch.name}
                            </td>
                            <td className="px-3 py-2 text-foreground/80">
                                {hit.lr_date
                                    ? formatDisplayDate(hit.lr_date)
                                    : '—'}
                            </td>
                            <td className="px-3 py-2">
                                <WorkspaceStatusBadge
                                    status={hit.status_label}
                                />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
