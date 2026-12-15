import { Head, Link, router } from '@inertiajs/react';
import { useCallback, useMemo, useState } from 'react';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type FieldMeta = {
    label: string;
    group: string;
    value_type: string;
    unit?: string;
};

type LayoutField = {
    id: string;
    field_key: string;
    copy_key: string;
    x_mm: number;
    y_mm: number;
    width_mm: number;
    height_mm: number;
    font_family?: string;
    font_size_pt: number;
    font_weight: 'normal' | 'bold';
    align: 'left' | 'center' | 'right';
    valign?: 'top' | 'middle' | 'bottom';
    wrap: boolean;
    overflow: 'wrap' | 'shrink' | 'warn';
    visible: boolean;
};

type CopyLayout = {
    key: string;
    name: string;
    offset_x_mm: number;
    offset_y_mm: number;
    width_mm: number;
    height_mm: number;
};

type LayoutJson = {
    schema_version: number;
    paper: {
        size: string;
        width_mm: number;
        height_mm: number;
        orientation: 'portrait' | 'landscape';
    };
    copies: CopyLayout[];
    fields: LayoutField[];
    regions: Array<Record<string, unknown>>;
    reference: {
        opacity: number;
        rotation_deg: number;
        crop: unknown;
    };
    provisional?: boolean;
    provisional_note?: string;
};

type Props = {
    mode: 'create' | 'edit';
    company: { id: string; name: string; status: string };
    layout: {
        id: string;
        name: string;
        document_type: string;
        paper_size: string | null;
        paper_width_mm: number;
        paper_height_mm: number;
        orientation: string;
        is_active: boolean;
        layout_json: LayoutJson;
        reference_background_file_id: string | null;
        provisional: boolean;
    } | null;
    fieldCatalog: Record<string, FieldMeta>;
    sampleValues: {
        values: Record<string, string>;
        goods_rows: Array<Record<string, string>>;
        charge_rows: Array<{ particular: string; amount: string }>;
    };
    branchOptions: Array<{ id: string; name: string }>;
    links: Record<string, string>;
    canManage: boolean;
    provisionalTirupatiLayout: LayoutJson | null;
};

const MM_PX = 3.2;

function emptyLayout(width = 210, height = 148): LayoutJson {
    return {
        schema_version: 1,
        paper: {
            size: 'custom',
            width_mm: width,
            height_mm: height,
            orientation: width >= height ? 'landscape' : 'portrait',
        },
        copies: [
            {
                key: 'copy_1',
                name: 'Copy 1',
                offset_x_mm: 0,
                offset_y_mm: 0,
                width_mm: width,
                height_mm: height,
            },
        ],
        fields: [],
        regions: [],
        reference: { opacity: 0.35, rotation_deg: 0, crop: null },
    };
}

export default function StationeryLayoutDesigner({
    mode,
    company,
    layout,
    fieldCatalog,
    sampleValues,
    branchOptions,
    links,
    canManage,
    provisionalTirupatiLayout,
}: Props) {
    const initialLayout =
        layout?.layout_json ?? provisionalTirupatiLayout ?? emptyLayout();
    const [name, setName] = useState(
        layout?.name ??
            (provisionalTirupatiLayout
                ? 'Tirupati Road Lines — Partload Bilty'
                : 'New stationery layout'),
    );
    const [layoutJson, setLayoutJson] = useState<LayoutJson>(initialLayout);
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [activeCopy, setActiveCopy] = useState(
        initialLayout.copies[0]?.key ?? 'copy_1',
    );
    const [zoom, setZoom] = useState(1);
    const [snap, setSnap] = useState(true);
    const [showSample, setShowSample] = useState(true);
    const [history, setHistory] = useState<LayoutJson[]>([initialLayout]);
    const [historyIndex, setHistoryIndex] = useState(0);
    const [branchId, setBranchId] = useState('');
    const [dragKey, setDragKey] = useState<string | null>(null);

    const pushHistory = useCallback(
        (next: LayoutJson) => {
            setLayoutJson(next);
            setHistory((prev) => {
                const trimmed = prev.slice(0, historyIndex + 1);
                return [...trimmed, next].slice(-40);
            });
            setHistoryIndex((idx) => Math.min(idx + 1, 39));
        },
        [historyIndex],
    );

    const undo = () => {
        if (historyIndex <= 0) {
            return;
        }
        const nextIndex = historyIndex - 1;
        setHistoryIndex(nextIndex);
        setLayoutJson(history[nextIndex]);
    };

    const redo = () => {
        if (historyIndex >= history.length - 1) {
            return;
        }
        const nextIndex = historyIndex + 1;
        setHistoryIndex(nextIndex);
        setLayoutJson(history[nextIndex]);
    };

    const selected = useMemo(
        () =>
            layoutJson.fields.filter((field) => selectedIds.includes(field.id)),
        [layoutJson.fields, selectedIds],
    );

    const groupedFields = useMemo(() => {
        const groups: Record<string, Array<[string, FieldMeta]>> = {};
        Object.entries(fieldCatalog).forEach(([key, meta]) => {
            groups[meta.group] ??= [];
            groups[meta.group].push([key, meta]);
        });
        return groups;
    }, [fieldCatalog]);

    const addField = (fieldKey: string, xMm: number, yMm: number) => {
        const id = `f_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`;
        const field: LayoutField = {
            id,
            field_key: fieldKey,
            copy_key: activeCopy,
            x_mm: snap ? Math.round(xMm) : Number(xMm.toFixed(2)),
            y_mm: snap ? Math.round(yMm) : Number(yMm.toFixed(2)),
            width_mm: 40,
            height_mm: 5,
            font_family: 'FreeSans',
            font_size_pt: 9,
            font_weight: 'normal',
            align: 'left',
            valign: 'middle',
            wrap: false,
            overflow: 'warn',
            visible: true,
        };
        pushHistory({
            ...layoutJson,
            fields: [...layoutJson.fields, field],
        });
        setSelectedIds([id]);
    };

    const updateSelected = (patch: Partial<LayoutField>) => {
        if (selectedIds.length === 0) {
            return;
        }
        pushHistory({
            ...layoutJson,
            fields: layoutJson.fields.map((field) =>
                selectedIds.includes(field.id) ? { ...field, ...patch } : field,
            ),
        });
    };

    const removeSelected = () => {
        pushHistory({
            ...layoutJson,
            fields: layoutJson.fields.filter(
                (field) => !selectedIds.includes(field.id),
            ),
        });
        setSelectedIds([]);
    };

    const duplicateSelected = () => {
        const clones = selected.map((field) => ({
            ...field,
            id: `f_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
            x_mm: field.x_mm + 2,
            y_mm: field.y_mm + 2,
        }));
        pushHistory({
            ...layoutJson,
            fields: [...layoutJson.fields, ...clones],
        });
        setSelectedIds(clones.map((field) => field.id));
    };

    const duplicateCopyLayout = () => {
        const source = layoutJson.copies.find(
            (copy) => copy.key === activeCopy,
        );
        if (!source) {
            return;
        }
        const nextKey = `copy_${layoutJson.copies.length + 1}`;
        const clonedFields = layoutJson.fields
            .filter((field) => field.copy_key === activeCopy)
            .map((field) => ({
                ...field,
                id: `f_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
                copy_key: nextKey,
            }));
        const clonedRegions = layoutJson.regions
            .filter((region) => region.copy_key === activeCopy)
            .map((region) => ({
                ...region,
                id: `${typeof region.id === 'string' ? region.id : 'region'}_${nextKey}`,
                copy_key: nextKey,
            }));
        pushHistory({
            ...layoutJson,
            copies: [
                ...layoutJson.copies,
                {
                    ...source,
                    key: nextKey,
                    name: `${source.name} (copy)`,
                    offset_y_mm: source.offset_y_mm + source.height_mm,
                },
            ],
            fields: [...layoutJson.fields, ...clonedFields],
            regions: [...layoutJson.regions, ...clonedRegions],
        });
        setActiveCopy(nextKey);
    };

    const save = () => {
        const payload = {
            name,
            document_type: 'partload_bilty',
            paper_size: layoutJson.paper.size,
            paper_width_mm: layoutJson.paper.width_mm,
            paper_height_mm: layoutJson.paper.height_mm,
            is_active: true,
            layout_json: layoutJson,
        };
        if (mode === 'create') {
            router.post(links.store, payload);
            return;
        }
        router.post(links.update, payload);
    };

    const paperStyle = {
        width: layoutJson.paper.width_mm * MM_PX * zoom,
        height: layoutJson.paper.height_mm * MM_PX * zoom,
    };

    return (
        <>
            <Head title={mode === 'create' ? 'New stationery layout' : name} />
            <div className="flex h-[calc(100vh-2rem)] flex-col gap-3 p-4">
                <OwnerPageHeader
                    title={name}
                    description={`${company.name} · millimetre-accurate data-only designer`}
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <Link href={links.index}>Back</Link>
                            </Button>
                            <Button
                                variant="outline"
                                onClick={undo}
                                disabled={historyIndex <= 0}
                            >
                                Undo
                            </Button>
                            <Button
                                variant="outline"
                                onClick={redo}
                                disabled={historyIndex >= history.length - 1}
                            >
                                Redo
                            </Button>
                            {links.test_print ? (
                                <Button variant="outline" asChild>
                                    <a
                                        href={`${links.test_print}?marks=1`}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Test print
                                    </a>
                                </Button>
                            ) : null}
                            {canManage ? (
                                <Button onClick={save}>Save layout</Button>
                            ) : null}
                        </div>
                    }
                />

                {layoutJson.provisional ? (
                    <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        {layoutJson.provisional_note ??
                            'Provisional coordinates — measure physical stationery and test-print before production.'}
                    </p>
                ) : null}

                <div className="grid min-h-0 flex-1 grid-cols-[240px_minmax(0,1fr)_280px] gap-3">
                    <aside className="overflow-auto rounded-md border bg-card p-3">
                        <h2 className="mb-2 text-sm font-semibold">
                            Available fields
                        </h2>
                        {Object.entries(groupedFields).map(
                            ([group, entries]) => (
                                <div key={group} className="mb-3">
                                    <div className="mb-1 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                        {group}
                                    </div>
                                    <div className="space-y-1">
                                        {entries.map(([key, meta]) => (
                                            <button
                                                key={key}
                                                type="button"
                                                draggable
                                                onDragStart={() =>
                                                    setDragKey(key)
                                                }
                                                onDragEnd={() =>
                                                    setDragKey(null)
                                                }
                                                onClick={() =>
                                                    addField(
                                                        key,
                                                        20,
                                                        20 +
                                                            layoutJson.fields
                                                                .length *
                                                                2,
                                                    )
                                                }
                                                className="block w-full rounded border border-transparent px-2 py-1 text-left text-xs hover:border-border hover:bg-muted"
                                            >
                                                {meta.label}
                                                {meta.unit
                                                    ? ` (${meta.unit})`
                                                    : ''}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            ),
                        )}
                    </aside>

                    <section className="flex min-h-0 flex-col gap-2 overflow-hidden rounded-md border bg-muted/20 p-3">
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <Label htmlFor="layout-name">Name</Label>
                            <input
                                id="layout-name"
                                className="h-8 min-w-64 rounded-md border border-input bg-background px-2"
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                            />
                            <Label htmlFor="copy">Copy</Label>
                            <select
                                id="copy"
                                className="h-8 rounded-md border border-input bg-background px-2"
                                value={activeCopy}
                                onChange={(event) =>
                                    setActiveCopy(event.target.value)
                                }
                            >
                                {layoutJson.copies.map((copy) => (
                                    <option key={copy.key} value={copy.key}>
                                        {copy.name}
                                    </option>
                                ))}
                            </select>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={duplicateCopyLayout}
                            >
                                Duplicate layout → new copy
                            </Button>
                            <label className="flex items-center gap-1 text-xs">
                                <input
                                    type="checkbox"
                                    checked={snap}
                                    onChange={(event) =>
                                        setSnap(event.target.checked)
                                    }
                                />
                                Snap
                            </label>
                            <label className="flex items-center gap-1 text-xs">
                                <input
                                    type="checkbox"
                                    checked={showSample}
                                    onChange={(event) =>
                                        setShowSample(event.target.checked)
                                    }
                                />
                                Sample values
                            </label>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setZoom((value) =>
                                        Math.max(
                                            0.5,
                                            Number((value - 0.1).toFixed(2)),
                                        ),
                                    )
                                }
                            >
                                −
                            </Button>
                            <span className="text-xs">
                                {Math.round(zoom * 100)}%
                            </span>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    setZoom((value) =>
                                        Math.min(
                                            2.5,
                                            Number((value + 0.1).toFixed(2)),
                                        ),
                                    )
                                }
                            >
                                +
                            </Button>
                        </div>

                        <div className="min-h-0 flex-1 overflow-auto">
                            <div
                                className="relative mx-auto border border-slate-400 bg-white shadow-sm"
                                style={paperStyle}
                                onDragOver={(event) => event.preventDefault()}
                                onDrop={(event) => {
                                    event.preventDefault();
                                    if (!dragKey) {
                                        return;
                                    }
                                    const rect =
                                        event.currentTarget.getBoundingClientRect();
                                    const xMm =
                                        (event.clientX - rect.left) /
                                        (MM_PX * zoom);
                                    const yMm =
                                        (event.clientY - rect.top) /
                                        (MM_PX * zoom);
                                    addField(dragKey, xMm, yMm);
                                    setDragKey(null);
                                }}
                                onClick={() => setSelectedIds([])}
                            >
                                {layoutJson.copies.map((copy) => (
                                    <div
                                        key={copy.key}
                                        className="pointer-events-none absolute border border-dashed border-sky-300/70"
                                        style={{
                                            left:
                                                copy.offset_x_mm * MM_PX * zoom,
                                            top:
                                                copy.offset_y_mm * MM_PX * zoom,
                                            width: copy.width_mm * MM_PX * zoom,
                                            height:
                                                copy.height_mm * MM_PX * zoom,
                                        }}
                                    />
                                ))}
                                {layoutJson.fields
                                    .filter(
                                        (field) =>
                                            field.copy_key === activeCopy,
                                    )
                                    .map((field) => {
                                        const copy = layoutJson.copies.find(
                                            (item) =>
                                                item.key === field.copy_key,
                                        );
                                        const left =
                                            ((copy?.offset_x_mm ?? 0) +
                                                field.x_mm) *
                                            MM_PX *
                                            zoom;
                                        const top =
                                            ((copy?.offset_y_mm ?? 0) +
                                                field.y_mm) *
                                            MM_PX *
                                            zoom;
                                        const label = showSample
                                            ? (sampleValues.values[
                                                  field.field_key
                                              ] ?? field.field_key)
                                            : (fieldCatalog[field.field_key]
                                                  ?.label ?? field.field_key);
                                        const selectedField =
                                            selectedIds.includes(field.id);
                                        return (
                                            <button
                                                key={field.id}
                                                type="button"
                                                className={`absolute overflow-hidden border text-left ${
                                                    selectedField
                                                        ? 'border-blue-600 bg-blue-50/80'
                                                        : 'border-transparent bg-amber-50/50 hover:border-amber-400'
                                                }`}
                                                style={{
                                                    left,
                                                    top,
                                                    width:
                                                        field.width_mm *
                                                        MM_PX *
                                                        zoom,
                                                    height:
                                                        field.height_mm *
                                                        MM_PX *
                                                        zoom,
                                                    fontSize: `${field.font_size_pt * zoom}px`,
                                                    fontWeight:
                                                        field.font_weight ===
                                                        'bold'
                                                            ? 700
                                                            : 400,
                                                    textAlign: field.align,
                                                }}
                                                onClick={(event) => {
                                                    event.stopPropagation();
                                                    if (event.shiftKey) {
                                                        setSelectedIds((ids) =>
                                                            ids.includes(
                                                                field.id,
                                                            )
                                                                ? ids.filter(
                                                                      (id) =>
                                                                          id !==
                                                                          field.id,
                                                                  )
                                                                : [
                                                                      ...ids,
                                                                      field.id,
                                                                  ],
                                                        );
                                                        return;
                                                    }
                                                    setSelectedIds([field.id]);
                                                }}
                                                onKeyDown={(event) => {
                                                    if (
                                                        !selectedIds.includes(
                                                            field.id,
                                                        )
                                                    ) {
                                                        return;
                                                    }
                                                    const step = event.shiftKey
                                                        ? 1
                                                        : 0.5;
                                                    if (
                                                        [
                                                            'ArrowLeft',
                                                            'ArrowRight',
                                                            'ArrowUp',
                                                            'ArrowDown',
                                                        ].includes(event.key)
                                                    ) {
                                                        event.preventDefault();
                                                        const dx =
                                                            event.key ===
                                                            'ArrowLeft'
                                                                ? -step
                                                                : event.key ===
                                                                    'ArrowRight'
                                                                  ? step
                                                                  : 0;
                                                        const dy =
                                                            event.key ===
                                                            'ArrowUp'
                                                                ? -step
                                                                : event.key ===
                                                                    'ArrowDown'
                                                                  ? step
                                                                  : 0;
                                                        updateSelected({
                                                            x_mm: Number(
                                                                (
                                                                    field.x_mm +
                                                                    dx
                                                                ).toFixed(2),
                                                            ),
                                                            y_mm: Number(
                                                                (
                                                                    field.y_mm +
                                                                    dy
                                                                ).toFixed(2),
                                                            ),
                                                        });
                                                    }
                                                }}
                                            >
                                                {label}
                                            </button>
                                        );
                                    })}
                            </div>
                        </div>
                    </section>

                    <aside className="overflow-auto rounded-md border bg-card p-3">
                        <h2 className="mb-2 text-sm font-semibold">
                            Field properties
                        </h2>
                        {selected.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                                Select a field on the canvas. Shift-click for
                                multi-select. Arrow keys nudge 0.5mm (Shift =
                                1mm).
                            </p>
                        ) : (
                            <div className="space-y-2 text-sm">
                                <p className="text-xs text-muted-foreground">
                                    {selected.length} selected
                                </p>
                                {(
                                    [
                                        ['x_mm', 'X mm'],
                                        ['y_mm', 'Y mm'],
                                        ['width_mm', 'Width mm'],
                                        ['height_mm', 'Height mm'],
                                        ['font_size_pt', 'Font pt'],
                                    ] as const
                                ).map(([key, label]) => (
                                    <div key={key} className="space-y-1">
                                        <Label>{label}</Label>
                                        <input
                                            type="number"
                                            step="0.1"
                                            className="h-8 w-full rounded-md border border-input px-2"
                                            value={
                                                selected.length === 1
                                                    ? selected[0][key]
                                                    : ''
                                            }
                                            placeholder={
                                                selected.length > 1
                                                    ? 'Mixed'
                                                    : undefined
                                            }
                                            onChange={(event) =>
                                                updateSelected({
                                                    [key]: Number(
                                                        event.target.value,
                                                    ),
                                                } as Partial<LayoutField>)
                                            }
                                        />
                                    </div>
                                ))}
                                <div className="space-y-1">
                                    <Label>Weight</Label>
                                    <select
                                        className="h-8 w-full rounded-md border border-input px-2"
                                        value={
                                            selected.length === 1
                                                ? selected[0].font_weight
                                                : 'normal'
                                        }
                                        onChange={(event) =>
                                            updateSelected({
                                                font_weight: event.target
                                                    .value as 'normal' | 'bold',
                                            })
                                        }
                                    >
                                        <option value="normal">Normal</option>
                                        <option value="bold">Bold</option>
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label>Align</Label>
                                    <select
                                        className="h-8 w-full rounded-md border border-input px-2"
                                        value={
                                            selected.length === 1
                                                ? selected[0].align
                                                : 'left'
                                        }
                                        onChange={(event) =>
                                            updateSelected({
                                                align: event.target.value as
                                                    | 'left'
                                                    | 'center'
                                                    | 'right',
                                            })
                                        }
                                    >
                                        <option value="left">Left</option>
                                        <option value="center">Centre</option>
                                        <option value="right">Right</option>
                                    </select>
                                </div>
                                <div className="flex flex-wrap gap-2 pt-2">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={duplicateSelected}
                                    >
                                        Duplicate
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="destructive"
                                        onClick={removeSelected}
                                    >
                                        Remove
                                    </Button>
                                </div>
                            </div>
                        )}

                        {mode === 'edit' && canManage ? (
                            <div className="mt-6 space-y-2 border-t pt-3">
                                <h3 className="text-sm font-semibold">
                                    Defaults &amp; actions
                                </h3>
                                <div className="space-y-1">
                                    <Label>Assign default for branch</Label>
                                    <select
                                        className="h-8 w-full rounded-md border border-input px-2"
                                        value={branchId}
                                        onChange={(event) =>
                                            setBranchId(event.target.value)
                                        }
                                    >
                                        <option value="">
                                            Company default
                                        </option>
                                        {branchOptions.map((branch) => (
                                            <option
                                                key={branch.id}
                                                value={branch.id}
                                            >
                                                {branch.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    className="w-full"
                                    onClick={() =>
                                        router.post(links.assign_default, {
                                            branch_id: branchId || null,
                                        })
                                    }
                                >
                                    Set as default
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    className="w-full"
                                    onClick={() => router.post(links.duplicate)}
                                >
                                    Duplicate template
                                </Button>
                                {links.export ? (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="w-full"
                                        asChild
                                    >
                                        <a href={links.export}>Export JSON</a>
                                    </Button>
                                ) : null}
                                {links.upload_background ? (
                                    <form
                                        className="space-y-1"
                                        onSubmit={(event) => {
                                            event.preventDefault();
                                            const input =
                                                event.currentTarget.elements.namedItem(
                                                    'background',
                                                ) as HTMLInputElement;
                                            if (
                                                !input.files ||
                                                input.files.length === 0
                                            ) {
                                                return;
                                            }
                                            const data = new FormData();
                                            data.append(
                                                'background',
                                                input.files[0],
                                            );
                                            router.post(
                                                links.upload_background,
                                                data,
                                            );
                                        }}
                                    >
                                        <Label htmlFor="bg">
                                            Reference background
                                        </Label>
                                        <input
                                            id="bg"
                                            name="background"
                                            type="file"
                                            accept=".jpg,.jpeg,.png,.webp,.pdf"
                                            className="block w-full text-xs"
                                        />
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            type="submit"
                                            className="w-full"
                                        >
                                            Upload background
                                        </Button>
                                    </form>
                                ) : null}
                                <Button
                                    size="sm"
                                    variant="destructive"
                                    className="w-full"
                                    onClick={() => {
                                        const remark = window.prompt(
                                            'Archive remark (required)',
                                        );
                                        if (!remark) {
                                            return;
                                        }
                                        router.post(links.archive, {
                                            delete_remark: remark,
                                        });
                                    }}
                                >
                                    Archive layout
                                </Button>
                            </div>
                        ) : null}
                    </aside>
                </div>
            </div>
        </>
    );
}
