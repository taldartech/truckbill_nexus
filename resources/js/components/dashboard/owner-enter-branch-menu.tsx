import { Form } from '@inertiajs/react';
import { LogIn } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { BranchEntryConfirmationDialog } from '@/components/workspace/branch-entry-confirmation-dialog';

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

type PendingBranch = {
    companyName: string;
    branchName: string;
    enterUrl: string;
    redirect: string;
};

export function OwnerEnterBranchMenu({
    groups,
}: {
    groups: OwnerBranchAccessGroup[];
}) {
    const [query, setQuery] = useState('');
    const [pending, setPending] = useState<PendingBranch | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const formId = 'owner-enter-branch-form';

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
            .filter((group) => group.branches.length > 0);
    }, [groups, query]);

    if (groups.length === 0) {
        return null;
    }

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button type="button" size="sm" variant="outline">
                        <LogIn className="size-3.5" aria-hidden />
                        Enter Branch
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align="end"
                    className="w-72 p-2"
                    onCloseAutoFocus={(event) => event.preventDefault()}
                >
                    <Input
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        onKeyDown={(event) => event.stopPropagation()}
                        placeholder="Search company or branch"
                        aria-label="Search company or branch"
                        className="mb-2 h-8"
                    />
                    <div className="max-h-72 overflow-y-auto">
                        {visible.length === 0 ? (
                            <p className="px-2 py-3 text-sm text-muted-foreground">
                                No matching branches.
                            </p>
                        ) : (
                            visible.map((group) => (
                                <div key={group.company_id}>
                                    <DropdownMenuLabel className="px-2 py-1 text-xs">
                                        {group.company_name}
                                    </DropdownMenuLabel>
                                    {group.branches.map((branch) => (
                                        <DropdownMenuItem
                                            key={branch.id}
                                            className="cursor-pointer"
                                            onSelect={() => {
                                                setPending({
                                                    companyName:
                                                        group.company_name,
                                                    branchName: branch.name,
                                                    enterUrl: branch.enter_url,
                                                    redirect: branch.redirect,
                                                });
                                                setConfirmOpen(true);
                                            }}
                                        >
                                            {branch.name}
                                        </DropdownMenuItem>
                                    ))}
                                    <DropdownMenuSeparator />
                                </div>
                            ))
                        )}
                    </div>
                </DropdownMenuContent>
            </DropdownMenu>
            {pending ? (
                <Form
                    id={formId}
                    action={pending.enterUrl}
                    method="post"
                    onSuccess={() => setConfirmOpen(false)}
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="redirect"
                                value={pending.redirect}
                            />
                            <BranchEntryConfirmationDialog
                                open={confirmOpen}
                                onOpenChange={setConfirmOpen}
                                companyName={pending.companyName}
                                branchName={pending.branchName}
                                processing={processing}
                                errors={Object.values(errors)}
                                onConfirm={() =>
                                    (
                                        document.getElementById(
                                            formId,
                                        ) as HTMLFormElement | null
                                    )?.requestSubmit()
                                }
                                onCancel={() => setConfirmOpen(false)}
                            />
                        </>
                    )}
                </Form>
            ) : null}
        </>
    );
}
