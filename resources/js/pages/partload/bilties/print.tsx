import type { ComponentProps } from 'react';
import { useMemo, useState } from 'react';
import LorryReceiptPrint from '@/pages/branch/lorry-receipts/print';
import { withLegacyPartloadLayoutVariant } from '@/lib/print-template';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type StationeryLayoutOption = {
    id: string;
    name: string;
    copies_per_sheet: number;
    paper_width_mm: number;
    paper_height_mm: number;
    orientation: string;
};

type CalibrationOption = {
    id: string;
    name: string;
    printer_label: string | null;
};

type Props = ComponentProps<typeof LorryReceiptPrint> & {
    stationery?: {
        layouts: StationeryLayoutOption[];
        default_layout_id: string | null;
        calibrations: CalibrationOption[];
    };
    urls: ComponentProps<typeof LorryReceiptPrint>['urls'] & {
        stationery_pdf?: string;
    };
};

export default function PartloadBiltyPrint(props: Props) {
    const printTemplate = withLegacyPartloadLayoutVariant(props.printTemplate);
    const layouts = props.stationery?.layouts ?? [];
    const hasDefaultStationery = Boolean(
        props.stationery?.default_layout_id && props.urls.stationery_pdf,
    );
    const defaultLayoutId =
        props.stationery?.default_layout_id ?? layouts[0]?.id ?? '';

    const [showLayoutPicker, setShowLayoutPicker] = useState(false);
    const [mode, setMode] = useState<'standard' | 'stationery'>(
        hasDefaultStationery ? 'stationery' : 'standard',
    );
    const [layoutId, setLayoutId] = useState(defaultLayoutId);

    const stationeryHref = useMemo(() => {
        if (!props.urls.stationery_pdf || !layoutId) {
            return null;
        }
        const url = new URL(props.urls.stationery_pdf, window.location.origin);
        url.searchParams.set('layout', layoutId);
        return `${url.pathname}${url.search}`;
    }, [props.urls.stationery_pdf, layoutId]);

    const defaultLayoutName =
        layouts.find((layout) => layout.id === defaultLayoutId)?.name ??
        'Default stationery';

    // One-click stationery: when a default layout exists, open PDF immediately path.
    if (hasDefaultStationery && mode === 'stationery' && !showLayoutPicker) {
        return (
            <div className="space-y-3">
                <div className="mx-auto flex max-w-5xl flex-wrap items-center gap-3 rounded-md border border-border bg-muted/30 p-3 print:hidden">
                    <p className="text-sm">
                        Pre-printed stationery:{' '}
                        <span className="font-medium">{defaultLayoutName}</span>
                    </p>
                    {stationeryHref ? (
                        <Button asChild>
                            <a
                                href={stationeryHref}
                                target="_blank"
                                rel="noreferrer"
                            >
                                Print
                            </a>
                        </Button>
                    ) : null}
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setShowLayoutPicker(true)}
                    >
                        Change print layout
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setMode('standard')}
                    >
                        Standard print
                    </Button>
                    <p className="basis-full text-xs text-muted-foreground">
                        Print at Actual Size / 100%. Fit to Page must be off.
                    </p>
                </div>
                <div className="mx-auto max-w-5xl rounded-md border border-dashed border-border p-6 text-sm text-muted-foreground print:hidden">
                    Use Print to open the data-only PDF for your pre-printed
                    forms. Standard branded preview is available via Standard
                    print.
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-3">
            {layouts.length > 0 ? (
                <div className="mx-auto flex max-w-5xl flex-wrap items-end gap-3 rounded-md border border-border bg-muted/30 p-3 print:hidden">
                    <div className="space-y-1">
                        <Label htmlFor="print-mode">Print mode</Label>
                        <select
                            id="print-mode"
                            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            value={mode}
                            onChange={(event) =>
                                setMode(
                                    event.target.value as
                                        | 'standard'
                                        | 'stationery',
                                )
                            }
                        >
                            <option value="standard">Standard print</option>
                            <option value="stationery">
                                Pre-printed stationery
                            </option>
                        </select>
                    </div>
                    {mode === 'stationery' ? (
                        <>
                            <div className="space-y-1">
                                <Label htmlFor="stationery-layout">
                                    Layout
                                </Label>
                                <select
                                    id="stationery-layout"
                                    className="h-9 min-w-56 rounded-md border border-input bg-background px-2 text-sm"
                                    value={layoutId}
                                    onChange={(event) =>
                                        setLayoutId(event.target.value)
                                    }
                                >
                                    {layouts.map((layout) => (
                                        <option
                                            key={layout.id}
                                            value={layout.id}
                                        >
                                            {layout.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            {stationeryHref ? (
                                <Button asChild>
                                    <a
                                        href={stationeryHref}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Print
                                    </a>
                                </Button>
                            ) : null}
                            {hasDefaultStationery ? (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => {
                                        setLayoutId(defaultLayoutId);
                                        setShowLayoutPicker(false);
                                    }}
                                >
                                    Use default
                                </Button>
                            ) : null}
                        </>
                    ) : null}
                </div>
            ) : null}
            {mode === 'standard' ? (
                <LorryReceiptPrint {...props} printTemplate={printTemplate} />
            ) : (
                <div className="mx-auto max-w-5xl rounded-md border border-dashed border-border p-6 text-sm text-muted-foreground print:hidden">
                    Choose a layout and click Print to open the data-only PDF.
                </div>
            )}
        </div>
    );
}
