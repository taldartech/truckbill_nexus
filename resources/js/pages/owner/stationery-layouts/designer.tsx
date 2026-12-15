import type { RequestPayload } from '@inertiajs/core';
import { Head, Link, router } from '@inertiajs/react';
import {
    AlignCenter,
    AlignLeft,
    AlignRight,
    ArrowDown,
    ArrowLeft,
    ArrowRight,
    ArrowUp,
    Bold,
    ChevronDown,
    ChevronRight,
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
    Fragment,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
    type CSSProperties,
    type MouseEvent as ReactMouseEvent,
    type PointerEvent as ReactPointerEvent,
} from 'react';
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

type FieldInteraction = {
    mode: 'pending' | 'move' | 'resize';
    ids: string[];
    pointerId: number;
    startX: number;
    startY: number;
    origins: Record<
        string,
        { x: number; y: number; width: number; height: number }
    >;
    moved: boolean;
};

const DRAG_THRESHOLD_PX = 3;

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

type PrintOffset = {
    offset_x_mm: number;
    offset_y_mm: number;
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
    print_offset?: PrintOffset;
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
const HISTORY_MAX = 40;

const PAPER_PRESETS = {
    A4: { portrait: { w: 210, h: 297 }, landscape: { w: 297, h: 210 } },
    A5: { portrait: { w: 148, h: 210 }, landscape: { w: 210, h: 148 } },
} as const;

const GOODS_COLUMNS = [
    { field_key: 'packages', x_mm: 0, width_mm: 12, align: 'center' as const },
    {
        field_key: 'goods_description',
        x_mm: 14,
        width_mm: 70,
        align: 'left' as const,
        wrap: true,
    },
    {
        field_key: 'charged_weight_kg',
        x_mm: 88,
        width_mm: 18,
        align: 'right' as const,
    },
    {
        field_key: 'freight_rate',
        x_mm: 108,
        width_mm: 16,
        align: 'right' as const,
    },
    {
        field_key: 'line_freight',
        x_mm: 126,
        width_mm: 24,
        align: 'right' as const,
    },
];

const CHARGES_COLUMNS = [
    {
        field_key: 'charge_particular',
        x_mm: 0,
        width_mm: 90,
        align: 'left' as const,
        wrap: true,
    },
    {
        field_key: 'charge_amount',
        x_mm: 92,
        width_mm: 28,
        align: 'right' as const,
    },
];

type FieldGroupPreset = {
    label: string;
    fields?: Array<{
        field_key: string;
        x_mm: number;
        y_mm: number;
        width_mm: number;
        height_mm: number;
        font_size_pt?: number;
        font_weight?: 'normal' | 'bold';
        wrap?: boolean;
    }>;
    region?: {
        type: 'goods_rows' | 'charges_rows';
        id_prefix: string;
        x_mm: number;
        y_mm: number;
        row_height_mm: number;
        max_rows: number;
        columns: typeof GOODS_COLUMNS;
    };
};

const FIELD_GROUPS: FieldGroupPreset[] = [
    {
        label: 'Consignor Details',
        fields: [
            {
                field_key: 'consignor_name',
                x_mm: 12,
                y_mm: 10,
                width_mm: 75,
                height_mm: 5,
                font_size_pt: 9,
            },
            {
                field_key: 'consignor_address',
                x_mm: 12,
                y_mm: 16,
                width_mm: 75,
                height_mm: 8,
                font_size_pt: 8,
                wrap: true,
            },
            {
                field_key: 'consignor_gstin',
                x_mm: 12,
                y_mm: 25,
                width_mm: 75,
                height_mm: 4,
                font_size_pt: 8,
            },
        ],
    },
    {
        label: 'Consignee Details',
        fields: [
            {
                field_key: 'consignee_name',
                x_mm: 95,
                y_mm: 10,
                width_mm: 60,
                height_mm: 5,
                font_size_pt: 9,
            },
            {
                field_key: 'consignee_address',
                x_mm: 95,
                y_mm: 16,
                width_mm: 60,
                height_mm: 8,
                font_size_pt: 8,
                wrap: true,
            },
            {
                field_key: 'consignee_gstin',
                x_mm: 95,
                y_mm: 25,
                width_mm: 60,
                height_mm: 4,
                font_size_pt: 8,
            },
        ],
    },
    {
        label: 'Goods Details',
        region: {
            type: 'goods_rows',
            id_prefix: 'goods',
            x_mm: 12,
            y_mm: 32,
            row_height_mm: 4.5,
            max_rows: 4,
            columns: GOODS_COLUMNS,
        },
    },
    {
        label: 'Charges Details',
        region: {
            type: 'charges_rows',
            id_prefix: 'charges',
            x_mm: 12,
            y_mm: 52,
            row_height_mm: 4,
            max_rows: 6,
            columns: CHARGES_COLUMNS,
        },
    },
    {
        label: 'Freight Summary',
        fields: [
            {
                field_key: 'total_freight',
                x_mm: 120,
                y_mm: 58,
                width_mm: 35,
                height_mm: 4,
                font_size_pt: 9,
            },
            {
                field_key: 'gst_amount',
                x_mm: 120,
                y_mm: 63,
                width_mm: 35,
                height_mm: 4,
                font_size_pt: 9,
            },
            {
                field_key: 'gst_payable_by',
                x_mm: 12,
                y_mm: 63,
                width_mm: 55,
                height_mm: 4,
                font_size_pt: 8,
            },
            {
                field_key: 'total_amount',
                x_mm: 155,
                y_mm: 58,
                width_mm: 35,
                height_mm: 5,
                font_size_pt: 10,
                font_weight: 'bold',
            },
        ],
    },
];

function round3(value: number): number {
    return Math.round(value * 1000) / 1000;
}

function snapMm(value: number, enabled: boolean): number {
    if (!enabled) {
        return Number(value.toFixed(2));
    }

    return Math.round(value);
}

function newFieldId(): string {
    return `f_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`;
}

function ensurePrintOffset(layout: LayoutJson): LayoutJson {
    return {
        ...layout,
        print_offset: {
            offset_x_mm: round3(layout.print_offset?.offset_x_mm ?? 0),
            offset_y_mm: round3(layout.print_offset?.offset_y_mm ?? 0),
        },
    };
}

function emptyLayout(width = 210, height = 297): LayoutJson {
    const orientation = width >= height ? 'landscape' : 'portrait';

    return ensurePrintOffset({
        schema_version: 1,
        paper: {
            size: 'A4',
            width_mm: width,
            height_mm: height,
            orientation,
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
    });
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

function presetDimensions(
    size: 'A4' | 'A5' | 'custom',
    orientation: 'portrait' | 'landscape',
    customW: number,
    customH: number,
): { width_mm: number; height_mm: number; size: string } {
    if (size === 'custom') {
        return {
            width_mm: customW,
            height_mm: customH,
            size: 'custom',
        };
    }

    const preset = PAPER_PRESETS[size][orientation];

    return {
        width_mm: preset.w,
        height_mm: preset.h,
        size,
    };
}

function describePrintOffset(offset: PrintOffset): string {
    const x = offset.offset_x_mm;
    const y = offset.offset_y_mm;
    const hPart =
        x === 0
            ? 'Centered horizontally'
            : x > 0
              ? `Right ${Math.abs(x).toFixed(1)} mm`
              : `Left ${Math.abs(x).toFixed(1)} mm`;
    const vPart =
        y === 0
            ? 'no vertical shift'
            : y > 0
              ? `Down ${Math.abs(y).toFixed(1)} mm`
              : `Up ${Math.abs(y).toFixed(1)} mm`;

    return `Move print: ${hPart}, ${vPart}`;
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

    for (let mm = 0; mm <= lengthMm; mm += 1) {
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

function StepIndicator({
    step,
    onStep,
}: {
    step: 1 | 2 | 3;
    onStep: (value: 1 | 2 | 3) => void;
}) {
    const items: Array<{ n: 1 | 2 | 3; label: string }> = [
        { n: 1, label: '1 Paper' },
        { n: 2, label: '2 Place fields' },
        { n: 3, label: '3 Test & save' },
    ];

    return (
        <nav
            className="flex shrink-0 flex-wrap items-center justify-center gap-1 border-b bg-card px-3 py-2"
            aria-label="Designer steps"
        >
            {items.map((item, index) => (
                <Fragment key={item.n}>
                    {index > 0 ? (
                        <span
                            className="mx-1 hidden text-muted-foreground sm:inline"
                            aria-hidden
                        >
                            →
                        </span>
                    ) : null}
                    <button
                        type="button"
                        onClick={() => onStep(item.n)}
                        className={cn(
                            'rounded-full px-3 py-1 text-sm font-medium transition-colors',
                            step === item.n
                                ? 'bg-primary text-primary-foreground'
                                : 'bg-muted text-muted-foreground hover:bg-muted/80',
                        )}
                    >
                        {item.label}
                    </button>
                </Fragment>
            ))}
        </nav>
    );
}

function CopyStackPreview({
    copies,
    paperWidth,
    paperHeight,
    onRename,
}: {
    copies: CopyLayout[];
    paperWidth: number;
    paperHeight: number;
    onRename: (copyKey: string, name: string) => void;
}) {
    const scale = 120 / Math.max(paperWidth, paperHeight);

    return (
        <div className="space-y-3">
            <div
                className="relative mx-auto border border-border bg-white shadow-sm"
                style={{
                    width: paperWidth * scale,
                    height: paperHeight * scale,
                }}
            >
                {copies.map((copy) => (
                    <div
                        key={copy.key}
                        className="absolute border border-dashed border-sky-500/70 bg-sky-50/40"
                        style={{
                            left: copy.offset_x_mm * scale,
                            top: copy.offset_y_mm * scale,
                            width: copy.width_mm * scale,
                            height: copy.height_mm * scale,
                        }}
                        title={copy.name}
                    />
                ))}
            </div>
            <ul className="space-y-2">
                {copies.map((copy) => (
                    <li key={copy.key} className="flex items-center gap-2">
                        <Label
                            htmlFor={`copy-name-${copy.key}`}
                            className="w-20 shrink-0 text-xs text-muted-foreground"
                        >
                            {copy.key}
                        </Label>
                        <Input
                            id={`copy-name-${copy.key}`}
                            value={copy.name}
                            onChange={(event) =>
                                onRename(copy.key, event.target.value)
                            }
                            className="h-8 text-sm"
                        />
                    </li>
                ))}
            </ul>
        </div>
    );
}

type AdvancedSettingsProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    layoutJson: LayoutJson;
    selected: LayoutField[];
    snap: boolean;
    showGrid: boolean;
    showRulers: boolean;
    showSample: boolean;
    showBackground: boolean;
    onSnapChange: (value: boolean) => void;
    onShowGridChange: (value: boolean) => void;
    onShowRulersChange: (value: boolean) => void;
    onShowSampleChange: (value: boolean) => void;
    onShowBackgroundChange: (value: boolean) => void;
    onUpdateLayout: (patch: Partial<LayoutJson>) => void;
    onUpdateCopy: (copyKey: string, patch: Partial<CopyLayout>) => void;
    onUpdateSelected: (patch: Partial<LayoutField>) => void;
    exportUrl: string;
    onImportLayoutJson: (layout: LayoutJson) => void;
    hasBackground: boolean;
};

function AdvancedSettingsDialog({
    open,
    onOpenChange,
    layoutJson,
    selected,
    snap,
    showGrid,
    showRulers,
    showSample,
    showBackground,
    onSnapChange,
    onShowGridChange,
    onShowRulersChange,
    onShowSampleChange,
    onShowBackgroundChange,
    onUpdateLayout,
    onUpdateCopy,
    onUpdateSelected,
    exportUrl,
    onImportLayoutJson,
    hasBackground,
}: AdvancedSettingsProps) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] max-w-lg overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Advanced settings</DialogTitle>
                    <DialogDescription>
                        Fine-tune coordinates, canvas aids, and import/export.
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <>
                        <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Canvas
                        </p>
                        <div className="mt-2 flex flex-wrap gap-3 text-sm">
                            <label className="flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={snap}
                                    onChange={(event) =>
                                        onSnapChange(event.target.checked)
                                    }
                                />
                                Snap to mm
                            </label>
                            <label className="flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={showGrid}
                                    onChange={(event) =>
                                        onShowGridChange(event.target.checked)
                                    }
                                />
                                Grid
                            </label>
                            <label className="flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={showRulers}
                                    onChange={(event) =>
                                        onShowRulersChange(event.target.checked)
                                    }
                                />
                                Rulers
                            </label>
                            <label className="flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    checked={showSample}
                                    onChange={(event) =>
                                        onShowSampleChange(event.target.checked)
                                    }
                                />
                                Sample values
                            </label>
                            {hasBackground ? (
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={showBackground}
                                        onChange={(event) =>
                                            onShowBackgroundChange(
                                                event.target.checked,
                                            )
                                        }
                                    />
                                    Background
                                </label>
                            ) : null}
                        </div>
                    </>

                    {selected.length > 0 ? (
                        <div className="space-y-2 rounded-md border p-3">
                            <p className="text-sm font-medium">
                                Selected field
                                {selected.length > 1
                                    ? `s (${selected.length})`
                                    : ''}
                            </p>
                            {(
                                [
                                    ['x_mm', 'X (mm)'],
                                    ['y_mm', 'Y (mm)'],
                                    ['width_mm', 'Width (mm)'],
                                    ['height_mm', 'Height (mm)'],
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
                                            onUpdateSelected({
                                                [key]: Number(
                                                    event.target.value,
                                                ),
                                            } as Partial<LayoutField>)
                                        }
                                    />
                                </div>
                            ))}
                            <div className="space-y-1">
                                <Label>Font family</Label>
                                <Input
                                    value={
                                        selected.length === 1
                                            ? (selected[0].font_family ??
                                              'FreeSans')
                                            : ''
                                    }
                                    placeholder={
                                        selected.length > 1
                                            ? 'Mixed'
                                            : 'FreeSans'
                                    }
                                    onChange={(event) =>
                                        onUpdateSelected({
                                            font_family: event.target.value,
                                        })
                                    }
                                />
                            </div>
                            <div className="grid grid-cols-3 gap-2">
                                <div className="space-y-1">
                                    <Label>Wrap</Label>
                                    <select
                                        className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                                        value={
                                            selected.length === 1
                                                ? selected[0].wrap
                                                    ? 'yes'
                                                    : 'no'
                                                : 'no'
                                        }
                                        onChange={(event) =>
                                            onUpdateSelected({
                                                wrap:
                                                    event.target.value ===
                                                    'yes',
                                            })
                                        }
                                    >
                                        <option value="no">No</option>
                                        <option value="yes">Yes</option>
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label>Overflow</Label>
                                    <select
                                        className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                                        value={
                                            selected.length === 1
                                                ? selected[0].overflow
                                                : 'warn'
                                        }
                                        onChange={(event) =>
                                            onUpdateSelected({
                                                overflow: event.target
                                                    .value as LayoutField['overflow'],
                                            })
                                        }
                                    >
                                        <option value="warn">Warn</option>
                                        <option value="wrap">Wrap</option>
                                        <option value="shrink">Shrink</option>
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <Label>Valign</Label>
                                    <select
                                        className="flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm"
                                        value={
                                            selected.length === 1
                                                ? (selected[0].valign ??
                                                  'middle')
                                                : 'middle'
                                        }
                                        onChange={(event) =>
                                            onUpdateSelected({
                                                valign: event.target
                                                    .value as NonNullable<
                                                    LayoutField['valign']
                                                >,
                                            })
                                        }
                                    >
                                        <option value="top">Top</option>
                                        <option value="middle">Middle</option>
                                        <option value="bottom">Bottom</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    ) : null}

                    <Collapsible defaultOpen>
                        <CollapsibleTrigger className="flex w-full items-center gap-1 text-sm font-medium">
                            <ChevronDown className="size-4" />
                            Per-copy offsets on sheet
                        </CollapsibleTrigger>
                        <CollapsibleContent className="mt-2 max-h-48 space-y-2 overflow-y-auto">
                            {layoutJson.copies.map((copy) => (
                                <div
                                    key={copy.key}
                                    className="rounded-md border p-2 text-xs"
                                >
                                    <p className="mb-2 font-medium">
                                        {copy.name}
                                    </p>
                                    <div className="grid grid-cols-2 gap-2">
                                        {(
                                            [
                                                ['offset_x_mm', 'Offset X'],
                                                ['offset_y_mm', 'Offset Y'],
                                                ['width_mm', 'Width'],
                                                ['height_mm', 'Height'],
                                            ] as const
                                        ).map(([key, label]) => (
                                            <div
                                                key={key}
                                                className="space-y-1"
                                            >
                                                <Label>{label}</Label>
                                                <Input
                                                    type="number"
                                                    step="0.1"
                                                    value={copy[key]}
                                                    onChange={(event) =>
                                                        onUpdateCopy(copy.key, {
                                                            [key]: Number(
                                                                event.target
                                                                    .value,
                                                            ),
                                                        })
                                                    }
                                                    className="h-8"
                                                />
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </CollapsibleContent>
                    </Collapsible>

                    <div className="space-y-2">
                        <Label htmlFor="provisional-note">
                            Calibration / provisional note
                        </Label>
                        <Input
                            id="provisional-note"
                            value={layoutJson.provisional_note ?? ''}
                            onChange={(event) =>
                                onUpdateLayout({
                                    provisional_note: event.target.value,
                                    provisional: event.target.value
                                        ? true
                                        : layoutJson.provisional,
                                })
                            }
                        />
                        <div className="space-y-1">
                            <Label htmlFor="ref-opacity">
                                Reference opacity
                            </Label>
                            <Input
                                id="ref-opacity"
                                type="number"
                                min={0.05}
                                max={1}
                                step={0.05}
                                value={layoutJson.reference.opacity}
                                onChange={(event) =>
                                    onUpdateLayout({
                                        reference: {
                                            ...layoutJson.reference,
                                            opacity: Number(event.target.value),
                                        },
                                    })
                                }
                            />
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        {exportUrl ? (
                            <Button size="sm" variant="outline" asChild>
                                <a href={exportUrl} download>
                                    Export layout JSON
                                </a>
                            </Button>
                        ) : null}
                        <div>
                            <Input
                                id="import-layout-json"
                                type="file"
                                accept=".json,application/json"
                                className="sr-only"
                                onChange={(event) => {
                                    const file =
                                        event.target.files?.[0] ?? null;
                                    if (!file) {
                                        return;
                                    }
                                    const reader = new FileReader();
                                    reader.onload = () => {
                                        try {
                                            const raw = reader.result;
                                            if (
                                                typeof raw !== 'string' ||
                                                raw === ''
                                            ) {
                                                return;
                                            }
                                            const parsed = JSON.parse(raw) as {
                                                layout_json?: LayoutJson;
                                            } & Partial<LayoutJson>;
                                            const next =
                                                parsed.layout_json ??
                                                (parsed.schema_version === 1
                                                    ? (parsed as LayoutJson)
                                                    : null);
                                            if (!next) {
                                                return;
                                            }
                                            onImportLayoutJson(
                                                ensurePrintOffset(next),
                                            );
                                        } catch {
                                            return;
                                        }
                                    };
                                    reader.readAsText(file);
                                    event.target.value = '';
                                }}
                            />
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    document
                                        .getElementById('import-layout-json')
                                        ?.click()
                                }
                            >
                                Import JSON…
                            </Button>
                        </div>
                    </div>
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
    const initialRaw =
        layout?.layout_json ??
        emptyLayout(
            layout?.paper_width_mm ?? 210,
            layout?.paper_height_mm ?? 297,
        );
    const initialLayout = ensurePrintOffset(initialRaw);

    const [step, setStep] = useState<1 | 2 | 3>(mode === 'edit' ? 2 : 1);
    const [name, setName] = useState(layout?.name ?? 'New stationery layout');
    const [layoutJson, setLayoutJson] = useState<LayoutJson>(initialLayout);
    const [paperPreset, setPaperPreset] = useState<'A4' | 'A5' | 'custom'>(
        () => {
            const s = initialLayout.paper.size;
            if (s === 'A4' || s === 'A5') {
                return s;
            }

            return 'custom';
        },
    );
    const [orientation, setOrientation] = useState<'portrait' | 'landscape'>(
        initialLayout.paper.orientation,
    );
    const [customWidth, setCustomWidth] = useState(
        String(initialLayout.paper.width_mm),
    );
    const [customHeight, setCustomHeight] = useState(
        String(initialLayout.paper.height_mm),
    );
    const [copiesCount, setCopiesCount] = useState(
        String(initialLayout.copies.length),
    );

    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [activeCopy, setActiveCopy] = useState(
        initialLayout.copies[0]?.key ?? 'copy_1',
    );
    const [zoom, setZoom] = useState(1);
    const [snap, setSnap] = useState(true);
    const [showSample, setShowSample] = useState(true);
    const [showGrid, setShowGrid] = useState(true);
    const [showRulers, setShowRulers] = useState(false);
    const [showBackground, setShowBackground] = useState(true);
    const [leftOpen, setLeftOpen] = useState(true);
    const [fieldSearch, setFieldSearch] = useState('');
    const [advancedOpen, setAdvancedOpen] = useState(false);
    const [applyNewToAllCopies, setApplyNewToAllCopies] = useState(true);
    const [branchId, setBranchId] = useState('');
    const [dragKey, setDragKey] = useState<string | null>(null);
    const [historyTick, setHistoryTick] = useState(0);

    const historyRef = useRef<LayoutJson[]>([initialLayout]);
    const historyIndexRef = useRef(0);
    const viewportRef = useRef<HTMLDivElement>(null);
    const layoutJsonRef = useRef(layoutJson);
    layoutJsonRef.current = layoutJson;
    const fieldInteractionRef = useRef<FieldInteraction | null>(null);
    /** Suppresses paper clear for the click that follows a field pointer session. */
    const ignorePaperClearRef = useRef(false);

    const suppressPaperClearOnce = useCallback(() => {
        ignorePaperClearRef.current = true;
        window.setTimeout(() => {
            ignorePaperClearRef.current = false;
        }, 0);
    }, []);

    const pushHistory = useCallback((next: LayoutJson) => {
        const normalized = ensurePrintOffset(next);
        setLayoutJson(normalized);
        const trimmed = historyRef.current.slice(
            0,
            historyIndexRef.current + 1,
        );
        const merged = [...trimmed, normalized].slice(-HISTORY_MAX);
        historyRef.current = merged;
        historyIndexRef.current = merged.length - 1;
        setHistoryTick((value) => value + 1);
    }, []);

    const undo = useCallback(() => {
        if (historyIndexRef.current <= 0) {
            return;
        }
        historyIndexRef.current -= 1;
        setLayoutJson(
            ensurePrintOffset(historyRef.current[historyIndexRef.current]),
        );
        setHistoryTick((value) => value + 1);
    }, []);

    const redo = useCallback(() => {
        if (historyIndexRef.current >= historyRef.current.length - 1) {
            return;
        }
        historyIndexRef.current += 1;
        setLayoutJson(
            ensurePrintOffset(historyRef.current[historyIndexRef.current]),
        );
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

    const makeField = (
        fieldKey: string,
        copyKey: string,
        xMm: number,
        yMm: number,
        extra?: Partial<LayoutField>,
    ): LayoutField => ({
        id: newFieldId(),
        field_key: fieldKey,
        copy_key: copyKey,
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
        ...extra,
    });

    const replicateFieldsToCopies = (
        baseFields: LayoutField[],
        fromCopyKey: string,
    ): LayoutField[] => {
        if (!applyNewToAllCopies) {
            return baseFields;
        }

        const others = layoutJson.copies.filter(
            (copy) => copy.key !== fromCopyKey,
        );
        const clones: LayoutField[] = [];
        others.forEach((copy) => {
            baseFields.forEach((field) => {
                if (field.copy_key !== fromCopyKey) {
                    return;
                }
                clones.push({
                    ...field,
                    id: newFieldId(),
                    copy_key: copy.key,
                });
            });
        });

        return [...baseFields, ...clones];
    };

    const addField = (fieldKey: string, xMm: number, yMm: number) => {
        const field = makeField(fieldKey, activeCopy, xMm, yMm);
        const merged = replicateFieldsToCopies(
            [...layoutJson.fields, field],
            activeCopy,
        );
        pushHistory({ ...layoutJson, fields: merged });
        setSelectedIds([field.id]);
    };

    const applyFieldGroup = (preset: FieldGroupPreset) => {
        const newFields: LayoutField[] = [];
        const newRegions: LayoutRegion[] = [];

        preset.fields?.forEach((spec) => {
            newFields.push(
                makeField(spec.field_key, activeCopy, spec.x_mm, spec.y_mm, {
                    width_mm: spec.width_mm,
                    height_mm: spec.height_mm,
                    font_size_pt: spec.font_size_pt ?? 9,
                    font_weight: spec.font_weight ?? 'normal',
                    wrap: spec.wrap ?? false,
                }),
            );
        });

        if (preset.region) {
            const region: LayoutRegion = {
                id: `${preset.region.id_prefix}_${activeCopy}_${Date.now()}`,
                type: preset.region.type,
                copy_key: activeCopy,
                x_mm: preset.region.x_mm,
                y_mm: preset.region.y_mm,
                row_height_mm: preset.region.row_height_mm,
                max_rows: preset.region.max_rows,
                font_size_pt: 8,
                columns: preset.region.columns,
            };
            newRegions.push(region);

            if (applyNewToAllCopies) {
                layoutJson.copies
                    .filter((copy) => copy.key !== activeCopy)
                    .forEach((copy) => {
                        newRegions.push({
                            ...region,
                            id: `${preset.region!.id_prefix}_${copy.key}_${Date.now()}_${Math.random().toString(36).slice(2, 5)}`,
                            copy_key: copy.key,
                        });
                    });
            }
        }

        let fields = [...layoutJson.fields, ...newFields];
        fields = replicateFieldsToCopies(fields, activeCopy);
        pushHistory({
            ...layoutJson,
            fields,
            regions: [...layoutJson.regions, ...newRegions],
        });
        setSelectedIds(newFields.map((field) => field.id));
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

    const applySelectedToAllCopies = () => {
        if (selected.length === 0) {
            return;
        }
        const template = selected.filter(
            (field) => field.copy_key === activeCopy,
        );
        if (template.length === 0) {
            return;
        }

        const otherKeys = layoutJson.copies
            .filter((copy) => copy.key !== activeCopy)
            .map((copy) => copy.key);

        const withoutStale = layoutJson.fields.filter((field) => {
            if (!otherKeys.includes(field.copy_key)) {
                return true;
            }
            return !template.some((t) => t.field_key === field.field_key);
        });

        const clones: LayoutField[] = [];
        otherKeys.forEach((copyKey) => {
            template.forEach((field) => {
                clones.push({
                    ...field,
                    id: newFieldId(),
                    copy_key: copyKey,
                });
            });
        });

        pushHistory({
            ...layoutJson,
            fields: [...withoutStale, ...clones],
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

    const removeSelected = useCallback(() => {
        if (selectedIds.length === 0) {
            return;
        }
        pushHistory({
            ...layoutJsonRef.current,
            fields: layoutJsonRef.current.fields.filter(
                (field) => !selectedIds.includes(field.id),
            ),
        });
        setSelectedIds([]);
    }, [pushHistory, selectedIds]);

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

    useEffect(() => {
        if (step !== 1) {
            return;
        }
        const count = Math.max(1, Math.min(4, Number(copiesCount) || 1));
        const dims = presetDimensions(
            paperPreset,
            orientation,
            Number(customWidth) || 210,
            Number(customHeight) || 297,
        );
        const paper = {
            size: dims.size,
            width_mm: dims.width_mm,
            height_mm: dims.height_mm,
            orientation,
        };
        setLayoutJson((prev) => {
            const copies = redistributeCopiesOnSheet({ ...prev, paper }, count);

            return ensurePrintOffset({ ...prev, paper, copies });
        });
    }, [
        paperPreset,
        orientation,
        customWidth,
        customHeight,
        copiesCount,
        step,
    ]);

    const setPrintOffset = (patch: Partial<PrintOffset>) => {
        const current = layoutJson.print_offset ?? {
            offset_x_mm: 0,
            offset_y_mm: 0,
        };
        pushHistory({
            ...layoutJson,
            print_offset: {
                offset_x_mm: round3(patch.offset_x_mm ?? current.offset_x_mm),
                offset_y_mm: round3(patch.offset_y_mm ?? current.offset_y_mm),
            },
        });
    };

    const nudgePrint = (dx: number, dy: number) => {
        const current = layoutJson.print_offset ?? {
            offset_x_mm: 0,
            offset_y_mm: 0,
        };
        setPrintOffset({
            offset_x_mm: current.offset_x_mm + dx,
            offset_y_mm: current.offset_y_mm + dy,
        });
    };

    const save = () => {
        const json = ensurePrintOffset(layoutJson);
        const payload: Record<string, unknown> = {
            name,
            document_type: layout?.document_type ?? 'partload_bilty',
            paper_size: json.paper.size,
            paper_width_mm: json.paper.width_mm,
            paper_height_mm: json.paper.height_mm,
            is_active: layout?.is_active ?? true,
            layout_json: json,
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
        if (step === 2) {
            fitZoom();
        }
    }, [step, fitZoom]);

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            const target = event.target;
            const typingInField =
                target instanceof HTMLInputElement ||
                target instanceof HTMLTextAreaElement ||
                target instanceof HTMLSelectElement ||
                (target instanceof HTMLElement && target.isContentEditable);

            if (step === 2 && event.key === 'Escape') {
                event.preventDefault();
                if (typingInField && target instanceof HTMLElement) {
                    target.blur();
                }
                setSelectedIds([]);
                fieldInteractionRef.current = null;

                return;
            }

            if (typingInField) {
                return;
            }
            if ((event.metaKey || event.ctrlKey) && event.key === 'z') {
                event.preventDefault();
                if (event.shiftKey) {
                    redo();
                } else {
                    undo();
                }

                return;
            }
            if (step !== 2 || selectedIds.length === 0) {
                return;
            }
            if (event.key === 'Delete' || event.key === 'Backspace') {
                event.preventDefault();
                removeSelected();

                return;
            }
            const stepMm = event.shiftKey ? 1 : 0.5;
            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                nudgeSelected(-stepMm, 0);
            }
            if (event.key === 'ArrowRight') {
                event.preventDefault();
                nudgeSelected(stepMm, 0);
            }
            if (event.key === 'ArrowUp') {
                event.preventDefault();
                nudgeSelected(0, -stepMm);
            }
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                nudgeSelected(0, stepMm);
            }
        };
        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [nudgeSelected, redo, removeSelected, selectedIds.length, step, undo]);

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

    const printOffset = layoutJson.print_offset ?? {
        offset_x_mm: 0,
        offset_y_mm: 0,
    };

    const beginFieldInteraction = (
        event: ReactPointerEvent<HTMLElement>,
        field: LayoutField,
        mode: 'pending' | 'resize',
        ids: string[],
    ) => {
        event.stopPropagation();
        event.preventDefault();
        suppressPaperClearOnce();
        setSelectedIds(ids);
        const origins: FieldInteraction['origins'] = {};
        layoutJson.fields.forEach((item) => {
            if (ids.includes(item.id)) {
                origins[item.id] = {
                    x: item.x_mm,
                    y: item.y_mm,
                    width: item.width_mm,
                    height: item.height_mm,
                };
            }
        });
        fieldInteractionRef.current = {
            mode,
            ids,
            pointerId: event.pointerId,
            startX: event.clientX,
            startY: event.clientY,
            origins,
            moved: false,
        };
        event.currentTarget.setPointerCapture(event.pointerId);
    };

    const onFieldPointerDown = (
        event: ReactPointerEvent<HTMLButtonElement>,
        field: LayoutField,
    ) => {
        if (step !== 2 || event.button !== 0) {
            return;
        }
        const ids = event.shiftKey
            ? selectedIds.includes(field.id)
                ? selectedIds
                : [...selectedIds, field.id]
            : [field.id];
        beginFieldInteraction(event, field, 'pending', ids);
    };

    const onResizePointerDown = (
        event: ReactPointerEvent<HTMLSpanElement>,
        field: LayoutField,
    ) => {
        if (step !== 2 || event.button !== 0) {
            return;
        }
        beginFieldInteraction(event, field, 'resize', [field.id]);
    };

    const onFieldPointerMove = (event: ReactPointerEvent<HTMLElement>) => {
        const session = fieldInteractionRef.current;
        if (!session || session.pointerId !== event.pointerId) {
            return;
        }

        const dxPx = event.clientX - session.startX;
        const dyPx = event.clientY - session.startY;

        if (session.mode === 'pending') {
            if (Math.hypot(dxPx, dyPx) < DRAG_THRESHOLD_PX) {
                return;
            }
            session.mode = 'move';
            session.moved = true;
        }

        const dxMm = dxPx / (MM_PX * zoom);
        const dyMm = dyPx / (MM_PX * zoom);

        setLayoutJson((prev) =>
            ensurePrintOffset({
                ...prev,
                fields: prev.fields.map((field) => {
                    const origin = session.origins[field.id];
                    if (!origin) {
                        return field;
                    }

                    if (session.mode === 'resize') {
                        session.moved = true;

                        return {
                            ...field,
                            width_mm: Math.max(
                                4,
                                snapMm(origin.width + dxMm, snap),
                            ),
                            height_mm: Math.max(
                                3,
                                snapMm(origin.height + dyMm, snap),
                            ),
                        };
                    }

                    session.moved = true;

                    return {
                        ...field,
                        x_mm: snapMm(origin.x + dxMm, snap),
                        y_mm: snapMm(origin.y + dyMm, snap),
                    };
                }),
            }),
        );
    };

    const onFieldPointerUp = (event: ReactPointerEvent<HTMLElement>) => {
        const session = fieldInteractionRef.current;
        if (!session || session.pointerId !== event.pointerId) {
            return;
        }
        fieldInteractionRef.current = null;
        suppressPaperClearOnce();
        if (session.moved) {
            pushHistory(layoutJsonRef.current);
        }
        if (event.currentTarget.hasPointerCapture(event.pointerId)) {
            event.currentTarget.releasePointerCapture(event.pointerId);
        }
    };

    const clearSelectionOnPaper = (event: ReactMouseEvent<HTMLDivElement>) => {
        if (ignorePaperClearRef.current) {
            return;
        }
        if (event.target !== event.currentTarget) {
            return;
        }
        setSelectedIds([]);
    };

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
                <StepIndicator step={step} onStep={setStep} />

                {layoutJson.provisional ? (
                    <p className="shrink-0 border-b border-amber-200 bg-amber-50 px-3 py-1.5 text-xs text-amber-900">
                        {layoutJson.provisional_note ??
                            'Provisional coordinates — measure physical stationery and test-print before production use.'}
                    </p>
                ) : null}

                {step === 1 ? (
                    <>
                        <div className="min-h-0 flex-1 overflow-y-auto p-6">
                            <div className="mx-auto grid max-w-3xl gap-6">
                                <div>
                                    <h1 className="text-lg font-semibold">
                                        Paper setup
                                    </h1>
                                    <p className="text-sm text-muted-foreground">
                                        Choose paper, copies, and an optional
                                        scanned background for {company.name}.
                                    </p>
                                </div>

                                <div className="space-y-2">
                                    <Label htmlFor="layout-name">
                                        Layout name
                                    </Label>
                                    <Input
                                        id="layout-name"
                                        value={name}
                                        onChange={(event) =>
                                            setName(event.target.value)
                                        }
                                    />
                                </div>

                                <div className="space-y-2">
                                    <Label>Document type</Label>
                                    <Input
                                        readOnly
                                        value="Partload Bilty"
                                        className="bg-muted"
                                    />
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="paper-size">
                                            Paper size
                                        </Label>
                                        <select
                                            id="paper-size"
                                            className="flex h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                                            value={paperPreset}
                                            onChange={(event) =>
                                                setPaperPreset(
                                                    event.target
                                                        .value as typeof paperPreset,
                                                )
                                            }
                                        >
                                            <option value="A4">A4</option>
                                            <option value="A5">A5</option>
                                            <option value="custom">
                                                Custom
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-2">
                                        <Label>Orientation</Label>
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                variant={
                                                    orientation === 'portrait'
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                className="flex-1"
                                                onClick={() =>
                                                    setOrientation('portrait')
                                                }
                                            >
                                                Portrait
                                            </Button>
                                            <Button
                                                type="button"
                                                variant={
                                                    orientation === 'landscape'
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                className="flex-1"
                                                onClick={() =>
                                                    setOrientation('landscape')
                                                }
                                            >
                                                Landscape
                                            </Button>
                                        </div>
                                    </div>
                                </div>

                                {paperPreset === 'custom' ? (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-2">
                                            <Label htmlFor="custom-w">
                                                Width (mm)
                                            </Label>
                                            <Input
                                                id="custom-w"
                                                type="number"
                                                value={customWidth}
                                                onChange={(event) =>
                                                    setCustomWidth(
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="custom-h">
                                                Height (mm)
                                            </Label>
                                            <Input
                                                id="custom-h"
                                                type="number"
                                                value={customHeight}
                                                onChange={(event) =>
                                                    setCustomHeight(
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                    </div>
                                ) : null}

                                <div className="space-y-2">
                                    <Label htmlFor="copies-count">
                                        Number of copies on sheet
                                    </Label>
                                    <select
                                        id="copies-count"
                                        className="flex h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm sm:max-w-xs"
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

                                <div className="rounded-lg border bg-card p-4">
                                    <p className="mb-3 text-sm font-medium">
                                        Copy arrangement preview
                                    </p>
                                    <CopyStackPreview
                                        copies={layoutJson.copies}
                                        paperWidth={layoutJson.paper.width_mm}
                                        paperHeight={layoutJson.paper.height_mm}
                                        onRename={(copyKey, copyName) =>
                                            updateCopy(copyKey, {
                                                name: copyName,
                                            })
                                        }
                                    />
                                </div>

                                {mode === 'edit' && links.upload_background ? (
                                    <>
                                        <>
                                            <Label>
                                                Upload stationery background
                                            </Label>
                                            <p className="mb-2 text-xs text-muted-foreground">
                                                For design alignment only — not
                                                printed on production PDFs.
                                            </p>
                                        </>
                                        <form
                                            className="space-y-2 rounded-lg border p-4"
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
                                            />
                                            <>
                                                <Button
                                                    type="submit"
                                                    variant="outline"
                                                >
                                                    Upload
                                                </Button>
                                                {links.clear_background &&
                                                layout?.reference_background_file_id ? (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        onClick={() =>
                                                            router.post(
                                                                links.clear_background,
                                                            )
                                                        }
                                                    >
                                                        Clear background
                                                    </Button>
                                                ) : null}
                                            </>
                                        </form>
                                    </>
                                ) : null}
                            </div>
                        </div>
                        <footer className="flex shrink-0 justify-end gap-2 border-t px-4 py-3">
                            <Button variant="outline" asChild>
                                <Link href={links.index}>Cancel</Link>
                            </Button>
                            <Button
                                onClick={() => {
                                    pushHistory(layoutJsonRef.current);
                                    setStep(2);
                                }}
                            >
                                Next
                            </Button>
                        </footer>
                    </>
                ) : null}

                {step === 2 ? (
                    <>
                        <header className="flex shrink-0 flex-wrap items-center gap-2 border-b px-3 py-2">
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setStep(1)}
                            >
                                <ArrowLeft className="mr-1 size-4" />
                                Back
                            </Button>
                            <Input
                                value={name}
                                onChange={(event) =>
                                    setName(event.target.value)
                                }
                                className="h-9 max-w-xs font-medium sm:max-w-md"
                                aria-label="Layout name"
                            />
                            <div className="ml-auto flex flex-wrap items-center gap-1">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={undo}
                                    disabled={!canUndo}
                                    aria-label="Undo"
                                >
                                    <Undo2 className="size-4" />
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={redo}
                                    disabled={!canRedo}
                                    aria-label="Redo"
                                >
                                    <Redo2 className="size-4" />
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setAdvancedOpen(true)}
                                >
                                    <Settings2 className="mr-1 size-4" />
                                    Advanced
                                </Button>
                                <Button size="sm" onClick={() => setStep(3)}>
                                    Next
                                </Button>
                                {canManage ? (
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        onClick={save}
                                    >
                                        <Save className="mr-1 size-4" />
                                        Save
                                    </Button>
                                ) : null}
                            </div>
                        </header>

                        <div className="flex min-h-0 flex-1">
                            <aside
                                className={cn(
                                    'flex shrink-0 flex-col border-r bg-card transition-[width]',
                                    leftOpen ? 'w-[240px]' : 'w-10',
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
                                        onClick={() =>
                                            setLeftOpen((open) => !open)
                                        }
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
                                                setFieldSearch(
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="Search fields…"
                                            className="h-8 text-xs"
                                        />
                                        <label className="flex items-center gap-2 text-xs">
                                            <input
                                                type="checkbox"
                                                checked={applyNewToAllCopies}
                                                onChange={(event) =>
                                                    setApplyNewToAllCopies(
                                                        event.target.checked,
                                                    )
                                                }
                                            />
                                            Apply new fields to all copies
                                        </label>
                                        <>
                                            <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                                Field groups
                                            </p>
                                            <>
                                                {FIELD_GROUPS.map((group) => (
                                                    <Button
                                                        key={group.label}
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        className="h-8 w-full justify-start text-xs"
                                                        onClick={() =>
                                                            applyFieldGroup(
                                                                group,
                                                            )
                                                        }
                                                    >
                                                        {group.label}
                                                    </Button>
                                                ))}
                                            </>
                                        </>
                                        <>
                                            <div className="min-h-0 flex-1 overflow-y-auto border-t pt-2">
                                                {Object.entries(
                                                    groupedFields,
                                                ).map(([group, entries]) => (
                                                    <Collapsible
                                                        key={group}
                                                        open={
                                                            openGroups[group] ??
                                                            true
                                                        }
                                                        onOpenChange={(open) =>
                                                            setOpenGroups(
                                                                (prev) => ({
                                                                    ...prev,
                                                                    [group]:
                                                                        open,
                                                                }),
                                                            )
                                                        }
                                                    >
                                                        <CollapsibleTrigger className="flex w-full items-center gap-1 rounded px-1 py-1 text-left text-xs font-medium hover:bg-muted">
                                                            {(openGroups[
                                                                group
                                                            ] ?? true) ? (
                                                                <ChevronDown className="size-3.5 shrink-0" />
                                                            ) : (
                                                                <ChevronRight className="size-3.5 shrink-0" />
                                                            )}
                                                            {group}
                                                        </CollapsibleTrigger>
                                                        <CollapsibleContent className="space-y-0.5 pb-2 pl-1">
                                                            {entries.map(
                                                                ([
                                                                    key,
                                                                    meta,
                                                                ]) => (
                                                                    <button
                                                                        key={
                                                                            key
                                                                        }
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
                                                                        {
                                                                            meta.label
                                                                        }
                                                                        {meta.unit
                                                                            ? ` (${meta.unit})`
                                                                            : ''}
                                                                    </button>
                                                                ),
                                                            )}
                                                        </CollapsibleContent>
                                                    </Collapsible>
                                                ))}
                                            </div>
                                        </>
                                    </div>
                                ) : null}
                            </aside>

                            <section className="relative flex min-w-0 flex-1 flex-col bg-muted/50">
                                <div className="flex shrink-0 flex-wrap items-center gap-2 border-b bg-card px-2 py-1.5 text-xs">
                                    <Label
                                        htmlFor="active-copy"
                                        className="sr-only"
                                    >
                                        Active copy
                                    </Label>
                                    <select
                                        id="active-copy"
                                        className="h-8 rounded-md border border-input bg-transparent px-2"
                                        value={activeCopy}
                                        onChange={(event) =>
                                            setActiveCopy(event.target.value)
                                        }
                                    >
                                        {layoutJson.copies.map((copy) => (
                                            <option
                                                key={copy.key}
                                                value={copy.key}
                                            >
                                                {copy.name}
                                            </option>
                                        ))}
                                    </select>
                                    <>
                                        <label className="flex items-center gap-1">
                                            <input
                                                type="checkbox"
                                                checked={showSample}
                                                onChange={(event) =>
                                                    setShowSample(
                                                        event.target.checked,
                                                    )
                                                }
                                            />
                                            Sample text
                                        </label>
                                        <div className="ml-auto flex items-center gap-1">
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="outline"
                                                className="size-7"
                                                onClick={() =>
                                                    setZoom((value) =>
                                                        Math.max(
                                                            0.25,
                                                            Number(
                                                                (
                                                                    value - 0.1
                                                                ).toFixed(2),
                                                            ),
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
                                                            Number(
                                                                (
                                                                    value + 0.1
                                                                ).toFixed(2),
                                                            ),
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
                                    </>
                                </div>

                                {selected.length > 0 ? (
                                    <div
                                        className="z-20 flex shrink-0 flex-wrap items-center gap-1 border-b bg-card px-3 py-1.5"
                                        data-stationery-field-toolbar
                                        onPointerDown={(event) =>
                                            event.stopPropagation()
                                        }
                                        onMouseDown={(event) =>
                                            event.stopPropagation()
                                        }
                                        onClick={(event) =>
                                            event.stopPropagation()
                                        }
                                    >
                                        <span className="mr-1 text-xs text-muted-foreground">
                                            {selected.length === 1
                                                ? 'Selected field'
                                                : `${selected.length} fields`}
                                        </span>
                                        <Input
                                            type="number"
                                            min={6}
                                            max={24}
                                            step={0.5}
                                            className="h-8 w-16 text-xs"
                                            aria-label="Font size"
                                            value={
                                                selected.length === 1
                                                    ? selected[0].font_size_pt
                                                    : ''
                                            }
                                            placeholder={
                                                selected.length > 1
                                                    ? 'Size'
                                                    : undefined
                                            }
                                            onFocus={(event) =>
                                                event.stopPropagation()
                                            }
                                            onPointerDown={(event) =>
                                                event.stopPropagation()
                                            }
                                            onChange={(event) =>
                                                updateSelected({
                                                    font_size_pt: Number(
                                                        event.target.value,
                                                    ),
                                                })
                                            }
                                        />
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={
                                                selected.length === 1 &&
                                                selected[0].font_weight ===
                                                    'bold'
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            aria-label="Bold"
                                            onClick={() =>
                                                updateSelected({
                                                    font_weight:
                                                        selected[0]
                                                            ?.font_weight ===
                                                        'bold'
                                                            ? 'normal'
                                                            : 'bold',
                                                })
                                            }
                                        >
                                            <Bold className="size-4" />
                                        </Button>
                                        {(
                                            ['left', 'center', 'right'] as const
                                        ).map((align) => (
                                            <Button
                                                key={align}
                                                type="button"
                                                size="sm"
                                                variant={
                                                    selected.length === 1 &&
                                                    selected[0].align === align
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                aria-label={`${align} align`}
                                                onClick={() =>
                                                    updateSelected({ align })
                                                }
                                            >
                                                {align === 'left' ? (
                                                    <AlignLeft className="size-4" />
                                                ) : null}
                                                {align === 'center' ? (
                                                    <AlignCenter className="size-4" />
                                                ) : null}
                                                {align === 'right' ? (
                                                    <AlignRight className="size-4" />
                                                ) : null}
                                            </Button>
                                        ))}
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={applySelectedToAllCopies}
                                        >
                                            Apply to all copies
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="destructive"
                                            aria-label="Delete selected"
                                            onClick={removeSelected}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                ) : null}

                                <div
                                    ref={viewportRef}
                                    className="relative min-h-0 flex-1 overflow-auto"
                                >
                                    <div className="flex min-h-full min-w-full items-center justify-center p-8">
                                        <div className="inline-flex flex-col items-start">
                                            {showRulers ? (
                                                <>
                                                    <>
                                                        <div
                                                            className="flex"
                                                            style={{
                                                                marginLeft:
                                                                    RULER_PX,
                                                            }}
                                                        >
                                                            <>
                                                                <div
                                                                    style={{
                                                                        width: RULER_PX,
                                                                        height: RULER_PX,
                                                                    }}
                                                                    className="shrink-0 bg-muted"
                                                                />
                                                                <RulerTicks
                                                                    lengthMm={
                                                                        layoutJson
                                                                            .paper
                                                                            .width_mm
                                                                    }
                                                                    zoom={zoom}
                                                                    orientation="horizontal"
                                                                />
                                                            </>
                                                        </div>
                                                    </>
                                                </>
                                            ) : null}
                                            <div className="flex">
                                                {showRulers ? (
                                                    <RulerTicks
                                                        lengthMm={
                                                            layoutJson.paper
                                                                .height_mm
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
                                                            (event.clientY -
                                                                rect.top) /
                                                            (MM_PX * zoom);
                                                        addField(
                                                            dragKey,
                                                            xMm,
                                                            yMm,
                                                        );
                                                        setDragKey(null);
                                                    }}
                                                    onClick={
                                                        clearSelectionOnPaper
                                                    }
                                                >
                                                    {showBackground &&
                                                    layout?.reference_background_file_id ? (
                                                        <div
                                                            className="pointer-events-none absolute inset-0 bg-muted/30"
                                                            style={{
                                                                opacity:
                                                                    layoutJson
                                                                        .reference
                                                                        .opacity ??
                                                                    0.35,
                                                            }}
                                                        >
                                                            <span className="absolute inset-0 flex items-center justify-center text-xs text-muted-foreground">
                                                                Reference
                                                                background
                                                            </span>
                                                        </div>
                                                    ) : null}
                                                    {layoutJson.copies.map(
                                                        (copy) => (
                                                            <div
                                                                key={copy.key}
                                                                className={cn(
                                                                    'pointer-events-none absolute border border-dashed',
                                                                    copy.key ===
                                                                        activeCopy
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
                                                        ),
                                                    )}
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
                                                                region.max_rows ??
                                                                1;
                                                            const height =
                                                                region.height_mm ??
                                                                rowHeight *
                                                                    maxRows;
                                                            const width =
                                                                region.width_mm ??
                                                                170;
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
                                                                    key={
                                                                        region.id
                                                                    }
                                                                    className="pointer-events-none absolute border border-dotted border-violet-400/70 bg-violet-50/30"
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
                                                            const label =
                                                                showSample
                                                                    ? (sampleValues
                                                                          .values[
                                                                          field
                                                                              .field_key
                                                                      ] ??
                                                                      field.field_key)
                                                                    : (fieldCatalog[
                                                                          field
                                                                              .field_key
                                                                      ]
                                                                          ?.label ??
                                                                      field.field_key);
                                                            const isSelected =
                                                                selectedIds.includes(
                                                                    field.id,
                                                                );

                                                            return (
                                                                <button
                                                                    key={
                                                                        field.id
                                                                    }
                                                                    type="button"
                                                                    aria-pressed={
                                                                        isSelected
                                                                    }
                                                                    className={cn(
                                                                        'absolute overflow-visible border text-left outline-none',
                                                                        isSelected
                                                                            ? 'z-10 border-blue-600 bg-blue-50/90 ring-2 ring-blue-400'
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
                                                                        suppressPaperClearOnce();
                                                                    }}
                                                                    onPointerDown={(
                                                                        event,
                                                                    ) =>
                                                                        onFieldPointerDown(
                                                                            event,
                                                                            field,
                                                                        )
                                                                    }
                                                                    onPointerMove={
                                                                        onFieldPointerMove
                                                                    }
                                                                    onPointerUp={
                                                                        onFieldPointerUp
                                                                    }
                                                                    onPointerCancel={
                                                                        onFieldPointerUp
                                                                    }
                                                                >
                                                                    <span className="block h-full w-full overflow-hidden">
                                                                        {label}
                                                                    </span>
                                                                    {isSelected ? (
                                                                        <span
                                                                            role="presentation"
                                                                            aria-hidden
                                                                            className="absolute -right-1.5 -bottom-1.5 size-3 cursor-se-resize rounded-sm border border-blue-700 bg-white shadow-sm"
                                                                            onPointerDown={(
                                                                                event,
                                                                            ) =>
                                                                                onResizePointerDown(
                                                                                    event,
                                                                                    field,
                                                                                )
                                                                            }
                                                                            onPointerMove={
                                                                                onFieldPointerMove
                                                                            }
                                                                            onPointerUp={
                                                                                onFieldPointerUp
                                                                            }
                                                                            onPointerCancel={
                                                                                onFieldPointerUp
                                                                            }
                                                                        />
                                                                    ) : null}
                                                                </button>
                                                            );
                                                        })}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        </div>
                    </>
                ) : null}

                {step === 3 ? (
                    <>
                        <div className="min-h-0 flex-1 overflow-y-auto p-6">
                            <div className="mx-auto max-w-lg space-y-6">
                                <div>
                                    <h1 className="text-lg font-semibold">
                                        Test &amp; save
                                    </h1>
                                    <p className="text-sm text-muted-foreground">
                                        Preview on screen, fine-tune print
                                        alignment, then save your layout.
                                    </p>
                                </div>

                                {links.test_print ? (
                                    <div className="flex flex-col gap-2 sm:flex-row">
                                        <Button variant="outline" asChild>
                                            <a
                                                href={`${links.test_print}?marks=0`}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                Preview (no marks)
                                            </a>
                                        </Button>
                                        <Button variant="outline" asChild>
                                            <a
                                                href={`${links.test_print}?marks=1`}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                Test print (with marks)
                                            </a>
                                        </Button>
                                    </div>
                                ) : (
                                    <p className="rounded-md border border-dashed p-4 text-sm text-muted-foreground">
                                        Save the layout first to unlock test
                                        print links.
                                    </p>
                                )}

                                <div className="space-y-3 rounded-lg border p-4">
                                    <p className="text-sm font-medium">
                                        Fine alignment
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {describePrintOffset(printOffset)}
                                    </p>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            onClick={() => nudgePrint(-0.5, 0)}
                                            aria-label="Nudge left"
                                        >
                                            <ArrowLeft className="size-4" />
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            onClick={() => nudgePrint(0.5, 0)}
                                            aria-label="Nudge right"
                                        >
                                            <ArrowRight className="size-4" />
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            onClick={() => nudgePrint(0, -0.5)}
                                            aria-label="Nudge up"
                                        >
                                            <ArrowUp className="size-4" />
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="icon"
                                            onClick={() => nudgePrint(0, 0.5)}
                                            aria-label="Nudge down"
                                        >
                                            <ArrowDown className="size-4" />
                                        </Button>
                                    </div>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <div className="space-y-1">
                                            <Label htmlFor="offset-x">
                                                Horizontal (mm)
                                            </Label>
                                            <Input
                                                id="offset-x"
                                                type="number"
                                                step={0.5}
                                                value={printOffset.offset_x_mm}
                                                onChange={(event) =>
                                                    setPrintOffset({
                                                        offset_x_mm: Number(
                                                            event.target.value,
                                                        ),
                                                    })
                                                }
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="offset-y">
                                                Vertical (mm)
                                            </Label>
                                            <Input
                                                id="offset-y"
                                                type="number"
                                                step={0.5}
                                                value={printOffset.offset_y_mm}
                                                onChange={(event) =>
                                                    setPrintOffset({
                                                        offset_y_mm: Number(
                                                            event.target.value,
                                                        ),
                                                    })
                                                }
                                            />
                                        </div>
                                    </div>
                                </div>

                                {canManage && links.assign_default ? (
                                    <div className="space-y-2">
                                        <Label htmlFor="default-branch">
                                            Set as default for
                                        </Label>
                                        <select
                                            id="default-branch"
                                            className="flex h-10 w-full rounded-md border border-input bg-transparent px-3 text-sm"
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
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className="w-full"
                                            onClick={() =>
                                                router.post(
                                                    links.assign_default,
                                                    {
                                                        branch_id:
                                                            branchId || null,
                                                    },
                                                )
                                            }
                                        >
                                            Set as company / branch default
                                        </Button>
                                    </div>
                                ) : null}

                                {canManage ? (
                                    <Button className="w-full" onClick={save}>
                                        <Save className="mr-2 size-4" />
                                        Save layout
                                    </Button>
                                ) : null}

                                <Button
                                    variant="outline"
                                    className="w-full"
                                    asChild
                                >
                                    <Link href={links.index}>Done</Link>
                                </Button>
                            </div>
                        </div>
                        <footer className="shrink-0 border-t px-4 py-2">
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setStep(2)}
                            >
                                <ArrowLeft className="mr-1 size-4" />
                                Back to place fields
                            </Button>
                        </footer>
                    </>
                ) : null}
            </div>

            <AdvancedSettingsDialog
                open={advancedOpen}
                onOpenChange={setAdvancedOpen}
                layoutJson={layoutJson}
                selected={selected}
                snap={snap}
                showGrid={showGrid}
                showRulers={showRulers}
                showSample={showSample}
                showBackground={showBackground}
                onSnapChange={setSnap}
                onShowGridChange={setShowGrid}
                onShowRulersChange={setShowRulers}
                onShowSampleChange={setShowSample}
                onShowBackgroundChange={setShowBackground}
                onUpdateLayout={updateLayoutJson}
                onUpdateCopy={updateCopy}
                onUpdateSelected={updateSelected}
                exportUrl={links.export ?? ''}
                onImportLayoutJson={(imported) => pushHistory(imported)}
                hasBackground={Boolean(layout?.reference_background_file_id)}
            />
        </>
    );
}
