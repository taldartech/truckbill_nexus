import { Form } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { BranchEntryConfirmationDialog } from '@/components/workspace/branch-entry-confirmation-dialog';
import { Button } from '@/components/ui/button';
import { enter } from '@/routes/workspace/branches';

type BranchLike = {
    id: string;
    name: string;
    status?: string;
    city?: string | null;
    state?: string | null;
};

type Props = {
    company: { id: string; name: string };
    branch: BranchLike;
    redirect?: string;
    label?: string;
    className?: string;
    buttonVariant?: 'default' | 'outline';
};

/** Compact branch entry confirmation before workspace POST (legacy parity). */
export function BranchEnterControl({
    company,
    branch,
    redirect = '/dashboard',
    label = 'Enter Branch Panel',
    className,
    buttonVariant = 'default',
}: Props) {
    const [open, setOpen] = useState(false);
    const formId = useMemo(
        () => `workspace-branch-enter-${company.id}-${branch.id}`,
        [company.id, branch.id],
    );

    const branchLocation =
        [branch.city, branch.state].filter(Boolean).join(', ') || null;

    return (
        <>
            <Form
                id={formId}
                {...enter.form({
                    company: company.id,
                    branch: branch.id,
                })}
                onSuccess={() => setOpen(false)}
            >
                {({ processing, errors }) => (
                    <>
                        <input type="hidden" name="redirect" value={redirect} />
                        <Button
                            type="button"
                            variant={buttonVariant}
                            disabled={processing}
                            className={className}
                            onClick={() => setOpen(true)}
                        >
                            {label}
                        </Button>
                        <BranchEntryConfirmationDialog
                            open={open}
                            onOpenChange={setOpen}
                            companyName={company.name}
                            branchName={branch.name}
                            branchLocation={branchLocation}
                            processing={processing}
                            errors={Object.values(errors)}
                            onConfirm={() =>
                                (
                                    document.getElementById(
                                        formId,
                                    ) as HTMLFormElement | null
                                )?.requestSubmit()
                            }
                            onCancel={() => setOpen(false)}
                        />
                    </>
                )}
            </Form>
        </>
    );
}
