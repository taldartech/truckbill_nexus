import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Copy,
    Download,
    FilePlus2,
    MoreHorizontal,
    Pencil,
    Printer,
    Ruler,
    Star,
    Trash2,
    Upload,
} from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type LayoutRow = {
    id: string;
    name: string;
    document_type: string;
    document_type_label: string;
    paper_size: string | null;
    paper_width_mm: number;
    paper_height_mm: number;
    orientation: string;
    copies_per_sheet: number;
    is_active: boolean;
    provisional: boolean;
    updated_at: string | null;
    applicable_branches: string[];
    is_default: boolean;
    urls: {
        edit: string;
        duplicate: string;
        archive: string;
        assign_default: string;
        export: string;
        test_print: string;
        update: string;
    };
};

type CalibrationRow = {
    id: string;
    name: string;
    printer_label: string | null;
    offset_x_mm: number;
    offset_y_mm: number;
    scale_x: number;
    scale_y: number;
    is_active: boolean;
};

type LayoutJson = Record<string, unknown>;

type Props = {
    company: { id: string; name: string; status: string } | null;
    companyOptions: Array<{ id: string; name: string }>;
    branchOptions: Array<{ id: string; name: string }>;
    layouts: LayoutRow[];
    calibrations: CalibrationRow[];
    filters: {
        q: string;
        branch_id: string;
        document_type: string;
        status: string;
    };
    sampleLayoutJson: LayoutJson | null;
    links: {
        index: string;
        create: string;
        store: string;
        import: string;
        calibration_store: string;
        calibration_destroy: string;
        print_configuration: string;
    };
    canManage: boolean;
};

type FlashPageProps = {
    flash?: { success?: string | null };
};

const PAPER_PRESETS: Record<string, { width: number; height: number }> = {
    A4: { width: 210, height: 297 },
    A5: { width: 148, height: 210 },
};

function orientationFor(width: number, height: number): string {
    return width >= height ? 'landscape' : 'portrait';
}

export default function StationeryLayoutsIndex({
    company,
    companyOptions,
    branchOptions,
    layouts,
    calibrations,
    filters,
    links,
    canManage,
}: Props) {
    const { flash } = usePage<FlashPageProps>().props;
    const importRef = useRef<HTMLInputElement>(null);

    const [search, setSearch] = useState(filters.q);
    const [branchId, setBranchId] = useState(filters.branch_id);
    const [documentType, setDocumentType] = useState(filters.document_type);
    const [statusFilter, setStatusFilter] = useState(filters.status);

    const [newOpen, setNewOpen] = useState(false);
    const [calOpen, setCalOpen] = useState(false);
    const [assignOpen, setAssignOpen] = useState(false);
    const [assignLayout, setAssignLayout] = useState<LayoutRow | null>(null);
    const [assignBranchId, setAssignBranchId] = useState('');

    const [newName, setNewName] = useState('');
    const [newPaperSize, setNewPaperSize] = useState<'A4' | 'A5' | 'custom'>(
        'custom',
    );
    const [newWidth, setNewWidth] = useState('210');
    const [newHeight, setNewHeight] = useState('148');
    const [newCopies, setNewCopies] = useState('2');
    const [newBranchId, setNewBranchId] = useState('');
    const [useSample, setUseSample] = useState(true);

    const [calEditingId, setCalEditingId] = useState<string | null>(null);
    const [calName, setCalName] = useState('');
    const [calPrinter, setCalPrinter] = useState('');
    const [calOx, setCalOx] = useState('0');
    const [calOy, setCalOy] = useState('0');
    const [calSx, setCalSx] = useState('1');
    const [calSy, setCalSy] = useState('1');
    const [calActive, setCalActive] = useState(true);

    const companyComboboxOptions = useMemo(
        () =>
            companyOptions.map((option) => ({
                id: option.id,
                label: option.name,
            })),
        [companyOptions],
    );

    const branchComboboxOptions = useMemo(
        () =>
            branchOptions.map((option) => ({
                id: option.id,
                label: option.name,
            })),
        [branchOptions],
    );

    const applyFilters = (event: React.FormEvent) => {
        event.preventDefault();
        router.get(
            links.index,
            {
                company: company?.id,
                q: search || undefined,
                branch_id: branchId || undefined,
                document_type: documentType || undefined,
                status: statusFilter || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const resetNewForm = () => {
        setNewName('');
        setNewPaperSize('custom');
        setNewWidth('210');
        setNewHeight('148');
        setNewCopies('2');
        setNewBranchId('');
        setUseSample(true);
    };

    const resolvedNewDimensions = (): { width: number; height: number } => {
        if (newPaperSize !== 'custom' && PAPER_PRESETS[newPaperSize]) {
            return PAPER_PRESETS[newPaperSize];
        }

        return {
            width: Number(newWidth) || 210,
            height: Number(newHeight) || 297,
        };
    };

    const submitNewLayout = (event: React.FormEvent) => {
        event.preventDefault();
        if (!company) {
            return;
        }
        const { width, height } = resolvedNewDimensions();
        router.post(links.store, {
            name: newName,
            document_type: 'partload_bilty',
            paper_size: newPaperSize === 'custom' ? 'custom' : newPaperSize,
            paper_width_mm: width,
            paper_height_mm: height,
            copies_per_sheet: Number(newCopies) || 1,
            branch_id: newBranchId || undefined,
            use_sample: useSample,
        });
        setNewOpen(false);
        resetNewForm();
    };

    const resetCalibrationForm = () => {
        setCalEditingId(null);
        setCalName('');
        setCalPrinter('');
        setCalOx('0');
        setCalOy('0');
        setCalSx('1');
        setCalSy('1');
        setCalActive(true);
    };

    const loadCalibrationForEdit = (profile: CalibrationRow) => {
        setCalEditingId(profile.id);
        setCalName(profile.name);
        setCalPrinter(profile.printer_label ?? '');
        setCalOx(String(profile.offset_x_mm));
        setCalOy(String(profile.offset_y_mm));
        setCalSx(String(profile.scale_x));
        setCalSy(String(profile.scale_y));
        setCalActive(profile.is_active);
    };

    const submitCalibration = (event: React.FormEvent) => {
        event.preventDefault();
        if (!company) {
            return;
        }
        router.post(links.calibration_store, {
            id: calEditingId ?? undefined,
            name: calName,
            printer_label: calPrinter || undefined,
            offset_x_mm: Number(calOx),
            offset_y_mm: Number(calOy),
            scale_x: Number(calSx),
            scale_y: Number(calSy),
            is_active: calActive,
        });
        resetCalibrationForm();
    };

    const destroyCalibration = (profileId: string) => {
        if (!company) {
            return;
        }
        if (
            !window.confirm(
                'Delete this calibration profile? Printer offsets will no longer apply.',
            )
        ) {
            return;
        }
        const url = links.calibration_destroy.replace(
            'CALIBRATION_ID',
            profileId,
        );
        router.post(url);
    };

    const columns = useMemo<DataTableColumn<LayoutRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Layout Name',
                priority: 0,
                cell: (row) => (
                    <div className="min-w-0">
                        <div className="font-medium">{row.name}</div>
                        {row.provisional ? (
                            <p className="text-xs text-amber-700">
                                Provisional — measure and test-print before
                                production
                            </p>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'document_type',
                header: 'Document Type',
                priority: 1,
                cell: (row) => row.document_type_label,
            },
            {
                id: 'paper',
                header: 'Paper Size',
                priority: 1,
                className: 'text-xs tabular-nums',
                cell: (row) =>
                    row.paper_size && row.paper_size !== 'custom'
                        ? row.paper_size.toUpperCase()
                        : `${row.paper_width_mm}×${row.paper_height_mm} mm`,
            },
            {
                id: 'copies',
                header: 'Copies',
                priority: 2,
                align: 'center',
                cell: (row) => row.copies_per_sheet,
            },
            {
                id: 'default',
                header: 'Default',
                priority: 2,
                cell: (row) =>
                    row.is_default ? (
                        <Badge variant="secondary">Default</Badge>
                    ) : (
                        '—'
                    ),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => (
                    <Badge variant={row.is_active ? 'default' : 'outline'}>
                        {row.is_active ? 'Active' : 'Inactive'}
                    </Badge>
                ),
            },
        ],
        [],
    );

    return (
        <>
            <Head title="Stationery Layouts" />
            <OwnerPageHeader
                title="Stationery Layouts"
                description="Set up pre-printed forms once — paper, fields, test print — then operators just print."
                badges={
                    company ? (
                        <WorkspaceStatusBadge status={company.status} />
                    ) : undefined
                }
                actions={
                    <div className="flex flex-wrap gap-2">
                        {company && canManage ? (
                            <>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="outline">
                                            Advanced
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem asChild>
                                            <Link
                                                href={links.print_configuration}
                                            >
                                                Standard print configuration
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onClick={() => setCalOpen(true)}
                                        >
                                            <Ruler className="mr-2 size-4" />
                                            Printer calibration profiles
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onClick={() =>
                                                importRef.current?.click()
                                            }
                                        >
                                            <Upload className="mr-2 size-4" />
                                            Import layout
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                                <Button onClick={() => setNewOpen(true)}>
                                    <FilePlus2 className="mr-2 size-4" />
                                    New layout
                                </Button>
                            </>
                        ) : (
                            <Button variant="outline" asChild>
                                <Link href={links.print_configuration}>
                                    Print configuration
                                </Link>
                            </Button>
                        )}
                    </div>
                }
            >
                {flash?.success ? (
                    <p className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                        {flash.success}
                    </p>
                ) : null}

                <input
                    ref={importRef}
                    type="file"
                    accept=".json,application/json,text/plain"
                    className="hidden"
                    onChange={(event) => {
                        const file = event.target.files?.[0];
                        if (!file || !company) {
                            return;
                        }
                        const data = new FormData();
                        data.append('import_file', file);
                        router.post(links.import, data);
                        event.target.value = '';
                    }}
                />

                <form
                    onSubmit={applyFilters}
                    className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_repeat(3,minmax(0,11rem))_auto]"
                >
                    {companyOptions.length > 0 ? (
                        <SearchableCombobox
                            id="company"
                            name="company"
                            label="Company"
                            options={companyComboboxOptions}
                            value={company?.id ?? ''}
                            clearable={false}
                            onValueChange={(id) => {
                                router.get(links.index, {
                                    company: id || undefined,
                                });
                            }}
                        />
                    ) : null}
                    <div className="space-y-2">
                        <Label htmlFor="q">Search layouts</Label>
                        <Input
                            id="q"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Layout name"
                        />
                    </div>
                    {branchOptions.length > 0 ? (
                        <SearchableCombobox
                            id="branch_id"
                            name="branch_id"
                            label="Branch"
                            options={branchComboboxOptions}
                            value={branchId}
                            clearable
                            onValueChange={(id) => setBranchId(id)}
                        />
                    ) : (
                        <div className="space-y-2">
                            <Label htmlFor="branch_id">Branch</Label>
                            <Input id="branch_id" disabled value="—" />
                        </div>
                    )}
                    <div className="space-y-2">
                        <Label htmlFor="document_type">Document type</Label>
                        <select
                            id="document_type"
                            value={documentType}
                            onChange={(event) =>
                                setDocumentType(event.target.value)
                            }
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                        >
                            <option value="">All types</option>
                            <option value="partload_bilty">
                                Partload Bilty
                            </option>
                        </select>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="status">Status</Label>
                        <select
                            id="status"
                            value={statusFilter}
                            onChange={(event) =>
                                setStatusFilter(event.target.value)
                            }
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                        >
                            <option value="">All</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                    <div className="flex items-end">
                        <Button type="submit" variant="secondary">
                            Apply filters
                        </Button>
                    </div>
                </form>

                {!company ? (
                    <p className="text-sm text-muted-foreground">
                        Select a company to view and manage stationery layouts.
                    </p>
                ) : (
                    <ResponsiveDataTable
                        caption="Stationery layouts"
                        columns={columns}
                        rows={layouts}
                        rowKey={(row) => row.id}
                        emptyTitle="No stationery layouts"
                        emptyDescription="Create a layout or import JSON to configure data-only positions for your pre-printed stationery."
                        actions={(row) => (
                            <div className="flex items-center justify-end gap-1">
                                <Button size="sm" variant="outline" asChild>
                                    <Link href={row.urls.edit}>
                                        <Pencil className="mr-1.5 size-3.5" />
                                        Edit layout
                                    </Link>
                                </Button>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            aria-label={`More actions for ${row.name}`}
                                        >
                                            <MoreHorizontal className="size-4" />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem asChild>
                                            <a
                                                href={`${row.urls.test_print}?marks=0`}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <Printer className="mr-2 size-4" />
                                                Preview
                                            </a>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <a
                                                href={`${row.urls.test_print}?marks=1`}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <Printer className="mr-2 size-4" />
                                                Test print (marks)
                                            </a>
                                        </DropdownMenuItem>
                                        {canManage ? (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem
                                                    onClick={() =>
                                                        router.post(
                                                            row.urls.duplicate,
                                                        )
                                                    }
                                                >
                                                    <Copy className="mr-2 size-4" />
                                                    Duplicate
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    onClick={() => {
                                                        setAssignLayout(row);
                                                        setAssignBranchId('');
                                                        setAssignOpen(true);
                                                    }}
                                                >
                                                    <Star className="mr-2 size-4" />
                                                    Set as default
                                                </DropdownMenuItem>
                                                <DropdownMenuItem asChild>
                                                    <a href={row.urls.export}>
                                                        <Download className="mr-2 size-4" />
                                                        Export
                                                    </a>
                                                </DropdownMenuItem>
                                                <DropdownMenuItem
                                                    onClick={() =>
                                                        router.post(
                                                            row.urls.update,
                                                            {
                                                                is_active:
                                                                    !row.is_active,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {row.is_active
                                                        ? 'Deactivate'
                                                        : 'Activate'}
                                                </DropdownMenuItem>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem
                                                    className="text-destructive focus:text-destructive"
                                                    onClick={() => {
                                                        const remark =
                                                            window.prompt(
                                                                'Archive remark (required)',
                                                            );
                                                        if (!remark?.trim()) {
                                                            return;
                                                        }
                                                        router.post(
                                                            row.urls.archive,
                                                            {
                                                                delete_remark:
                                                                    remark.trim(),
                                                            },
                                                        );
                                                    }}
                                                >
                                                    <Trash2 className="mr-2 size-4" />
                                                    Delete (archive)
                                                </DropdownMenuItem>
                                            </>
                                        ) : null}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                        )}
                    />
                )}
            </OwnerPageHeader>

            <Dialog
                open={newOpen}
                onOpenChange={(open) => {
                    setNewOpen(open);
                    if (!open) {
                        resetNewForm();
                    }
                }}
            >
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>New stationery layout</DialogTitle>
                        <DialogDescription>
                            Define paper dimensions and optionally start from
                            the sample Partload Bilty example.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitNewLayout} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="new-name">Layout name</Label>
                            <Input
                                id="new-name"
                                value={newName}
                                onChange={(event) =>
                                    setNewName(event.target.value)
                                }
                                required
                                placeholder="e.g. Head office bilty sheet"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="new-doc">Document type</Label>
                            <select
                                id="new-doc"
                                className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                value="partload_bilty"
                                disabled
                            >
                                <option value="partload_bilty">
                                    Partload Bilty
                                </option>
                            </select>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="new-paper">Paper size</Label>
                                <select
                                    id="new-paper"
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                    value={newPaperSize}
                                    onChange={(event) =>
                                        setNewPaperSize(
                                            event.target
                                                .value as typeof newPaperSize,
                                        )
                                    }
                                >
                                    <option value="A4">A4</option>
                                    <option value="A5">A5</option>
                                    <option value="custom">Custom</option>
                                </select>
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="new-copies">
                                    Copies per sheet
                                </Label>
                                <select
                                    id="new-copies"
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                    value={newCopies}
                                    onChange={(event) =>
                                        setNewCopies(event.target.value)
                                    }
                                >
                                    {[1, 2, 3, 4].map((n) => (
                                        <option key={n} value={String(n)}>
                                            {n}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        {newPaperSize === 'custom' ? (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="new-w">Width (mm)</Label>
                                    <Input
                                        id="new-w"
                                        type="number"
                                        min={50}
                                        max={600}
                                        value={newWidth}
                                        onChange={(event) =>
                                            setNewWidth(event.target.value)
                                        }
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="new-h">Height (mm)</Label>
                                    <Input
                                        id="new-h"
                                        type="number"
                                        min={50}
                                        max={600}
                                        value={newHeight}
                                        onChange={(event) =>
                                            setNewHeight(event.target.value)
                                        }
                                    />
                                </div>
                            </div>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                {resolvedNewDimensions().width}×
                                {resolvedNewDimensions().height} mm (
                                {orientationFor(
                                    resolvedNewDimensions().width,
                                    resolvedNewDimensions().height,
                                )}
                                )
                            </p>
                        )}
                        {branchOptions.length > 0 ? (
                            <SearchableCombobox
                                id="new-branch"
                                name="branch_id"
                                label="Default branch (optional)"
                                options={branchComboboxOptions}
                                value={newBranchId}
                                clearable
                                onValueChange={(id) => setNewBranchId(id)}
                            />
                        ) : null}
                        <label className="flex cursor-pointer items-start gap-2 text-sm">
                            <Checkbox
                                checked={useSample}
                                onCheckedChange={(checked) =>
                                    setUseSample(checked === true)
                                }
                            />
                            <span>
                                Start from sample example (
                                <span className="font-medium">
                                    Sample — Partload Bilty
                                </span>
                                )
                            </span>
                        </label>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setNewOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit">Create layout</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={calOpen}
                onOpenChange={(open) => {
                    setCalOpen(open);
                    if (!open) {
                        resetCalibrationForm();
                    }
                }}
            >
                <DialogContent className="max-w-xl">
                    <DialogHeader>
                        <DialogTitle>Printer calibration</DialogTitle>
                        <DialogDescription>
                            Offsets and scale apply at render time without
                            changing saved field coordinates.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="max-h-48 space-y-2 overflow-y-auto rounded-md border p-2">
                        {calibrations.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No calibration profiles yet.
                            </p>
                        ) : (
                            calibrations.map((profile) => (
                                <div
                                    key={profile.id}
                                    className={cn(
                                        'flex flex-wrap items-center justify-between gap-2 rounded border px-2 py-1.5 text-sm',
                                        calEditingId === profile.id &&
                                            'border-primary bg-muted/40',
                                    )}
                                >
                                    <div className="min-w-0">
                                        <div className="font-medium">
                                            {profile.name}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {profile.printer_label
                                                ? `${profile.printer_label} · `
                                                : null}
                                            ox {profile.offset_x_mm} mm, oy{' '}
                                            {profile.offset_y_mm} mm · scale{' '}
                                            {profile.scale_x}×{profile.scale_y}
                                            {!profile.is_active
                                                ? ' · inactive'
                                                : null}
                                        </div>
                                    </div>
                                    <div className="flex gap-1">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                loadCalibrationForEdit(profile)
                                            }
                                        >
                                            Edit
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            className="text-destructive"
                                            onClick={() =>
                                                destroyCalibration(profile.id)
                                            }
                                        >
                                            Delete
                                        </Button>
                                    </div>
                                </div>
                            ))
                        )}
                    </div>
                    <form onSubmit={submitCalibration} className="space-y-3">
                        <div className="space-y-2">
                            <Label htmlFor="cal-name">Profile name</Label>
                            <Input
                                id="cal-name"
                                value={calName}
                                onChange={(event) =>
                                    setCalName(event.target.value)
                                }
                                required
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="cal-printer">
                                Printer label (optional)
                            </Label>
                            <Input
                                id="cal-printer"
                                value={calPrinter}
                                onChange={(event) =>
                                    setCalPrinter(event.target.value)
                                }
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <div className="space-y-2">
                                <Label htmlFor="cal-ox">Offset X (mm)</Label>
                                <Input
                                    id="cal-ox"
                                    type="number"
                                    step="0.1"
                                    value={calOx}
                                    onChange={(event) =>
                                        setCalOx(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="cal-oy">Offset Y (mm)</Label>
                                <Input
                                    id="cal-oy"
                                    type="number"
                                    step="0.1"
                                    value={calOy}
                                    onChange={(event) =>
                                        setCalOy(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="cal-sx">Scale X</Label>
                                <Input
                                    id="cal-sx"
                                    type="number"
                                    step="0.01"
                                    value={calSx}
                                    onChange={(event) =>
                                        setCalSx(event.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="cal-sy">Scale Y</Label>
                                <Input
                                    id="cal-sy"
                                    type="number"
                                    step="0.01"
                                    value={calSy}
                                    onChange={(event) =>
                                        setCalSy(event.target.value)
                                    }
                                />
                            </div>
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={calActive}
                                onCheckedChange={(checked) =>
                                    setCalActive(checked === true)
                                }
                            />
                            Active profile
                        </label>
                        <DialogFooter>
                            {calEditingId ? (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={resetCalibrationForm}
                                >
                                    Cancel edit
                                </Button>
                            ) : null}
                            <Button type="submit">
                                {calEditingId
                                    ? 'Update profile'
                                    : 'Add profile'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={assignOpen} onOpenChange={setAssignOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Set default layout</DialogTitle>
                        <DialogDescription>
                            {assignLayout
                                ? `Assign “${assignLayout.name}” as the default Partload Bilty stationery layout.`
                                : null}
                        </DialogDescription>
                    </DialogHeader>
                    {branchOptions.length > 0 ? (
                        <SearchableCombobox
                            id="assign-branch"
                            name="branch_id"
                            label="Branch"
                            options={[
                                {
                                    id: '',
                                    label: 'Company default (all branches)',
                                },
                                ...branchComboboxOptions,
                            ]}
                            value={assignBranchId}
                            clearable
                            onValueChange={(id) => setAssignBranchId(id)}
                        />
                    ) : null}
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setAssignOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            onClick={() => {
                                if (!assignLayout) {
                                    return;
                                }
                                router.post(assignLayout.urls.assign_default, {
                                    branch_id: assignBranchId || null,
                                });
                                setAssignOpen(false);
                            }}
                        >
                            Assign default
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
