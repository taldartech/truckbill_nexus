import { Head, router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import InputError from '@/components/input-error';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Option = { value: string; label: string; supports_branch_scope?: boolean };

type HistoryRow = {
    id: string;
    remark: string;
    changed_at: string | null;
    previous_next_value: number | null;
    new_next_value: number | null;
    branch_id: string | null;
};

type Props = {
    company: { id: string; name: string };
    documentTypes: Option[];
    branches: Array<{ id: string; name: string }>;
    selected: {
        document_type: string;
        branch_id: string | null;
        configured: boolean;
        using_company_default: boolean;
        numbering_scope: string;
        prefix: string;
        suffix: string;
        starting_number: number;
        number_of_digits: number;
        next_number: number;
        reset_frequency: string;
        include_financial_year: boolean;
        include_branch_code: boolean;
        supports_branch_scope: boolean;
        preview: string;
    };
    history: HistoryRow[];
    canEdit: boolean;
    urls: { show: string; update: string; settings: string };
    resetFrequencies: Option[];
};

function pad(value: number, digits: number): string {
    const raw = String(value);
    if (digits <= 0) {
        return raw;
    }
    return raw.padStart(digits, '0');
}

function previewNumber(input: {
    prefix: string;
    suffix: string;
    nextNumber: number;
    digits: number;
    includeFinancialYear: boolean;
    includeBranchCode: boolean;
    branchName: string | null;
}): string {
    const prefix = input.prefix.trim();
    const separator = prefix.includes('/') ? '/' : '-';
    const segments: string[] = [];
    if (input.includeBranchCode && input.branchName) {
        const code = input.branchName
            .replace(/[^A-Za-z0-9]/g, '')
            .toUpperCase();
        if (code !== '') {
            segments.push(code.slice(0, 6));
        }
    }
    if (prefix !== '') {
        segments.push(prefix.replace(/[-/]+$/, ''));
    }
    if (input.includeFinancialYear) {
        const now = new Date();
        const year = now.getFullYear();
        const start = now.getMonth() < 3 ? year - 1 : year;
        segments.push(
            `${String(start).slice(-2)}-${String(start + 1).slice(-2)}`,
        );
    }
    segments.push(pad(input.nextNumber, input.digits));
    return segments.join(separator) + input.suffix;
}

export default function DocumentNumberConfiguration({
    company,
    documentTypes,
    branches,
    selected,
    history,
    canEdit,
    urls,
    resetFrequencies,
}: Props) {
    const typeOptions: ComboboxOption[] = documentTypes.map((type) => ({
        id: type.value,
        label: type.label,
    }));
    const branchOptions: ComboboxOption[] = [
        { id: '', label: 'Company default' },
        ...branches.map((branch) => ({ id: branch.id, label: branch.name })),
    ];

    const form = useForm({
        document_type: selected.document_type,
        branch_id: selected.branch_id ?? '',
        numbering_scope: selected.numbering_scope,
        prefix: selected.prefix,
        suffix: selected.suffix,
        starting_number: selected.starting_number,
        number_of_digits: selected.number_of_digits,
        next_number: selected.next_number,
        reset_frequency: selected.reset_frequency,
        include_financial_year: selected.include_financial_year,
        include_branch_code: selected.include_branch_code,
        remark: '',
    });
    const [confirming, setConfirming] = useState(false);

    const selectedBranchName =
        branches.find(
            (branch) =>
                branch.id === (form.data.branch_id || selected.branch_id),
        )?.name ??
        branches[0]?.name ??
        null;
    const branchWiseCompanyDefault =
        form.data.numbering_scope === 'branch' && form.data.branch_id === '';
    const canEditNextNumber = canEdit && !branchWiseCompanyDefault;

    const livePreview = useMemo(
        () =>
            previewNumber({
                prefix: form.data.prefix,
                suffix: form.data.suffix,
                nextNumber: Number(form.data.next_number) || 1,
                digits: Number(form.data.number_of_digits) || 0,
                includeFinancialYear: form.data.include_financial_year,
                includeBranchCode: form.data.include_branch_code,
                branchName: selectedBranchName,
            }),
        [form.data, selectedBranchName],
    );

    const reload = (documentType: string, branchId: string) => {
        router.get(
            urls.show,
            {
                document_type: documentType,
                branch_id: branchId || undefined,
            },
            { preserveState: false },
        );
    };

    return (
        <>
            <Head title={`Document Number Configuration · ${company.name}`} />
            <OwnerPageHeader
                title="Document Number Configuration"
                description="Configure automatic numbering for operational and accounting documents. Changes apply to future documents only."
                breadcrumbs={[
                    { label: 'Company Settings', href: urls.settings },
                    { label: 'Document Number Configuration' },
                ]}
            >
                <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <form
                        className="space-y-4 rounded-xl border bg-card p-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            setConfirming(true);
                        }}
                    >
                        <div className="grid gap-4 md:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label>Document Type</Label>
                                <SearchableCombobox
                                    id="document_type"
                                    name="document_type"
                                    label="Document Type"
                                    options={typeOptions}
                                    value={form.data.document_type}
                                    onValueChange={(value) =>
                                        reload(
                                            value || selected.document_type,
                                            form.data.branch_id,
                                        )
                                    }
                                    placeholder="Select document type"
                                    clearable={false}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label>
                                    Company default or branch override
                                </Label>
                                <SearchableCombobox
                                    id="branch_id"
                                    name="branch_id"
                                    label="Company default or branch override"
                                    options={branchOptions}
                                    value={form.data.branch_id}
                                    onValueChange={(value) =>
                                        reload(form.data.document_type, value)
                                    }
                                    placeholder="Company default"
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="numbering_scope">
                                    Numbering Scope
                                </Label>
                                <select
                                    id="numbering_scope"
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={form.data.numbering_scope}
                                    disabled={
                                        !canEdit ||
                                        !selected.supports_branch_scope
                                    }
                                    onChange={(event) =>
                                        form.setData(
                                            'numbering_scope',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="company">
                                        Company-wise
                                    </option>
                                    {selected.supports_branch_scope ? (
                                        <option value="branch">
                                            Branch-wise
                                        </option>
                                    ) : null}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="reset_frequency">
                                    Reset Frequency
                                </Label>
                                <select
                                    id="reset_frequency"
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={form.data.reset_frequency}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'reset_frequency',
                                            event.target.value,
                                        )
                                    }
                                >
                                    {resetFrequencies.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="prefix">Prefix</Label>
                                <Input
                                    id="prefix"
                                    value={form.data.prefix}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'prefix',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={form.errors.prefix} />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="suffix">Suffix</Label>
                                <Input
                                    id="suffix"
                                    value={form.data.suffix}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'suffix',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="starting_number">
                                    Starting Number
                                </Label>
                                <Input
                                    id="starting_number"
                                    type="number"
                                    min={1}
                                    value={form.data.starting_number}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'starting_number',
                                            Number(event.target.value),
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="number_of_digits">
                                    Number of Digits
                                </Label>
                                <Input
                                    id="number_of_digits"
                                    type="number"
                                    min={0}
                                    max={12}
                                    value={form.data.number_of_digits}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'number_of_digits',
                                            Number(event.target.value),
                                        )
                                    }
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="next_number">Next Number</Label>
                                <Input
                                    id="next_number"
                                    type="number"
                                    min={1}
                                    value={form.data.next_number}
                                    disabled={!canEditNextNumber}
                                    onChange={(event) =>
                                        form.setData(
                                            'next_number',
                                            Number(event.target.value),
                                        )
                                    }
                                />
                                {branchWiseCompanyDefault ? (
                                    <p className="text-xs text-muted-foreground">
                                        Select a branch override to change that
                                        branch’s next number.
                                    </p>
                                ) : null}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="include_financial_year">
                                    Include Financial Year
                                </Label>
                                <select
                                    id="include_financial_year"
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={
                                        form.data.include_financial_year
                                            ? '1'
                                            : '0'
                                    }
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'include_financial_year',
                                            event.target.value === '1',
                                        )
                                    }
                                >
                                    <option value="0">No</option>
                                    <option value="1">Yes</option>
                                </select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="include_branch_code">
                                    Include Branch Code
                                </Label>
                                <select
                                    id="include_branch_code"
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    value={
                                        form.data.include_branch_code
                                            ? '1'
                                            : '0'
                                    }
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'include_branch_code',
                                            event.target.value === '1',
                                        )
                                    }
                                >
                                    <option value="0">No</option>
                                    <option value="1">Yes</option>
                                </select>
                            </div>
                            <div className="space-y-1.5 md:col-span-2">
                                <Label htmlFor="remark">Edit remark</Label>
                                <Input
                                    id="remark"
                                    value={form.data.remark}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'remark',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={form.errors.remark} />
                            </div>
                        </div>

                        <p className="text-sm text-muted-foreground">
                            {selected.configured
                                ? selected.using_company_default
                                    ? 'This branch currently uses the company default.'
                                    : 'A saved configuration is active for this selection.'
                                : 'No configuration has been saved yet. Current numbering stays unchanged until you save.'}
                        </p>

                        {canEdit ? (
                            <Button type="submit" disabled={form.processing}>
                                Save configuration
                            </Button>
                        ) : null}
                    </form>

                    <aside className="space-y-4">
                        <div className="rounded-xl border bg-card p-4">
                            <h2 className="font-medium">Preview</h2>
                            <p className="mt-2 font-mono text-lg">
                                {livePreview}
                            </p>
                            <p className="mt-2 text-xs text-muted-foreground">
                                Preview does not reserve a number. The final
                                number is allocated when the document is
                                created.
                            </p>
                        </div>
                        <div className="rounded-xl border bg-card p-4">
                            <h2 className="font-medium">Change history</h2>
                            {history.length === 0 ? (
                                <p className="mt-2 text-sm text-muted-foreground">
                                    No configuration changes yet.
                                </p>
                            ) : (
                                <ul className="mt-2 space-y-2 text-sm">
                                    {history.map((row) => (
                                        <li key={row.id}>
                                            <div>{row.remark}</div>
                                            <div className="text-xs text-muted-foreground">
                                                Next{' '}
                                                {row.previous_next_value ?? '—'}{' '}
                                                → {row.new_next_value ?? '—'}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </aside>
                </div>

                {confirming ? (
                    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                        <div className="w-full max-w-md rounded-xl border bg-card p-4 shadow-lg">
                            <h2 className="font-medium">
                                Save numbering configuration?
                            </h2>
                            <p className="mt-2 text-sm text-muted-foreground">
                                Future documents will use {livePreview}.
                                Existing document numbers stay unchanged.
                            </p>
                            <div className="mt-4 flex justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => setConfirming(false)}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    disabled={form.processing}
                                    onClick={() => {
                                        form.post(urls.update, {
                                            onFinish: () =>
                                                setConfirming(false),
                                        });
                                    }}
                                >
                                    Confirm save
                                </Button>
                            </div>
                        </div>
                    </div>
                ) : null}
            </OwnerPageHeader>
        </>
    );
}
