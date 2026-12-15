import type { RequestPayload } from '@inertiajs/core';
import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ChevronDown,
    ChevronRight,
    Copy,
    Maximize2,
    Minus,
    PanelLeftClose,
    PanelLeftOpen,
    Plus,
    Redo2,
    Save,
    Settings2,
    Trash2,
    Undo2,
} from 'lucide-react';
import {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
    type CSSProperties,
} from 'react';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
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
import { cn } from '@/lib/utils';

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

type LayoutRegion = {
    id: string;
    type: string;
    copy_key: string;
    x_mm: number;
    y_mm: number;
    row_height_mm?: number;
    max_rows?: number;
    font_size_pt?: number;
    width_mm?: number;
    height_mm?: number;
    columns?: Array<Record<string, unknown>>;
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
    regions: LayoutRegion[];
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
    sampleLayoutJson: LayoutJson | null;
};

const MM_PX = 3.2;
const RULER_PX = 28;
const GRID_MM = 5;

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

function snapMm(value: number, enabled: boolean): number {
    if (!enabled) {
        return Number(value.toFixed(2));
    }

    return Math.round(value);
}

function redistributeCopiesOnSheet(
    layout: LayoutJson,
    copiesCount: number,
): CopyLayout[] {
    const width = layout.paper.width_mm;
    const height = layout.paper.height_mm;
    const count = Math.max(1, Math.min(4, copiesCount));
    const sliceHeight = height / count;
    const rows: CopyLayout[] = [];

    for (let i = 0; i < count; i += 1) {
        const existing = layout.copies[i];
        rows.push({
            key: existing?.key ?? `copy_${i + 1}`,
            name: existing?.name ?? `Copy ${i + 1}`,
            offset_x_mm: existing?.offset_x_mm ?? 0,
            offset_y_mm: existing?.offset_y_mm ?? round3(i * sliceHeight),
            width_mm: existing?.width_mm ?? width,
            height_mm: existing?.height_mm ?? round3(sliceHeight),
        });
    }

    return rows;
}

function round3(value: number): number {
    return Math.round(value * 1000) / 1000;
}

function RulerTicks({
    lengthMm,
    zoom,
    orientation,
}: {
    lengthMm: number;
    zoom: number;
    orientation: 'horizontal' | 'vertical';
}) {
    const lengthPx = lengthMm * MM_PX * zoom;
    const ticks: Array<{ pos: number; major: boolean; label?: number }> = [];
    const step = 1;

    for (let mm = 0; mm <= lengthMm; mm += step) {
        const major = mm % 10 === 0;
        const medium = mm % 5 === 0;
        ticks.push({
            pos: mm * MM_PX * zoom,
            major,
            label: major ? mm : undefined,
        });
        if (!major && !medium) {
            ticks[ticks.length - 1].major = false;
        }
    }

    const style: CSSProperties =
        orientation === 'horizontal'
            ? { width: lengthPx, height: RULER_PX }
            : { width: RULER_PX, height: lengthPx };

    return (
        <div
            className="relative shrink-0 bg-muted text-[9px] text-muted-foreground select-none"
            style={style}
            aria-hidden
        >
            {ticks.map((tick, index) => {
                const showTick =
                    tick.major || tick.pos % (5 * MM_PX * zoom) < 0.5;
                if (!showTick) {
                    return null;
                }
                const isMajor = tick.label !== undefined;
                if (orientation === 'horizontal') {
                    return (
                        <div
                            key={`h-${index}`}
                            className="absolute bottom-0 border-l border-border/80"
                            style={{
                                left: tick.pos,
                                height: isMajor ? 12 : 6,
                            }}
                        >
                            {isMajor ? (
                                <span className="absolute -top-px left-0.5">
                                    {tick.label}
                                </span>
                            ) : null}
                        </div>
                    );
                }

                return (
                    <div
                        key={`v-${index}`}
                        className="absolute right-0 border-t border-border/80"
                        style={{
                            top: tick.pos,
                            width: isMajor ? 12 : 6,
                        }}
                    >
                        {isMajor ? (
                            <span className="absolute top-0.5 right-3 origin-top-right -rotate-90">
                                {tick.label}
                            </span>
                        ) : null}
                    </div>
                );
            })}
        </div>
    );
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
}: Props) {
    const initialLayout =
        layout?.layout_json ??
        emptyLayout(
            layout?.paper_width_mm ?? 210,
            layout?.paper_height_mm ?? 148,
        );

    const [name, setName] = useState(layout?.name ?? 'New stationery layout');
    const [layoutJson, setLayoutJson] = useState<LayoutJson>(initialLayout);
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [selectedRegionId, setSelectedRegionId] = useState<string | null>(
        null,
    );
    const [activeCopy, setActiveCopy] = useState(
        initialLayout.copies[0]?.key ?? 'copy_1',
    );
    const [zoom, setZoom] = useState(1);
    const [snap, setSnap] = useState(true);
    const [showSample, setShowSample] = useState(true);
    const [showGrid, setShowGrid] = useState(true);
    const [showRulers, setShowRulers] = useState(true);
    const [showBackground, setShowBackground] = useState(true);
    const [leftOpen, setLeftOpen] = useState(true);
    const [fieldSearch, setFieldSearch] = useState('');
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [branchId, setBranchId] = useState('');
    const [dragKey, setDragKey] = useState<string | null>(null);
    const [historyTick, setHistoryTick] = useState(0);

    const historyRef = useRef<LayoutJson[]>([initialLayout]);
    const historyIndexRef = useRef(0);
    const viewportRef = useRef<HTMLDivElement>(null);

    const pushHistory = useCallback((next: LayoutJson) => {
        setLayoutJson(next);
        const trimmed = historyRef.current.slice(
            0,
            historyIndexRef.current + 1,
        );
        const merged = [...trimmed, next].slice(-40);
        historyRef.current = merged;
        historyIndexRef.current = merged.length - 1;
        setHistoryTick((value) => value + 1);
    }, []);

    const undo = useCallback(() => {
        if (historyIndexRef.current <= 0) {
            return;
        }
        historyIndexRef.current -= 1;
        setLayoutJson(historyRef.current[historyIndexRef.current]);
        setHistoryTick((value) => value + 1);
    }, []);

    const redo = useCallback(() => {
        if (historyIndexRef.current >= historyRef.current.length - 1) {
            return;
        }
        historyIndexRef.current += 1;
        setLayoutJson(historyRef.current[historyIndexRef.current]);
        setHistoryTick((value) => value + 1);
    }, []);

    const canUndo = historyIndexRef.current > 0;
    const canRedo = historyIndexRef.current < historyRef.current.length - 1;

    void historyTick;

    const selected = useMemo(
        () =>
            layoutJson.fields.filter((field) => selectedIds.includes(field.id)),
        [layoutJson.fields, selectedIds],
    );

    const activeCopyLayout = useMemo(
        () => layoutJson.copies.find((copy) => copy.key === activeCopy),
        [layoutJson.copies, activeCopy],
    );

    const groupedFields = useMemo(() => {
        const query = fieldSearch.trim().toLowerCase();
        const groups: Record<string, Array<[string, FieldMeta]>> = {};
        Object.entries(fieldCatalog).forEach(([key, meta]) => {
            if (
                query !== '' &&
                !meta.label.toLowerCase().includes(query) &&
                !key.toLowerCase().includes(query)
            ) {
                return;
            }
            groups[meta.group] ??= [];
            groups[meta.group].push([key, meta]);
        });
        return groups;
    }, [fieldCatalog, fieldSearch]);

    const [openGroups, setOpenGroups] = useState<Record<string, boolean>>({});

    useEffect(() => {
        setOpenGroups((prev) => {
            const next = { ...prev };
            Object.keys(groupedFields).forEach((group) => {
                if (next[group] === undefined) {
                    next[group] = true;
                }
            });
            return next;
        });
    }, [groupedFields]);

    const addField = (fieldKey: string, xMm: number, yMm: number) => {
        const id = `f_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`;
        const field: LayoutField = {
            id,
            field_key: fieldKey,
            copy_key: activeCopy,
            x_mm: snapMm(xMm, snap),
            y_mm: snapMm(yMm, snap),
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
        setSelectedRegionId(null);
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

    const nudgeSelected = useCallback(
        (dx: number, dy: number) => {
            if (selectedIds.length === 0) {
                return;
            }
            pushHistory({
                ...layoutJson,
                fields: layoutJson.fields.map((field) =>
                    selectedIds.includes(field.id)
                        ? {
                              ...field,
                              x_mm: snapMm(field.x_mm + dx, snap),
                              y_mm: snapMm(field.y_mm + dy, snap),
                          }
                        : field,
                ),
            });
        },
        [layoutJson, pushHistory, selectedIds, snap],
    );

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

    const updateLayoutJson = (patch: Partial<LayoutJson>) => {
        pushHistory({ ...layoutJson, ...patch });
    };

    const updateCopy = (copyKey: string, patch: Partial<CopyLayout>) => {
        pushHistory({
            ...layoutJson,
            copies: layoutJson.copies.map((copy) =>
                copy.key === copyKey ? { ...copy, ...patch } : copy,
            ),
        });
    };

    const addCopy = () => {
        if (layoutJson.copies.length >= 4) {
            return;
        }
        const nextIndex = layoutJson.copies.length + 1;
        const nextKey = `copy_${nextIndex}`;
        const width = layoutJson.paper.width_mm;
        const height = layoutJson.paper.height_mm / nextIndex;
        const copies = redistributeCopiesOnSheet(
            {
                ...layoutJson,
                copies: [
                    ...layoutJson.copies,
                    {
                        key: nextKey,
                        name: `Copy ${nextIndex}`,
                        offset_x_mm: 0,
                        offset_y_mm: 0,
                        width_mm: width,
                        height_mm: height,
                    },
                ],
            },
            nextIndex,
        );
        pushHistory({ ...layoutJson, copies });
        setActiveCopy(nextKey);
    };

    const duplicateActiveCopy = () => {
        const source = layoutJson.copies.find(
            (copy) => copy.key === activeCopy,
        );
        if (!source || layoutJson.copies.length >= 4) {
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
                id: `${region.id}_${nextKey}`,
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

    const removeActiveCopy = () => {
        if (layoutJson.copies.length <= 1) {
            return;
        }
        pushHistory({
            ...layoutJson,
            copies: layoutJson.copies.filter((copy) => copy.key !== activeCopy),
            fields: layoutJson.fields.filter(
                (field) => field.copy_key !== activeCopy,
            ),
            regions: layoutJson.regions.filter(
                (region) => region.copy_key !== activeCopy,
            ),
        });
        const remaining = layoutJson.copies.filter(
            (copy) => copy.key !== activeCopy,
        );
        setActiveCopy(remaining[0]?.key ?? 'copy_1');
    };

    const applyPaperSettings = (payload: {
        width_mm: number;
        height_mm: number;
        paper_size: string;
        copiesCount: number;
    }) => {
        const paper = {
            size: payload.paper_size,
            width_mm: payload.width_mm,
            height_mm: payload.height_mm,
            orientation:
                payload.width_mm >= payload.height_mm
                    ? ('landscape' as const)
                    : ('portrait' as const),
        };
        const copies = redistributeCopiesOnSheet(
            { ...layoutJson, paper },
            payload.copiesCount,
        );
        pushHistory({ ...layoutJson, paper, copies });
    };

    const save = () => {
        const payload: Record<string, unknown> = {
            name,
            document_type: layout?.document_type ?? 'partload_bilty',
            paper_size: layoutJson.paper.size,
            paper_width_mm: layoutJson.paper.width_mm,
            paper_height_mm: layoutJson.paper.height_mm,
            is_active: layout?.is_active ?? true,
            layout_json: layoutJson,
        };
        if (mode === 'create') {
            router.post(links.store, payload as RequestPayload);
            return;
        }
        router.post(links.update, payload as RequestPayload);
    };

    const fitZoom = useCallback(() => {
        const viewport = viewportRef.current;
        if (!viewport) {
            return;
        }
        const pad = showRulers ? RULER_PX + 32 : 32;
        const availableW = viewport.clientWidth - pad;
        const availableH = viewport.clientHeight - pad;
        const paperW = layoutJson.paper.width_mm * MM_PX;
        const paperH = layoutJson.paper.height_mm * MM_PX;
        const next = Math.min(availableW / paperW, availableH / paperH);
        setZoom(Math.min(2.5, Math.max(0.25, Number(next.toFixed(2)))));
    }, [layoutJson.paper.height_mm, layoutJson.paper.width_mm, showRulers]);

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            if (
                event.target instanceof HTMLInputElement ||
                event.target instanceof HTMLTextAreaElement ||
                event.target instanceof HTMLSelectElement
            ) {
                return;
            }
            if ((event.metaKey || event.ctrlKey) && event.key === 'z') {
                event.preventDefault();
                if (event.shiftKey) {
                    redo();
                } else {
                    undo();
                }
            }
            if (selectedIds.length === 0) {
                return;
            }
            const step = event.shiftKey ? 1 : 0.5;
            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                nudgeSelected(-step, 0);
            }
            if (event.key === 'ArrowRight') {
                event.preventDefault();
                nudgeSelected(step, 0);
            }
            if (event.key === 'ArrowUp') {
                event.preventDefault();
                nudgeSelected(0, -step);
            }
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                nudgeSelected(0, step);
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [nudgeSelected, redo, selectedIds.length, undo]);

    const paperStyle: CSSProperties = {
        width: layoutJson.paper.width_mm * MM_PX * zoom,
        height: layoutJson.paper.height_mm * MM_PX * zoom,
    };

    const gridStyle: CSSProperties | undefined = showGrid
        ? {
              backgroundImage: `
                linear-gradient(to right, rgb(148 163 184 / 0.35) 1px, transparent 1px),
                linear-gradient(to bottom, rgb(148 163 184 / 0.35) 1px, transparent 1px)
              `,
              backgroundSize: `${GRID_MM * MM_PX * zoom}px ${GRID_MM * MM_PX * zoom}px`,
          }
        : undefined;

    const selectedFieldCoords =
        selected.length === 1 && activeCopyLayout
            ? `${snapMm(selected[0].x_mm, false)} mm, ${snapMm(selected[0].y_mm, false)} mm`
            : selected.length > 1
              ? `${selected.length} fields`
              : '—';

    const branchComboboxOptions = branchOptions.map((branch) => ({
        id: branch.id,
        label: branch.name,
    }));

    return (
        <>
            <Head
                title={
                    mode === 'create'
                        ? 'New stationery layout'
                        : `Design · ${name}`
                }
            />
            <div className="flex h-dvh w-dvw flex-col overflow-hidden bg-background">
                <header className="flex shrink-0 items-center gap-2 border-b px-3 py-2">
                    <Button variant="ghost" size="sm" asChild>
                        <Link href={links.index}>
                            <ArrowLeft className="mr-1 size-4" />
                            Back
                        </Link>
                    </Button>
                    <Input
                        value={name}
                        onChange={(event) => setName(event.target.value)}
                        className="h-9 max-w-md font-medium"
                        aria-label="Layout name"
                    />
                    <span className="hidden text-xs text-muted-foreground sm:inline">
                        {company.name}
                    </span>
                    <div className="ml-auto flex flex-wrap items-center gap-1">
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={undo}
                            disabled={!canUndo}
                        >
                            <Undo2 className="size-4" />
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={redo}
                            disabled={!canRedo}
                        >
                            <Redo2 className="size-4" />
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setSettingsOpen(true)}
                        >
                            <Settings2 className="mr-1 size-4" />
                            Layout settings
                        </Button>
                        {links.test_print ? (
                            <>
                                <Button size="sm" variant="outline" asChild>
                                    <a
                                        href={`${links.test_print}?marks=0`}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Preview
                                    </a>
                                </Button>
                                <Button size="sm" variant="outline" asChild>
                                    <a
                                        href={`${links.test_print}?marks=1`}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Test print
                                    </a>
                                </Button>
                            </>
                        ) : null}
                        {canManage ? (
                            <Button size="sm" onClick={save}>
                                <Save className="mr-1 size-4" />
                                Save
                            </Button>
                        ) : null}
                    </div>
                </header>

                {layoutJson.provisional ? (
                    <p className="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-1.5 text-xs text-amber-900">
                        {layoutJson.provisional_note ??
                            'Provisional coordinates — measure physical stationery and test-print before production use.'}
                    </p>
                ) : null}

                <div className="flex min-h-0 flex-1">
                    <aside
                        className={cn(
                            'flex shrink-0 flex-col border-r bg-card transition-[width]',
                            leftOpen ? 'w-64' : 'w-10',
                        )}
                    >
                        <div className="flex items-center justify-between border-b px-2 py-1.5">
                            {leftOpen ? (
                                <span className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    Fields
                                </span>
                            ) : null}
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="size-8"
                                onClick={() => setLeftOpen((open) => !open)}
                                aria-label={
                                    leftOpen
                                        ? 'Collapse field palette'
                                        : 'Expand field palette'
                                }
                            >
                                {leftOpen ? (
                                    <PanelLeftClose className="size-4" />
                                ) : (
                                    <PanelLeftOpen className="size-4" />
                                )}
                            </Button>
                        </div>
                        {leftOpen ? (
                            <div className="flex min-h-0 flex-1 flex-col gap-2 overflow-hidden p-2">
                                <Input
                                    value={fieldSearch}
                                    onChange={(event) =>
                                        setFieldSearch(event.target.value)
                                    }
                                    placeholder="Search fields…"
                                    className="h-8 text-xs"
                                />
                                <div className="min-h-0 flex-1 overflow-y-auto">
                                    {Object.entries(groupedFields).map(
                                        ([group, entries]) => (
                                            <Collapsible
                                                key={group}
                                                open={openGroups[group] ?? true}
                                                onOpenChange={(open) =>
                                                    setOpenGroups((prev) => ({
                                                        ...prev,
                                                        [group]: open,
                                                    }))
                                                }
                                            >
                                                <CollapsibleTrigger className="flex w-full items-center gap-1 rounded px-1 py-1 text-left text-xs font-medium hover:bg-muted">
                                                    {(openGroups[group] ??
                                                    true) ? (
                                                        <ChevronDown className="size-3.5 shrink-0" />
                                                    ) : (
                                                        <ChevronRight className="size-3.5 shrink-0" />
                                                    )}
                                                    {group}
                                                </CollapsibleTrigger>
                                                <CollapsibleContent className="space-y-0.5 pb-2 pl-1">
                                                    {entries.map(
                                                        ([key, meta]) => (
                                                            <button
                                                                key={key}
                                                                type="button"
                                                                draggable
                                                                onDragStart={() =>
                                                                    setDragKey(
                                                                        key,
                                                                    )
                                                                }
                                                                onDragEnd={() =>
                                                                    setDragKey(
                                                                        null,
                                                                    )
                                                                }
                                                                onClick={() =>
                                                                    addField(
                                                                        key,
                                                                        12,
                                                                        12 +
                                                                            layoutJson
                                                                                .fields
                                                                                .length,
                                                                    )
                                                                }
                                                                className="block w-full rounded px-2 py-1 text-left text-xs hover:bg-muted"
                                                            >
                                                                {meta.label}
                                                                {meta.unit
                                                                    ? ` (${meta.unit})`
                                                                    : ''}
                                                            </button>
                                                        ),
                                                    )}
                                                </CollapsibleContent>
                                            </Collapsible>
                                        ),
                                    )}
                                </div>
                                <div className="border-t pt-2">
                                    <p className="mb-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Regions
                                    </p>
                                    <ul className="max-h-32 space-y-1 overflow-y-auto text-xs">
                                        {layoutJson.regions.length === 0 ? (
                                            <li className="text-muted-foreground">
                                                No table regions
                                            </li>
                                        ) : (
                                            layoutJson.regions.map((region) => (
                                                <li key={region.id}>
                                                    <button
                                                        type="button"
                                                        className={cn(
                                                            'w-full rounded px-2 py-1 text-left hover:bg-muted',
                                                            selectedRegionId ===
                                                                region.id &&
                                                                'bg-muted font-medium',
                                                        )}
                                                        onClick={() => {
                                                            setSelectedRegionId(
                                                                region.id,
                                                            );
                                                            setSelectedIds([]);
                                                            setActiveCopy(
                                                                region.copy_key,
                                                            );
                                                        }}
                                                    >
                                                        {region.id} ·{' '}
                                                        {region.type}
                                                    </button>
                                                </li>
                                            ))
                                        )}
                                    </ul>
                                </div>
                            </div>
                        ) : null}
                    </aside>

                    <section className="relative min-w-0 flex-1 bg-muted/50">
                        <div
                            ref={viewportRef}
                            className="absolute inset-0 overflow-auto"
                        >
                            <div className="flex min-h-full min-w-full items-center justify-center p-8">
                                <div className="inline-flex flex-col items-start">
                                    {showRulers ? (
                                        <div
                                            className="flex"
                                            style={{
                                                marginLeft: RULER_PX,
                                            }}
                                        >
                                            <div
                                                style={{
                                                    width: RULER_PX,
                                                    height: RULER_PX,
                                                }}
                                                className="shrink-0 bg-muted"
                                            />
                                            <RulerTicks
                                                lengthMm={
                                                    layoutJson.paper.width_mm
                                                }
                                                zoom={zoom}
                                                orientation="horizontal"
                                            />
                                        </div>
                                    ) : null}
                                    <div className="flex">
                                        {showRulers ? (
                                            <RulerTicks
                                                lengthMm={
                                                    layoutJson.paper.height_mm
                                                }
                                                zoom={zoom}
                                                orientation="vertical"
                                            />
                                        ) : null}
                                        <div
                                            className="relative bg-white shadow-lg"
                                            style={{
                                                ...paperStyle,
                                                ...gridStyle,
                                            }}
                                            onDragOver={(event) =>
                                                event.preventDefault()
                                            }
                                            onDrop={(event) => {
                                                event.preventDefault();
                                                if (!dragKey) {
                                                    return;
                                                }
                                                const rect =
                                                    event.currentTarget.getBoundingClientRect();
                                                const xMm =
                                                    (event.clientX -
                                                        rect.left) /
                                                    (MM_PX * zoom);
                                                const yMm =
                                                    (event.clientY - rect.top) /
                                                    (MM_PX * zoom);
                                                addField(dragKey, xMm, yMm);
                                                setDragKey(null);
                                            }}
                                            onClick={() => {
                                                setSelectedIds([]);
                                                setSelectedRegionId(null);
                                            }}
                                        >
                                            {showBackground &&
                                            layout?.reference_background_file_id ? (
                                                <div
                                                    className="pointer-events-none absolute inset-0 bg-muted/30"
                                                    style={{
                                                        opacity:
                                                            layoutJson.reference
                                                                .opacity ??
                                                            0.35,
                                                    }}
                                                >
                                                    <span className="absolute inset-0 flex items-center justify-center text-xs text-muted-foreground">
                                                        Reference background
                                                    </span>
                                                </div>
                                            ) : null}
                                            {layoutJson.copies.map((copy) => (
                                                <div
                                                    key={copy.key}
                                                    className={cn(
                                                        'pointer-events-none absolute border border-dashed',
                                                        copy.key === activeCopy
                                                            ? 'border-sky-500/80'
                                                            : 'border-sky-300/60',
                                                    )}
                                                    style={{
                                                        left:
                                                            copy.offset_x_mm *
                                                            MM_PX *
                                                            zoom,
                                                        top:
                                                            copy.offset_y_mm *
                                                            MM_PX *
                                                            zoom,
                                                        width:
                                                            copy.width_mm *
                                                            MM_PX *
                                                            zoom,
                                                        height:
                                                            copy.height_mm *
                                                            MM_PX *
                                                            zoom,
                                                    }}
                                                />
                                            ))}
                                            {layoutJson.regions
                                                .filter(
                                                    (region) =>
                                                        region.copy_key ===
                                                        activeCopy,
                                                )
                                                .map((region) => {
                                                    const copy =
                                                        layoutJson.copies.find(
                                                            (item) =>
                                                                item.key ===
                                                                region.copy_key,
                                                        );
                                                    const rowHeight =
                                                        region.row_height_mm ??
                                                        4;
                                                    const maxRows =
                                                        region.max_rows ?? 1;
                                                    const height =
                                                        region.height_mm ??
                                                        rowHeight * maxRows;
                                                    const width =
                                                        region.width_mm ?? 170;
                                                    const left =
                                                        ((copy?.offset_x_mm ??
                                                            0) +
                                                            region.x_mm) *
                                                        MM_PX *
                                                        zoom;
                                                    const top =
                                                        ((copy?.offset_y_mm ??
                                                            0) +
                                                            region.y_mm) *
                                                        MM_PX *
                                                        zoom;
                                                    return (
                                                        <div
                                                            key={region.id}
                                                            className={cn(
                                                                'pointer-events-none absolute border border-dotted border-violet-400/70 bg-violet-50/30',
                                                                selectedRegionId ===
                                                                    region.id &&
                                                                    'ring-2 ring-violet-500',
                                                            )}
                                                            style={{
                                                                left,
                                                                top,
                                                                width:
                                                                    width *
                                                                    MM_PX *
                                                                    zoom,
                                                                height:
                                                                    height *
                                                                    MM_PX *
                                                                    zoom,
                                                            }}
                                                        />
                                                    );
                                                })}
                                            {layoutJson.fields
                                                .filter(
                                                    (field) =>
                                                        field.copy_key ===
                                                        activeCopy,
                                                )
                                                .map((field) => {
                                                    const copy =
                                                        layoutJson.copies.find(
                                                            (item) =>
                                                                item.key ===
                                                                field.copy_key,
                                                        );
                                                    const left =
                                                        ((copy?.offset_x_mm ??
                                                            0) +
                                                            field.x_mm) *
                                                        MM_PX *
                                                        zoom;
                                                    const top =
                                                        ((copy?.offset_y_mm ??
                                                            0) +
                                                            field.y_mm) *
                                                        MM_PX *
                                                        zoom;
                                                    const label = showSample
                                                        ? (sampleValues.values[
                                                              field.field_key
                                                          ] ?? field.field_key)
                                                        : (fieldCatalog[
                                                              field.field_key
                                                          ]?.label ??
                                                          field.field_key);
                                                    const isSelected =
                                                        selectedIds.includes(
                                                            field.id,
                                                        );
                                                    return (
                                                        <button
                                                            key={field.id}
                                                            type="button"
                                                            tabIndex={0}
                                                            className={cn(
                                                                'absolute overflow-hidden border text-left outline-none',
                                                                isSelected
                                                                    ? 'border-blue-600 bg-blue-50/90 ring-2 ring-blue-400'
                                                                    : 'border-transparent bg-amber-50/60 hover:border-amber-400',
                                                            )}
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
                                                                textAlign:
                                                                    field.align,
                                                            }}
                                                            onClick={(
                                                                event,
                                                            ) => {
                                                                event.stopPropagation();
                                                                setSelectedRegionId(
                                                                    null,
                                                                );
                                                                if (
                                                                    event.shiftKey
                                                                ) {
                                                                    setSelectedIds(
                                                                        (
                                                                            ids,
                                                                        ) =>
                                                                            ids.includes(
                                                                                field.id,
                                                                            )
                                                                                ? ids.filter(
                                                                                      (
                                                                                          id,
                                                                                      ) =>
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
                                                                setSelectedIds([
                                                                    field.id,
                                                                ]);
                                                            }}
                                                        >
                                                            {label}
                                                        </button>
                                                    );
                                                })}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>

                    <aside className="flex w-72 shrink-0 flex-col border-l bg-card">
                        <div className="border-b px-3 py-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Properties
                        </div>
                        <div className="min-h-0 flex-1 overflow-y-auto p-3">
                            <div className="mb-3 space-y-2">
                                <Label htmlFor="copy-select">Active copy</Label>
                                <select
                                    id="copy-select"
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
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
                            </div>
                            {selected.length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    Select a field on the canvas. Shift-click
                                    for multi-select. Arrow keys nudge 0.5 mm
                                    (Shift = 1 mm).
                                </p>
                            ) : (
                                <div className="space-y-2 text-sm">
                                    <p className="text-xs text-muted-foreground">
                                        {selected.length} selected
                                    </p>
                                    {(
                                        [
                                            ['x_mm', 'X (mm)'],
                                            ['y_mm', 'Y (mm)'],
                                            ['width_mm', 'Width (mm)'],
                                            ['height_mm', 'Height (mm)'],
                                            ['font_size_pt', 'Font (pt)'],
                                        ] as const
                                    ).map(([key, label]) => (
                                        <div key={key} className="space-y-1">
                                            <Label>{label}</Label>
                                            <Input
                                                type="number"
                                                step="0.1"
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
                                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                                            value={
                                                selected.length === 1
                                                    ? selected[0].font_weight
                                                    : 'normal'
                                            }
                                            onChange={(event) =>
                                                updateSelected({
                                                    font_weight: event.target
                                                        .value as
                                                        | 'normal'
                                                        | 'bold',
                                                })
                                            }
                                        >
                                            <option value="normal">
                                                Normal
                                            </option>
                                            <option value="bold">Bold</option>
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label>Align</Label>
                                        <select
                                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                                            value={
                                                selected.length === 1
                                                    ? selected[0].align
                                                    : 'left'
                                            }
                                            onChange={(event) =>
                                                updateSelected({
                                                    align: event.target
                                                        .value as
                                                        | 'left'
                                                        | 'center'
                                                        | 'right',
                                                })
                                            }
                                        >
                                            <option value="left">Left</option>
                                            <option value="center">
                                                Centre
                                            </option>
                                            <option value="right">Right</option>
                                        </select>
                                    </div>
                                    <div className="flex flex-wrap gap-2 pt-2">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={duplicateSelected}
                                        >
                                            <Copy className="mr-1 size-3.5" />
                                            Duplicate
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="destructive"
                                            onClick={removeSelected}
                                        >
                                            <Trash2 className="mr-1 size-3.5" />
                                            Remove
                                        </Button>
                                    </div>
                                </div>
                            )}

                            {mode === 'edit' && canManage ? (
                                <div className="mt-6 space-y-3 border-t pt-4">
                                    <h3 className="text-sm font-semibold">
                                        Reference background
                                    </h3>
                                    <div className="space-y-1">
                                        <Label htmlFor="bg-opacity">
                                            Opacity (design)
                                        </Label>
                                        <Input
                                            id="bg-opacity"
                                            type="number"
                                            min={0}
                                            max={1}
                                            step={0.05}
                                            value={layoutJson.reference.opacity}
                                            onChange={(event) =>
                                                updateLayoutJson({
                                                    reference: {
                                                        ...layoutJson.reference,
                                                        opacity: Number(
                                                            event.target.value,
                                                        ),
                                                    },
                                                })
                                            }
                                        />
                                    </div>
                                    {links.upload_background ? (
                                        <form
                                            className="space-y-2"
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
                                            <Input
                                                name="background"
                                                type="file"
                                                accept=".jpg,.jpeg,.png,.webp,.pdf"
                                                className="text-xs"
                                            />
                                            <Button
                                                type="submit"
                                                size="sm"
                                                variant="outline"
                                                className="w-full"
                                            >
                                                Upload background
                                            </Button>
                                        </form>
                                    ) : null}
                                    {links.clear_background &&
                                    layout?.reference_background_file_id ? (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="w-full"
                                            onClick={() =>
                                                router.post(
                                                    links.clear_background,
                                                )
                                            }
                                        >
                                            Clear background
                                        </Button>
                                    ) : null}
                                    <SearchableCombobox
                                        id="default-branch"
                                        name="branch_id"
                                        label="Set default for branch"
                                        options={[
                                            {
                                                id: '',
                                                label: 'Company default',
                                            },
                                            ...branchComboboxOptions,
                                        ]}
                                        value={branchId}
                                        clearable
                                        onValueChange={(id) => setBranchId(id)}
                                    />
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
                                        Assign default
                                    </Button>
                                </div>
                            ) : null}
                        </div>
                    </aside>
                </div>

                <footer className="flex shrink-0 flex-wrap items-center gap-3 border-t bg-card px-3 py-2 text-xs">
                    <span className="text-muted-foreground tabular-nums">
                        {layoutJson.paper.width_mm}×{layoutJson.paper.height_mm}{' '}
                        mm
                    </span>
                    <span>
                        Copy:{' '}
                        <strong>{activeCopyLayout?.name ?? activeCopy}</strong>
                    </span>
                    <span className="tabular-nums">
                        Position: {selectedFieldCoords}
                    </span>
                    <div className="ml-auto flex flex-wrap items-center gap-3">
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={snap}
                                onChange={(event) =>
                                    setSnap(event.target.checked)
                                }
                            />
                            Snap
                        </label>
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={showGrid}
                                onChange={(event) =>
                                    setShowGrid(event.target.checked)
                                }
                            />
                            Grid
                        </label>
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={showRulers}
                                onChange={(event) =>
                                    setShowRulers(event.target.checked)
                                }
                            />
                            Rulers
                        </label>
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={showSample}
                                onChange={(event) =>
                                    setShowSample(event.target.checked)
                                }
                            />
                            Sample values
                        </label>
                        {layout?.reference_background_file_id ? (
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    checked={showBackground}
                                    onChange={(event) =>
                                        setShowBackground(event.target.checked)
                                    }
                                />
                                Background
                            </label>
                        ) : null}
                        <div className="flex items-center gap-1">
                            <Button
                                type="button"
                                size="icon"
                                variant="outline"
                                className="size-7"
                                onClick={() =>
                                    setZoom((value) =>
                                        Math.max(
                                            0.25,
                                            Number((value - 0.1).toFixed(2)),
                                        ),
                                    )
                                }
                            >
                                <Minus className="size-3.5" />
                            </Button>
                            <span className="min-w-12 text-center tabular-nums">
                                {Math.round(zoom * 100)}%
                            </span>
                            <Button
                                type="button"
                                size="icon"
                                variant="outline"
                                className="size-7"
                                onClick={() =>
                                    setZoom((value) =>
                                        Math.min(
                                            2.5,
                                            Number((value + 0.1).toFixed(2)),
                                        ),
                                    )
                                }
                            >
                                <Plus className="size-3.5" />
                            </Button>
                            <Button
                                type="button"
                                size="icon"
                                variant="outline"
                                className="size-7"
                                onClick={fitZoom}
                                aria-label="Fit to view"
                            >
                                <Maximize2 className="size-3.5" />
                            </Button>
                        </div>
                    </div>
                </footer>
            </div>

            <LayoutSettingsDialog
                open={settingsOpen}
                onOpenChange={setSettingsOpen}
                layoutJson={layoutJson}
                activeCopy={activeCopy}
                onApplyPaper={applyPaperSettings}
                onUpdateCopy={updateCopy}
                onAddCopy={addCopy}
                onDuplicateCopy={duplicateActiveCopy}
                onRemoveCopy={removeActiveCopy}
                onSelectCopy={setActiveCopy}
            />
        </>
    );
}

function LayoutSettingsDialog({
    open,
    onOpenChange,
    layoutJson,
    activeCopy,
    onApplyPaper,
    onUpdateCopy,
    onAddCopy,
    onDuplicateCopy,
    onRemoveCopy,
    onSelectCopy,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    layoutJson: LayoutJson;
    activeCopy: string;
    onApplyPaper: (payload: {
        width_mm: number;
        height_mm: number;
        paper_size: string;
        copiesCount: number;
    }) => void;
    onUpdateCopy: (copyKey: string, patch: Partial<CopyLayout>) => void;
    onAddCopy: () => void;
    onDuplicateCopy: () => void;
    onRemoveCopy: () => void;
    onSelectCopy: (key: string) => void;
}) {
    const [paperSize, setPaperSize] = useState(layoutJson.paper.size);
    const [width, setWidth] = useState(String(layoutJson.paper.width_mm));
    const [height, setHeight] = useState(String(layoutJson.paper.height_mm));
    const [copiesCount, setCopiesCount] = useState(
        String(layoutJson.copies.length),
    );

    useEffect(() => {
        if (!open) {
            return;
        }
        setPaperSize(layoutJson.paper.size);
        setWidth(String(layoutJson.paper.width_mm));
        setHeight(String(layoutJson.paper.height_mm));
        setCopiesCount(String(layoutJson.copies.length));
    }, [open, layoutJson]);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Layout settings</DialogTitle>
                    <DialogDescription>
                        Paper dimensions and per-copy offsets on the sheet.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2 rounded-md border p-2 sm:grid-cols-2">
                    <div className="space-y-1 sm:col-span-2">
                        <Label>Paper preset</Label>
                        <select
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                            value={paperSize}
                            onChange={(event) => {
                                const value = event.target.value;
                                setPaperSize(value);
                                if (value === 'A4') {
                                    setWidth('210');
                                    setHeight('297');
                                } else if (value === 'A5') {
                                    setWidth('148');
                                    setHeight('210');
                                }
                            }}
                        >
                            <option value="A4">A4</option>
                            <option value="A5">A5</option>
                            <option value="custom">Custom</option>
                        </select>
                    </div>
                    <div className="space-y-1">
                        <Label>Width (mm)</Label>
                        <Input
                            type="number"
                            value={width}
                            onChange={(event) => setWidth(event.target.value)}
                        />
                    </div>
                    <div className="space-y-1">
                        <Label>Height (mm)</Label>
                        <Input
                            type="number"
                            value={height}
                            onChange={(event) => setHeight(event.target.value)}
                        />
                    </div>
                    <div className="space-y-1 sm:col-span-2">
                        <Label>Copies per sheet</Label>
                        <select
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                            value={copiesCount}
                            onChange={(event) =>
                                setCopiesCount(event.target.value)
                            }
                        >
                            {[1, 2, 3, 4].map((n) => (
                                <option key={n} value={String(n)}>
                                    {n}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button
                        type="button"
                        className="sm:col-span-2"
                        variant="secondary"
                        onClick={() =>
                            onApplyPaper({
                                width_mm: Number(width) || 210,
                                height_mm: Number(height) || 297,
                                paper_size: paperSize,
                                copiesCount: Number(copiesCount) || 1,
                            })
                        }
                    >
                        Apply paper &amp; copy layout
                    </Button>
                </div>
                <div className="space-y-2">
                    <div className="flex items-center justify-between">
                        <Label>Copies on sheet</Label>
                        <div className="flex gap-1">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={layoutJson.copies.length >= 4}
                                onClick={onAddCopy}
                            >
                                <Plus className="size-3.5" />
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={layoutJson.copies.length >= 4}
                                onClick={onDuplicateCopy}
                            >
                                <Copy className="size-3.5" />
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={layoutJson.copies.length <= 1}
                                onClick={onRemoveCopy}
                            >
                                <Trash2 className="size-3.5" />
                            </Button>
                        </div>
                    </div>
                    <ul className="space-y-3">
                        {layoutJson.copies.map((copy) => (
                            <li
                                key={copy.key}
                                className={cn(
                                    'rounded-md border p-2',
                                    copy.key === activeCopy && 'border-primary',
                                )}
                            >
                                <button
                                    type="button"
                                    className="mb-2 text-left text-sm font-medium"
                                    onClick={() => onSelectCopy(copy.key)}
                                >
                                    {copy.name}
                                </button>
                                <div className="grid grid-cols-2 gap-2">
                                    <div className="col-span-2 space-y-1">
                                        <Label>Name</Label>
                                        <Input
                                            value={copy.name}
                                            onChange={(event) =>
                                                onUpdateCopy(copy.key, {
                                                    name: event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    {(
                                        [
                                            ['offset_x_mm', 'Offset X (mm)'],
                                            ['offset_y_mm', 'Offset Y (mm)'],
                                            ['width_mm', 'Width (mm)'],
                                            ['height_mm', 'Height (mm)'],
                                        ] as const
                                    ).map(([key, label]) => (
                                        <div key={key} className="space-y-1">
                                            <Label>{label}</Label>
                                            <Input
                                                type="number"
                                                step="0.1"
                                                value={copy[key]}
                                                onChange={(event) =>
                                                    onUpdateCopy(copy.key, {
                                                        [key]: Number(
                                                            event.target.value,
                                                        ),
                                                    })
                                                }
                                            />
                                        </div>
                                    ))}
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                    >
                        Close
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
