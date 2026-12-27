import { LogIn } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Input } from '@/components/ui/input';
import { WorkspaceContextAction } from '@/components/workspace-context-action';

export type OwnerBranchAccessGroup = {
    company_id: string;
    company_name: string;
    branches: Array<{
        id: string;
        name: string;
        enter_url: string;
        redirect: string;
    }>;
};

export function OwnerQuickBranchAccess({
    groups,
}: {
    groups: OwnerBranchAccessGroup[];
}) {
    const [query, setQuery] = useState('');
    const visible = useMemo(() => {
        const needle = query.trim().toLowerCase();
        if (needle === '') {
            return groups;
        }

        return groups
            .map((group) => ({
                ...group,
                branches: group.branches.filter(
                    (branch) =>
                        group.company_name.toLowerCase().includes(needle) ||
                        branch.name.toLowerCase().includes(needle),
                ),
            }))
            .filter(
                (group) =>
                    group.company_name.toLowerCase().includes(needle) ||
                    group.branches.length > 0,
            )
            .map((group) =>
                group.company_name.toLowerCase().includes(needle)
                    ? (groups.find(
                          (item) => item.company_id === group.company_id,
                      ) ?? group)
                    : group,
            );
    }, [groups, query]);

    if (groups.length === 0) {
        return null;
    }

    return (
        <section
            aria-label="Quick branch access"
            className="rounded-lg border border-border bg-card p-3"
        >
            <div className="mb-2 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    Quick Branch Access
                </h2>
                <Input
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder="Search company or branch..."
                    aria-label="Search company or branch"
                    className="h-8 sm:max-w-xs"
                />
            </div>
            {visible.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No matching branches.
                </p>
            ) : (
                <div className="space-y-3">
                    {visible.map((group) => (
                        <div key={group.company_id}>
                            <p className="mb-1 text-sm font-medium">
                                {group.company_name}
                            </p>
                            <ul className="divide-y divide-border rounded-md border border-border">
                                {group.branches.map((branch) => (
                                    <li
                                        key={branch.id}
                                        className="flex items-center justify-between gap-3 px-3 py-1.5"
                                    >
                                        <span className="text-sm">
                                            {branch.name}
                                        </span>
                                        <WorkspaceContextAction
                                            contextUrl={branch.enter_url}
                                            redirect={branch.redirect}
                                            icon={LogIn}
                                            label="Enter Branch"
                                            variant="info"
                                            branchEntryConfirm={{
                                                companyName: group.company_name,
                                                branchName: branch.name,
                                            }}
                                        />
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}
