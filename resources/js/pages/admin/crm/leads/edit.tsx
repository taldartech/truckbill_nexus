import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, Save } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { StateCityFields } from '@/components/geography/state-city-fields';
import { PortalErrorList } from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import { FormSection } from '@/components/form-section';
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
import { MobileNumberInput } from '@/components/ui/mobile-number-input';

type AssignableUser = { id: number; name: string; email: string };

type ProductOption = { value: string; label: string };

type LeadDefaults = {
    id: string;
    contact_name: string;
    email: string | null;
    mobile: string | null;
    company_name: string | null;
    cin: string | null;
    state: string | null;
    city: string | null;
    state_id: string | null;
    city_id: string | null;
    source: string;
    interested_product: string;
    interested_products: string[];
    remarks: string | null;
    assigned_to_user_id: number | null;
};

type TrialSummary = {
    products: string[];
    product_labels: string[];
    starts_at: string | null;
    ends_at: string | null;
    remaining_days: number | null;
    status: string | null;
};

type Props = {
    lead: LeadDefaults;
    sources: string[];
    products: ProductOption[];
    assignable_users?: AssignableUser[];
    can_assign?: boolean;
    active_trial?: boolean;
    trial?: TrialSummary | null;
    product_removal_warnings?: Record<string, string[]>;
    update_url: string;
    show_url: string;
    index_url: string;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const textareaClass =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function sortedCopy(values: string[]): string[] {
    return [...values].sort();
}

function sameProducts(a: string[], b: string[]): boolean {
    const left = sortedCopy(a);
    const right = sortedCopy(b);
    if (left.length !== right.length) {
        return false;
    }
    return left.every((value, index) => value === right[index]);
}

function labelFor(products: ProductOption[], code: string): string {
    return products.find((product) => product.value === code)?.label ?? code;
}

export default function CrmLeadEdit({
    lead,
    sources,
    products,
    assignable_users = [],
    can_assign = false,
    active_trial = false,
    trial = null,
    product_removal_warnings = {},
    update_url,
    show_url,
    index_url,
}: Props) {
    const { errors } = usePage<{
        errors?: Record<string, string>;
    }>().props;

    const formElementRef = useRef<HTMLFormElement | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [pendingProducts, setPendingProducts] = useState<string[]>(
        lead.interested_products,
    );
    const [usageWarnings, setUsageWarnings] = useState<string[]>([]);
    const [saving, setSaving] = useState(false);

    const productDiff = useMemo(() => {
        const previous = lead.interested_products;
        const revised = pendingProducts;
        const added = revised.filter((code) => !previous.includes(code));
        const removed = previous.filter((code) => !revised.includes(code));
        return { previous, revised, added, removed };
    }, [lead.interested_products, pendingProducts]);

    function readSelectedProducts(form: HTMLFormElement): string[] {
        const data = new FormData(form);
        return data
            .getAll('interested_products[]')
            .filter((value): value is string => typeof value === 'string');
    }

    function submitLeadForm(changeReason: string) {
        const form = formElementRef.current;
        if (!form || saving) {
            return;
        }

        const payload = new FormData(form);
        payload.set('_method', 'put');
        payload.set('trial_product_change_reason', changeReason);
        setSaving(true);
        router.post(update_url, payload, {
            forceFormData: true,
            onFinish: () => setSaving(false),
        });
    }

    function handleSaveClick() {
        const form = formElementRef.current;
        if (!form) {
            return;
        }

        const selected = readSelectedProducts(form);
        if (active_trial && !sameProducts(selected, lead.interested_products)) {
            setPendingProducts(selected);
            const warnings = lead.interested_products
                .filter((code) => !selected.includes(code))
                .flatMap((code) => product_removal_warnings[code] ?? []);
            setUsageWarnings([...new Set(warnings)]);
            setConfirmOpen(true);
            return;
        }

        submitLeadForm(reason.trim());
    }

    function confirmAndSubmit() {
        const trimmed = reason.trim();
        if (trimmed === '') {
            return;
        }

        flushSync(() => {
            setReason(trimmed);
        });
        setConfirmOpen(false);
        submitLeadForm(trimmed);
    }

    return (
        <>
            <Head title={`Edit ${lead.contact_name}`} />
            <PageShell
                title="Edit lead"
                actions={
                    <AppIconAction
                        icon={ArrowLeft}
                        label="Back to lead"
                        href={show_url}
                        variant="outline"
                    />
                }
            >
                <PortalErrorList
                    errors={errors}
                    keys={[
                        'email',
                        'mobile',
                        'interested_products',
                        'trial_product_change_reason',
                    ]}
                />

                {active_trial && trial ? (
                    <div className="mb-6 rounded-md border border-border bg-muted/30 p-4 text-sm">
                        <p className="font-medium">Active trial entitlements</p>
                        <dl className="mt-2 grid gap-2 sm:grid-cols-2">
                            <div>
                                <dt className="text-muted-foreground">
                                    Current interested products
                                </dt>
                                <dd>
                                    {lead.interested_products
                                        .map((code) => labelFor(products, code))
                                        .join(', ') || '—'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Active trial products
                                </dt>
                                <dd>
                                    {trial.product_labels.join(', ') || '—'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Trial start
                                </dt>
                                <dd>{trial.starts_at ?? '—'}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Trial expiry
                                </dt>
                                <dd>{trial.ends_at ?? '—'}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Remaining trial days
                                </dt>
                                <dd>
                                    {trial.remaining_days !== null
                                        ? `${trial.remaining_days} day(s)`
                                        : '—'}
                                </dd>
                            </div>
                        </dl>
                        <p className="mt-2 text-xs text-muted-foreground">
                            Changing Interested Products updates this
                            company&apos;s trial modules immediately without
                            restarting or extending the trial.
                        </p>
                    </div>
                ) : null}

                <form
                    ref={formElementRef}
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        handleSaveClick();
                    }}
                >
                    <input
                        type="hidden"
                        name="trial_product_change_reason"
                        value={reason}
                    />
                    <FormSection title="Contact" columns={2}>
                        <div className="space-y-2">
                            <Label htmlFor="contact_name">Contact name</Label>
                            <Input
                                id="contact_name"
                                name="contact_name"
                                required
                                defaultValue={lead.contact_name}
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                name="email"
                                type="email"
                                defaultValue={lead.email ?? ''}
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="mobile">Mobile</Label>
                            <MobileNumberInput
                                id="mobile"
                                name="mobile"
                                defaultValue={lead.mobile ?? ''}
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="company_name">Company name</Label>
                            <Input
                                id="company_name"
                                name="company_name"
                                defaultValue={lead.company_name ?? ''}
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="cin">CIN (optional)</Label>
                            <Input
                                id="cin"
                                name="cin"
                                maxLength={21}
                                defaultValue={lead.cin ?? ''}
                                placeholder="21-character MCA CIN"
                                autoComplete="off"
                            />
                            <p className="text-xs text-muted-foreground">
                                Used for ULIP MCA verification on this lead.
                            </p>
                        </div>
                    </FormSection>

                    <FormSection title="Geography" columns={1}>
                        <StateCityFields
                            valueMode="names"
                            required={false}
                            stateId={lead.state_id ?? ''}
                            cityId={lead.city_id ?? ''}
                            stateName={lead.state ?? ''}
                            cityName={lead.city ?? ''}
                        />
                    </FormSection>

                    <FormSection title="Pipeline" columns={2}>
                        <div className="space-y-2">
                            <Label htmlFor="source">Source</Label>
                            <select
                                id="source"
                                name="source"
                                required
                                className={selectClass}
                                defaultValue={lead.source}
                            >
                                {sources.map((source) => (
                                    <option key={source} value={source}>
                                        {source}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <fieldset className="space-y-2 md:col-span-2">
                            <legend className="text-sm font-medium">
                                Interested products
                            </legend>
                            <p className="text-xs text-muted-foreground">
                                {active_trial
                                    ? 'This selection is the authoritative source of active trial modules. At least one product is required.'
                                    : 'Select one or more products. At least one is required before sending an onboarding invitation.'}
                            </p>
                            <div className="flex flex-wrap gap-4 pt-1">
                                {products.map((product) => (
                                    <label
                                        key={product.value}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <input
                                            type="checkbox"
                                            name="interested_products[]"
                                            value={product.value}
                                            defaultChecked={lead.interested_products.includes(
                                                product.value,
                                            )}
                                            className="size-4 rounded border-input"
                                        />
                                        {product.label}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        {can_assign ? (
                            <div className="space-y-2 md:col-span-2">
                                <Label htmlFor="assigned_to_user_id">
                                    Assign to
                                </Label>
                                <select
                                    id="assigned_to_user_id"
                                    name="assigned_to_user_id"
                                    className={selectClass}
                                    defaultValue={
                                        lead.assigned_to_user_id?.toString() ??
                                        ''
                                    }
                                >
                                    <option value="">Unassigned</option>
                                    {assignable_users.map((user) => (
                                        <option key={user.id} value={user.id}>
                                            {user.name} ({user.email})
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-2 md:col-span-2">
                            <Label htmlFor="remarks">Remarks</Label>
                            <textarea
                                id="remarks"
                                name="remarks"
                                rows={3}
                                className={textareaClass}
                                defaultValue={lead.remarks ?? ''}
                            />
                        </div>
                    </FormSection>

                    <div className="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-4">
                        <Button asChild variant="outline">
                            <Link href={show_url}>Cancel</Link>
                        </Button>
                        <Button asChild variant="ghost">
                            <Link href={index_url}>All leads</Link>
                        </Button>
                        <AppIconAction
                            icon={Save}
                            label="Save lead"
                            type="button"
                            variant="default"
                            size="default"
                            className="gap-2 px-3"
                            loading={saving}
                            disabled={saving}
                            onClick={handleSaveClick}
                        >
                            <span className="text-sm font-medium">Save</span>
                        </AppIconAction>
                    </div>
                </form>
            </PageShell>

            <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Confirm trial product change</DialogTitle>
                        <DialogDescription>
                            Trial expiry stays unchanged. Access updates
                            immediately for the associated trial company.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3 text-sm">
                        <p>
                            <span className="text-muted-foreground">
                                Previously enabled:{' '}
                            </span>
                            {productDiff.previous
                                .map((code) => labelFor(products, code))
                                .join(', ') || 'None'}
                        </p>
                        <p>
                            <span className="text-muted-foreground">
                                Newly added:{' '}
                            </span>
                            {productDiff.added
                                .map((code) => labelFor(products, code))
                                .join(', ') || 'None'}
                        </p>
                        <p>
                            <span className="text-muted-foreground">
                                Removed:{' '}
                            </span>
                            {productDiff.removed
                                .map((code) => labelFor(products, code))
                                .join(', ') || 'None'}
                        </p>
                        <p>
                            <span className="text-muted-foreground">
                                Trial expiry:{' '}
                            </span>
                            {trial?.ends_at ?? 'Unchanged'}
                        </p>
                        {usageWarnings.length > 0 ? (
                            <ul className="list-disc space-y-1 pl-5 text-amber-700 dark:text-amber-400">
                                {usageWarnings.map((warning) => (
                                    <li key={warning}>{warning}</li>
                                ))}
                            </ul>
                        ) : null}
                        <div className="space-y-2">
                            <Label htmlFor="trial_product_change_reason">
                                Reason for entitlement change
                            </Label>
                            <textarea
                                id="trial_product_change_reason"
                                rows={3}
                                className={textareaClass}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                                required
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setConfirmOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            disabled={reason.trim() === ''}
                            onClick={confirmAndSubmit}
                        >
                            Confirm and save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
