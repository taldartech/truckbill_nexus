import { Head, Link, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    AppFormCard,
    AppFormGrid,
    AppFormPage,
    AppFormSection,
} from '@/components/app-form-page';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import {
    type CompanyBlock,
    type CompanyOption,
    initialCompanyBlocks,
    OwnerCompanyAssignmentBlocks,
    type RoleOption,
} from '@/components/owner/owner-company-assignment-blocks';
import { OwnerUserAccessConfirmationDialog } from '@/components/owner/owner-user-access-confirmation-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type AssignedCompanyBlock = {
    membership_id: string;
    status: string;
    company: { id: string; name: string; status: string };
    branches: Array<{ id: string | null; name: string | null }>;
    roles: Array<{
        id: string;
        role: string | null;
        branch: string | null;
    }>;
};

type Props = {
    targetUser: {
        id: number;
        name: string;
        email: string;
        status: string;
    };
    assignedCompanies: AssignedCompanyBlock[];
    companyOptions: CompanyOption[];
    customerRoles: RoleOption[];
    links: {
        back: string;
        index: string;
        store: string;
    };
};

type PageErrors = {
    errors?: Record<string, string>;
};

export default function OwnerUsersAssignCompany({
    targetUser,
    assignedCompanies,
    companyOptions,
    customerRoles,
    links,
}: Props) {
    const { errors } = usePage<PageErrors>().props;
    const [companyBlocks, setCompanyBlocks] = useState<CompanyBlock[]>(() =>
        initialCompanyBlocks(
            companyOptions.length === 1 ? companyOptions[0].id : null,
            customerRoles,
        ),
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const visit = useConfirmationVisit();

    const companyById = useMemo(
        () => new Map(companyOptions.map((row) => [row.id, row])),
        [companyOptions],
    );

    const openConfirmation = (event: React.FormEvent) => {
        event.preventDefault();
        visit.clearErrors();
        setConfirmOpen(true);
    };

    const confirmAssignment = () => {
        visit.submit(
            'post',
            links.store,
            {
                companies: companyBlocks,
            },
            { onSuccess: () => setConfirmOpen(false) },
        );
    };

    const accessRows = companyBlocks.flatMap((block) => {
        const company = companyById.get(block.company_id);
        return block.assignments.map((assignment) => ({
            company: company?.name ?? '—',
            branch:
                company?.branches.find(
                    (branch) => branch.id === assignment.branch_id,
                )?.name ?? '—',
            role:
                customerRoles.find((role) => role.id === assignment.role_id)
                    ?.name ?? '—',
        }));
    });

    return (
        <>
            <Head title={`Assign company · ${targetUser.name}`} />
            <AppFormPage
                title="Assign to another company"
                description="Grant access to an additional company for this existing user. Their profile, password, and previous company assignments remain unchanged."
                actions={
                    <Button asChild variant="outline">
                        <Link href={links.back}>Back to user</Link>
                    </Button>
                }
            >
                <form onSubmit={openConfirmation} className="space-y-6">
                    <AppFormCard>
                        <AppFormSection
                            title="Existing user"
                            description="Name, email, and existing credentials cannot be modified from this screen."
                        >
                            <AppFormGrid cols={2}>
                                <div className="space-y-2">
                                    <Label htmlFor="readonly-name">Name</Label>
                                    <Input
                                        id="readonly-name"
                                        value={targetUser.name}
                                        readOnly
                                        className="bg-muted/40"
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="readonly-email">
                                        Email
                                    </Label>
                                    <Input
                                        id="readonly-email"
                                        type="email"
                                        value={targetUser.email}
                                        readOnly
                                        className="bg-muted/40"
                                    />
                                </div>
                            </AppFormGrid>
                        </AppFormSection>
                    </AppFormCard>

                    <AppFormCard>
                        <AppFormSection
                            title="Previously assigned companies"
                            description="Read-only list of this user's existing company memberships. Existing companies cannot be removed here."
                        >
                            {assignedCompanies.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No existing company assignments.
                                </p>
                            ) : (
                                <div className="grid gap-3 md:grid-cols-2">
                                    {assignedCompanies.map((block) => (
                                        <div
                                            key={block.membership_id}
                                            className="space-y-2 rounded-lg border border-border bg-muted/20 p-3 text-sm"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-medium">
                                                    {block.company.name}
                                                </span>
                                                <WorkspaceStatusBadge
                                                    status={block.status}
                                                />
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                Branches:{' '}
                                                {block.branches.length > 0
                                                    ? block.branches
                                                          .map((b) => b.name)
                                                          .join(', ')
                                                    : '—'}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                Roles:{' '}
                                                {block.roles.length > 0
                                                    ? block.roles
                                                          .map(
                                                              (r) =>
                                                                  `${r.role ?? '—'} (${r.branch ?? '—'})`,
                                                          )
                                                          .join(', ')
                                                    : '—'}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </AppFormSection>
                    </AppFormCard>

                    {companyOptions.length === 0 ? (
                        <AppFormCard>
                            <AppFormSection
                                title="No additional companies available"
                                description="This user is already assigned to all of your active companies."
                            >
                                <Button asChild variant="outline">
                                    <Link href={links.back}>
                                        Return to user profile
                                    </Link>
                                </Button>
                            </AppFormSection>
                        </AppFormCard>
                    ) : (
                        <>
                            <OwnerCompanyAssignmentBlocks
                                companyBlocks={companyBlocks}
                                setCompanyBlocks={setCompanyBlocks}
                                companyOptions={companyOptions}
                                customerRoles={customerRoles}
                                errors={errors}
                            />

                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="submit"
                                    disabled={visit.processing}
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    {visit.processing
                                        ? 'Saving…'
                                        : 'Assign company'}
                                </Button>
                                <Button type="button" variant="outline" asChild>
                                    <Link href={links.back}>Cancel</Link>
                                </Button>
                            </div>
                        </>
                    )}
                </form>
                <OwnerUserAccessConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    mode="assign"
                    name={targetUser.name}
                    email={targetUser.email}
                    access={accessRows}
                    processing={visit.processing}
                    errors={errorMessages(visit.errors)}
                    onConfirm={confirmAssignment}
                />
            </AppFormPage>
        </>
    );
}
