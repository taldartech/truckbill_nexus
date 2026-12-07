import { Head, Link, router, usePage } from '@inertiajs/react';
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
import InputError from '@/components/input-error';
import {
    type CompanyBlock,
    type CompanyOption,
    initialCompanyBlocks,
    OwnerCompanyAssignmentBlocks,
    type RoleOption,
} from '@/components/owner/owner-company-assignment-blocks';
import { OwnerUserAccessConfirmationDialog } from '@/components/owner/owner-user-access-confirmation-dialog';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    preselectedCompanyId: string | null;
    companyOptions: CompanyOption[];
    customerRoles: RoleOption[];
    passwordRules: string;
    links: {
        index: string;
        store: string;
        create?: string;
    };
};

type PageErrors = {
    errors?: Record<string, string>;
};

export default function OwnerUsersCreate({
    preselectedCompanyId,
    companyOptions,
    customerRoles,
    passwordRules,
    links,
}: Props) {
    const { errors } = usePage<PageErrors>().props;
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [passwordConfirmation, setPasswordConfirmation] = useState('');
    const [clientErrors, setClientErrors] = useState<{
        name?: string;
        password?: string;
        password_confirmation?: string;
    }>({});
    const [companyBlocks, setCompanyBlocks] = useState<CompanyBlock[]>(() =>
        initialCompanyBlocks(preselectedCompanyId, customerRoles),
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const visit = useConfirmationVisit();

    const companyById = useMemo(
        () => new Map(companyOptions.map((row) => [row.id, row])),
        [companyOptions],
    );

    const handleSingleCompanyChange = (companyId: string) => {
        if (links.create) {
            router.get(
                links.create,
                { company: companyId },
                { preserveState: true, preserveScroll: true, replace: true },
            );
        }
    };

    const openConfirmation = (event: React.FormEvent) => {
        event.preventDefault();
        visit.clearErrors();

        const nextErrors: {
            name?: string;
            password?: string;
            password_confirmation?: string;
        } = {};

        if (name.trim() === '') {
            nextErrors.name = 'Name is required.';
        }

        if (password === '') {
            nextErrors.password = 'Password is required.';
        }

        if (passwordConfirmation === '') {
            nextErrors.password_confirmation =
                'Password confirmation is required.';
        } else if (password !== passwordConfirmation) {
            nextErrors.password_confirmation =
                'Password confirmation does not match.';
        }

        if (Object.keys(nextErrors).length > 0) {
            setClientErrors(nextErrors);
            return;
        }

        setClientErrors({});
        setConfirmOpen(true);
    };

    const confirmAccess = () => {
        visit.submit(
            'post',
            links.store,
            {
                name: name.trim(),
                email: email.trim(),
                password,
                password_confirmation: passwordConfirmation,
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
            <Head title="Owner · Add user" />
            <AppFormPage
                title="Add user"
                description="Create a new Customer user with a direct password and explicit branch/role access."
                actions={
                    <Button asChild variant="outline">
                        <Link href={links.index}>Back to users</Link>
                    </Button>
                }
            >
                <form onSubmit={openConfirmation} className="space-y-6">
                    <AppFormCard>
                        <AppFormSection
                            title="Identity"
                            description="Set the user's password directly and share credentials manually. No automated email or invitation is sent."
                        >
                            <AppFormGrid cols={2}>
                                <div className="space-y-2">
                                    <Label htmlFor="name" required>
                                        Name
                                    </Label>
                                    <Input
                                        id="name"
                                        value={name}
                                        onChange={(e) => {
                                            setName(e.target.value);
                                            setClientErrors((prev) => ({
                                                ...prev,
                                                name: undefined,
                                            }));
                                        }}
                                        required
                                        autoComplete="name"
                                    />
                                    <InputError
                                        message={
                                            clientErrors.name ?? errors?.name
                                        }
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="email" required>
                                        Email
                                    </Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        value={email}
                                        onChange={(e) =>
                                            setEmail(e.target.value)
                                        }
                                        required
                                        autoComplete="email"
                                    />
                                    <InputError message={errors?.email} />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="password" required>
                                        Password
                                    </Label>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        value={password}
                                        onChange={(e) => {
                                            setPassword(e.target.value);
                                            setClientErrors((prev) => ({
                                                ...prev,
                                                password: undefined,
                                                password_confirmation:
                                                    undefined,
                                            }));
                                        }}
                                        required
                                        autoComplete="new-password"
                                    />
                                    <InputError
                                        message={
                                            clientErrors.password ??
                                            errors?.password
                                        }
                                    />
                                    {passwordRules ? (
                                        <p className="text-xs text-muted-foreground">
                                            {passwordRules}
                                        </p>
                                    ) : null}
                                </div>
                                <div className="space-y-2">
                                    <Label
                                        htmlFor="password_confirmation"
                                        required
                                    >
                                        Confirm password
                                    </Label>
                                    <PasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        value={passwordConfirmation}
                                        onChange={(e) => {
                                            setPasswordConfirmation(
                                                e.target.value,
                                            );
                                            setClientErrors((prev) => ({
                                                ...prev,
                                                password_confirmation:
                                                    undefined,
                                            }));
                                        }}
                                        required
                                        autoComplete="new-password"
                                    />
                                    <InputError
                                        message={
                                            clientErrors.password_confirmation ??
                                            errors?.password_confirmation
                                        }
                                    />
                                </div>
                            </AppFormGrid>
                        </AppFormSection>
                    </AppFormCard>

                    <OwnerCompanyAssignmentBlocks
                        companyBlocks={companyBlocks}
                        setCompanyBlocks={setCompanyBlocks}
                        companyOptions={companyOptions}
                        customerRoles={customerRoles}
                        errors={errors}
                        onSingleCompanyChange={handleSingleCompanyChange}
                    />

                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            disabled={visit.processing}
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        >
                            {visit.processing ? 'Saving…' : 'Create user'}
                        </Button>
                        <Button type="button" variant="outline" asChild>
                            <Link href={links.index}>Cancel</Link>
                        </Button>
                    </div>
                </form>
                <OwnerUserAccessConfirmationDialog
                    open={confirmOpen}
                    onOpenChange={setConfirmOpen}
                    mode="create"
                    name={name.trim()}
                    email={email.trim()}
                    access={accessRows}
                    processing={visit.processing}
                    errors={errorMessages(visit.errors)}
                    onConfirm={confirmAccess}
                />
            </AppFormPage>
        </>
    );
}
