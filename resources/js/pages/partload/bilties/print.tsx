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
    const calibrations = props.stationery?.calibrations ?? [];
    const [mode, setMode] = useState<'standard' | 'stationery'>(
        layouts.length > 0 && props.stationery?.default_layout_id
            ? 'stationery'
            : 'standard',
    );
    const [layoutId, setLayoutId] = useState(
        props.stationery?.default_layout_id ?? layouts[0]?.id ?? '',
    );
    const [calibrationId, setCalibrationId] = useState(
        calibrations[0]?.id ?? '',
    );

    const stationeryHref = useMemo(() => {
        if (!props.urls.stationery_pdf || !layoutId) {
            return null;
        }
        const url = new URL(props.urls.stationery_pdf, window.location.origin);
        url.searchParams.set('layout', layoutId);
        if (calibrationId) {
            url.searchParams.set('calibration', calibrationId);
        }
        return `${url.pathname}${url.search}`;
    }, [props.urls.stationery_pdf, layoutId, calibrationId]);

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
                                Pre-printed stationery (data only)
                            </option>
                        </select>
                    </div>
                    {mode === 'stationery' ? (
                        <>
                            <div className="space-y-1">
                                <Label htmlFor="stationery-layout">
                                    Stationery layout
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
                                            {layout.name} (
                                            {layout.copies_per_sheet} copy
                                            {layout.copies_per_sheet === 1
                                                ? ''
                                                : 'ies'}
                                            )
                                        </option>
                                    ))}
                                </select>
                            </div>
                            {calibrations.length > 0 ? (
                                <div className="space-y-1">
                                    <Label htmlFor="stationery-calibration">
                                        Calibration profile
                                    </Label>
                                    <select
                                        id="stationery-calibration"
                                        className="h-9 min-w-48 rounded-md border border-input bg-background px-2 text-sm"
                                        value={calibrationId}
                                        onChange={(event) =>
                                            setCalibrationId(event.target.value)
                                        }
                                    >
                                        <option value="">None</option>
                                        {calibrations.map((profile) => (
                                            <option
                                                key={profile.id}
                                                value={profile.id}
                                            >
                                                {profile.name}
                                                {profile.printer_label
                                                    ? ` (${profile.printer_label})`
                                                    : ''}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : null}
                            {stationeryHref ? (
                                <Button asChild>
                                    <a
                                        href={stationeryHref}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Open data-only PDF
                                    </a>
                                </Button>
                            ) : null}
                            <p className="basis-full text-xs text-muted-foreground">
                                Print at Actual Size / 100%. Disable Fit to
                                Page. Data-only PDFs never include stationery
                                backgrounds or static labels.
                            </p>
                        </>
                    ) : null}
                </div>
            ) : null}
            {mode === 'standard' ? (
                <LorryReceiptPrint {...props} printTemplate={printTemplate} />
            ) : (
                <div className="mx-auto max-w-5xl rounded-md border border-dashed border-border p-6 text-sm text-muted-foreground print:hidden">
                    Standard branded preview is hidden in stationery mode. Use
                    Open data-only PDF to verify alignment on blank paper before
                    loading pre-printed forms.
                </div>
            )}
        </div>
    );
}
