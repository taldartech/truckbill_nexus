import { Head, router, useForm } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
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

type Placeholder = { token: string; label: string };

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
        numbering_pattern: string;
        starting_number: number;
        number_of_digits: number;
        next_number: number;
        reset_frequency: string;
        supports_branch_scope: boolean;
        preview_date: string;
        preview: string;
    };
    placeholders: Placeholder[];
    history: HistoryRow[];
    canEdit: boolean;
    urls: { show: string; update: string; settings: string };
    resetFrequencies: Option[];
};

const PLACEHOLDER_TOKENS = [
    'NUMBER',
    'YEAR',
    'YY',
    'FY',
    'FY_FULL',
    'MONTH',
    'BRANCH',
] as const;

function pad(value: number, digits: number): string {
    const raw = String(value);
    if (digits <= 0) {
        return raw;
    }
    return raw.padStart(digits, '0');
}

function branchCode(name: string | null): string {
    if (!name) {
        return '';
    }
    const code = name.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
    return code.slice(0, 6);
}

function dateParts(previewDate: string): {
    year: string;
    yy: string;
    month: string;
    fy: string;
    fyFull: string;
} {
    const [yearText, monthText] = previewDate.split('-');
    const year = Number(yearText);
    const month = Number(monthText);
    const start = month < 4 ? year - 1 : year;
    return {
        year: String(year),
        yy: String(year).slice(-2),
        month: String(month).padStart(2, '0'),
        fy: `${String(start).slice(-2)}-${String(start + 1).slice(-2)}`,
        fyFull: `${start}-${start + 1}`,
    };
}

function previewNumber(input: {
    pattern: string;
    nextNumber: number;
    digits: number;
    branchName: string | null;
    previewDate: string;
}): { number: string; error: string | null } {
    const pattern = input.pattern.trim();
    const tokens = [...pattern.matchAll(/\{([^}]*)\}/g)].map(
        (match) => match[1],
    );
    if (
        pattern === '' ||
        tokens.filter((token) => token === 'NUMBER').length !== 1 ||
        tokens.some(
            (token) =>
                !PLACEHOLDER_TOKENS.includes(
                    token as (typeof PLACEHOLDER_TOKENS)[number],
                ),
        )
    ) {
        return {
            number: '',
            error: 'Enter a valid pattern with exactly one {NUMBER} placeholder.',
        };
    }

    const parts = dateParts(input.previewDate);
    const replacements: Record<string, string> = {
        NUMBER: pad(input.nextNumber, input.digits),
        YEAR: parts.year,
        YY: parts.yy,
        FY: parts.fy,
        FY_FULL: parts.fyFull,
        MONTH: parts.month,
        BRANCH: branchCode(input.branchName),
    };
    if (pattern.includes('{BRANCH}') && replacements.BRANCH === '') {
        return {
            number: '',
            error: 'Select a branch to preview this pattern.',
        };
    }

    return {
        number: pattern.replace(
            /\{([A-Z_]+)\}/g,
            (_, token: string) => replacements[token] ?? '',
        ),
        error: null,
    };
}

export default function DocumentNumberConfiguration({
    company,
    documentTypes,
    branches,
    selected,
    placeholders,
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
        override_branch: selected.branch_id ?? '',
        numbering_scope: selected.numbering_scope,
        numbering_pattern: selected.numbering_pattern,
        starting_number: selected.starting_number,
        number_of_digits: selected.number_of_digits,
        next_number: selected.next_number,
        reset_frequency: selected.reset_frequency,
        remark: '',
    });
    const [confirming, setConfirming] = useState(false);
    const [previewDate, setPreviewDate] = useState(selected.preview_date);
    const patternRef = useRef<HTMLInputElement>(null);

    const selectedBranchName =
        branches.find(
            (branch) =>
                branch.id === (form.data.override_branch || selected.branch_id),
        )?.name ??
        branches[0]?.name ??
        null;
    const branchWiseCompanyDefault =
        form.data.numbering_scope === 'branch' &&
        form.data.override_branch === '';
    const canEditNextNumber = canEdit && !branchWiseCompanyDefault;

    const livePreview = useMemo(
        () =>
            previewNumber({
                pattern: form.data.numbering_pattern,
                nextNumber: Number(form.data.next_number) || 1,
                digits: Number(form.data.number_of_digits) || 0,
                branchName: selectedBranchName,
                previewDate,
            }),
        [form.data, previewDate, selectedBranchName],
    );

    const reload = (documentType: string, branchId: string) => {
        router.get(
            urls.show,
            {
                document_type: documentType,
                override_branch: branchId || undefined,
            },
            { preserveState: false },
        );
    };

    const insertPlaceholder = (token: string) => {
        const input = patternRef.current;
        const pattern = form.data.numbering_pattern;
        const start = input?.selectionStart ?? pattern.length;
        const end = input?.selectionEnd ?? start;
        const next = `${pattern.slice(0, start)}${token}${pattern.slice(end)}`;
        form.setData('numbering_pattern', next);
        requestAnimationFrame(() => {
            input?.focus();
            const caret = start + token.length;
            input?.setSelectionRange(caret, caret);
        });
    };

    return (
        <>
            <Head title={`Document Number Configuration · ${company.name}`} />
            <OwnerPageHeader
                title="Document Number Configuration"
                description="Define a numbering pattern for future documents. Changes apply to future documents only."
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
                            <SearchableCombobox
                                id="document_type"
                                name="document_type"
                                label="Document Type"
                                options={typeOptions}
                                value={form.data.document_type}
                                onValueChange={(value) =>
                                    reload(
                                        value || selected.document_type,
                                        form.data.override_branch,
                                    )
                                }
                                placeholder="Select document type"
                                clearable={false}
                            />
                            <SearchableCombobox
                                id="override_branch"
                                name="override_branch"
                                label="Company default or branch override"
                                options={branchOptions}
                                value={form.data.override_branch}
                                onValueChange={(value) =>
                                    reload(form.data.document_type, value)
                                }
                                placeholder="Company default"
                            />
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
                            <div className="space-y-1.5 md:col-span-2">
                                <Label htmlFor="numbering_pattern">
                                    Numbering Pattern
                                </Label>
                                <Input
                                    id="numbering_pattern"
                                    ref={patternRef}
                                    value={form.data.numbering_pattern}
                                    disabled={!canEdit}
                                    onChange={(event) =>
                                        form.setData(
                                            'numbering_pattern',
                                            event.target.value,
                                        )
                                    }
                                />
                                <div className="flex flex-wrap gap-2">
                                    {placeholders.map((placeholder) => (
                                        <Button
                                            key={placeholder.token}
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            disabled={!canEdit}
                                            onClick={() =>
                                                insertPlaceholder(
                                                    placeholder.token,
                                                )
                                            }
                                        >
                                            {placeholder.token}
                                        </Button>
                                    ))}
                                </div>
                                <InputError
                                    message={form.errors.numbering_pattern}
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
                                <Label htmlFor="preview_date">
                                    Preview document date
                                </Label>
                                <Input
                                    id="preview_date"
                                    type="date"
                                    value={previewDate}
                                    onChange={(event) =>
                                        setPreviewDate(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1.5 md:col-span-2">
                                <Label htmlFor="remark">Edit Remark</Label>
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
                            <h2 className="font-medium">Live preview</h2>
                            <p className="mt-3 font-mono text-2xl break-all">
                                {livePreview.error ? '—' : livePreview.number}
                            </p>
                            {livePreview.error ? (
                                <p className="mt-2 text-sm text-destructive">
                                    {livePreview.error}
                                </p>
                            ) : (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Preview does not reserve a number. The final
                                    number is allocated when the document is
                                    created.
                                </p>
                            )}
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
                                Future documents will use{' '}
                                {livePreview.number || 'the configured pattern'}
                                . Existing document numbers stay unchanged.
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
