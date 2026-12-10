import { router } from '@inertiajs/react';
import { useState } from 'react';
import { AppFormGrid, AppFormSection } from '@/components/app-form-page';
import InputError from '@/components/input-error';
import { QuickAddGrid } from '@/components/quick-add-sheet';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { RadioGroup } from '@/components/ui/radio-group';
import type { TransporterAttrs } from '@/components/masters/party-master/party-master-types';
import {
    formatTdsPercent,
    type TransporterTdsPreview,
} from '@/components/masters/party-master/use-transporter-tds-preview';
import { formatPercent } from '@/lib/display-format';
import { cn } from '@/lib/utils';

const PAN_STATUS_OPTIONS = [
    { value: 'active', label: 'Active' },
    { value: 'inactive', label: 'Inactive' },
] as const;

const DECLARATION_RECEIVED_OPTIONS = [
    { value: '1', label: 'Yes' },
    { value: '0', label: 'No' },
] as const;

export type TdsRefreshInfo = {
    has_mismatch: boolean;
    stored_rate: string;
    calculated_rate: string;
    explanation?: string | null;
};

export type TransporterTdsPanelProps = {
    /** Payee role indexes (Truck Owner and/or Transporter) that all receive the same TDS attributes. */
    roleIndexes: number[];
    pan: string;
    setPan: (value: string) => void;
    transporter: TransporterAttrs;
    setTransporter: (
        updater: (current: TransporterAttrs) => TransporterAttrs,
    ) => void;
    errors: Record<string, string>;
    /** Shared engine preview; omitted when the live preview is unavailable. */
    preview?: TransporterTdsPreview;
    tdsRefresh?: TdsRefreshInfo | null;
    refreshTdsUrl?: string | null;
    idPrefix?: string;
    /** When true, render hidden `name` inputs for full-page Inertia form POST. */
    nativeForm?: boolean;
    /** Quick Add sheet: bare three-column grid inside the sheet's Tax and Compliance section. */
    variant?: 'page' | 'sheet';
};

export function TransporterTdsPanel({
    roleIndexes,
    pan,
    setPan,
    transporter,
    setTransporter,
    errors,
    preview,
    tdsRefresh = null,
    refreshTdsUrl = null,
    idPrefix = '',
    nativeForm = true,
    variant = 'page',
}: TransporterTdsPanelProps) {
    const [refreshing, setRefreshing] = useState(false);
    const attrName = (key: string) =>
        nativeForm ? `roles[${roleIndexes[0]}][attributes][${key}]` : undefined;
    /** A Party holding both payee roles stores one identical TDS profile on each. */
    const mirrorInputs = (key: string, value: string) =>
        nativeForm
            ? roleIndexes
                  .slice(1)
                  .map((index) => (
                      <input
                          key={index}
                          type="hidden"
                          name={`roles[${index}][attributes][${key}]`}
                          value={value}
                      />
                  ))
            : null;

    const isSheet = variant === 'sheet';
    const fullRow = isSheet ? 'col-span-full' : 'sm:col-span-2';
    const Grid = isSheet ? QuickAddGrid : AppFormGrid;

    const body = (
        <Grid cols={isSheet ? 3 : 2}>
            {nativeForm ? (
                <input type="hidden" name={attrName('pan')} value={pan} />
            ) : null}
            {mirrorInputs('pan', pan)}
            <div className="space-y-2">
                <Label htmlFor={`${idPrefix}transporter_pan`} required>
                    PAN
                </Label>
                <Input
                    id={`${idPrefix}transporter_pan`}
                    name={nativeForm ? 'pan' : undefined}
                    required
                    value={pan}
                    onChange={(event) =>
                        setPan(event.target.value.toUpperCase())
                    }
                    autoComplete="off"
                    className="uppercase"
                    maxLength={10}
                />
                <InputError message={errors.pan} />
            </div>
            <div className="space-y-2">
                <Label id={`${idPrefix}pan_status_label`} required>
                    PAN Status
                </Label>
                <RadioGroup
                    name={attrName('pan_status') ?? `${idPrefix}pan_status`}
                    labelledBy={`${idPrefix}pan_status_label`}
                    required
                    options={PAN_STATUS_OPTIONS}
                    value={transporter.pan_status}
                    invalid={Boolean(errors['roles.attributes.pan_status'])}
                    onValueChange={(value) =>
                        setTransporter((current) => ({
                            ...current,
                            pan_status: value as TransporterAttrs['pan_status'],
                        }))
                    }
                />
                {mirrorInputs('pan_status', transporter.pan_status)}
                <InputError message={errors['roles.attributes.pan_status']} />
            </div>
            <div className="space-y-2">
                <Label htmlFor={`${idPrefix}goods_vehicles_count`}>
                    Goods vehicles count
                </Label>
                <NumericInput
                    decimals={2}
                    min={0}
                    id={`${idPrefix}goods_vehicles_count`}
                    value={transporter.goods_vehicles_count}
                    onChange={(value) =>
                        setTransporter((current) => ({
                            ...current,
                            goods_vehicles_count: value,
                        }))
                    }
                />
                {nativeForm && transporter.goods_vehicles_count !== '' ? (
                    <input
                        type="hidden"
                        name={attrName('goods_vehicles_count')}
                        value={transporter.goods_vehicles_count}
                    />
                ) : null}
                {transporter.goods_vehicles_count !== ''
                    ? mirrorInputs(
                          'goods_vehicles_count',
                          transporter.goods_vehicles_count,
                      )
                    : null}
            </div>
            <div className="space-y-2">
                <Label id={`${idPrefix}declaration_label`} required>
                    Declaration Received
                </Label>
                <RadioGroup
                    name={attrName('declaration') ?? `${idPrefix}declaration`}
                    labelledBy={`${idPrefix}declaration_label`}
                    required
                    options={DECLARATION_RECEIVED_OPTIONS}
                    value={transporter.declaration}
                    invalid={Boolean(errors['roles.attributes.declaration'])}
                    onValueChange={(value) =>
                        setTransporter((current) => ({
                            ...current,
                            declaration:
                                value as TransporterAttrs['declaration'],
                        }))
                    }
                />
                {mirrorInputs('declaration', transporter.declaration)}
                <InputError message={errors['roles.attributes.declaration']} />
            </div>

            {preview ? (
                <div
                    className={cn(
                        'space-y-2 rounded-md border border-amber-400/50 bg-amber-50 p-3',
                        isSheet ? 'col-span-full @xl:col-span-2' : fullRow,
                    )}
                    data-testid="tds-preview-panel"
                    aria-live="polite"
                >
                    {preview.ready && preview.loading ? (
                        <p className="text-sm text-muted-foreground">
                            Calculating applicable TDS…
                        </p>
                    ) : null}
                    {preview.ready &&
                    !preview.loading &&
                    preview.applicableRate !== null ? (
                        <p
                            className="text-sm font-semibold text-amber-950"
                            data-testid="applicable-tds-rate"
                        >
                            Applicable TDS:{' '}
                            <span className="font-bold text-amber-800">
                                {formatTdsPercent(preview.applicableRate)}
                            </span>
                        </p>
                    ) : null}
                    {preview.ready && !preview.loading && preview.message ? (
                        <p className="text-sm text-muted-foreground">
                            {preview.message}
                        </p>
                    ) : null}
                    {!preview.ready ? (
                        <p className="text-sm text-muted-foreground">
                            Select PAN Status and Declaration Received to
                            preview the applicable TDS.
                        </p>
                    ) : null}
                    {preview.ready &&
                    !preview.loading &&
                    preview.applicableRate === null &&
                    !preview.message ? (
                        <p className="text-sm text-muted-foreground">
                            Update the TDS inputs to refresh the preview.
                        </p>
                    ) : null}
                </div>
            ) : null}

            {tdsRefresh?.has_mismatch && refreshTdsUrl ? (
                <div
                    className={cn(
                        'flex flex-wrap items-center justify-between gap-3 rounded-md border border-amber-400/50 bg-amber-50 p-3',
                        fullRow,
                    )}
                    data-testid="tds-refresh-banner"
                >
                    <div className="space-y-1 text-sm">
                        <p className="font-medium text-amber-950">
                            Stored Applicable TDS (
                            {formatPercent(tdsRefresh.stored_rate)}) differs
                            from current Applicable TDS (
                            {formatPercent(tdsRefresh.calculated_rate)}).
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={refreshing}
                        onClick={() => {
                            setRefreshing(true);
                            router.post(
                                refreshTdsUrl,
                                {},
                                {
                                    preserveScroll: true,
                                    onFinish: () => setRefreshing(false),
                                },
                            );
                        }}
                    >
                        {refreshing ? 'Refreshing…' : 'Refresh TDS %'}
                    </Button>
                </div>
            ) : null}

            <label className={cn('flex items-center gap-2 text-sm', fullRow)}>
                <input
                    type="checkbox"
                    checked={transporter.tds_override}
                    onChange={(event) =>
                        setTransporter((current) => ({
                            ...current,
                            tds_override: event.target.checked,
                        }))
                    }
                />
                Override applicable TDS
                {nativeForm ? (
                    <input
                        type="hidden"
                        name={attrName('tds_override')}
                        value={transporter.tds_override ? '1' : '0'}
                    />
                ) : null}
                {mirrorInputs(
                    'tds_override',
                    transporter.tds_override ? '1' : '0',
                )}
            </label>
            {transporter.tds_override ? (
                <>
                    <div className="space-y-2">
                        <Label htmlFor={`${idPrefix}tds_percentage`} required>
                            TDS %
                        </Label>
                        <Input
                            id={`${idPrefix}tds_percentage`}
                            required
                            value={transporter.tds_percentage}
                            onChange={(event) =>
                                setTransporter((current) => ({
                                    ...current,
                                    tds_percentage: event.target.value,
                                }))
                            }
                        />
                        {nativeForm && transporter.tds_percentage !== '' ? (
                            <input
                                type="hidden"
                                name={attrName('tds_percentage')}
                                value={transporter.tds_percentage}
                            />
                        ) : null}
                        {transporter.tds_percentage !== ''
                            ? mirrorInputs(
                                  'tds_percentage',
                                  transporter.tds_percentage,
                              )
                            : null}
                        <InputError
                            message={errors['roles.attributes.tds_percentage']}
                        />
                    </div>
                    <div
                        className={cn(
                            'space-y-2',
                            isSheet ? '@xl:col-span-2' : fullRow,
                        )}
                    >
                        <Label
                            htmlFor={`${idPrefix}tds_adjustment_remark`}
                            required
                        >
                            TDS adjustment remark
                        </Label>
                        <Input
                            id={`${idPrefix}tds_adjustment_remark`}
                            required
                            value={transporter.tds_adjustment_remark}
                            onChange={(event) =>
                                setTransporter((current) => ({
                                    ...current,
                                    tds_adjustment_remark: event.target.value,
                                }))
                            }
                        />
                        {nativeForm ? (
                            <input
                                type="hidden"
                                name={attrName('tds_adjustment_remark')}
                                value={transporter.tds_adjustment_remark}
                            />
                        ) : null}
                        {mirrorInputs(
                            'tds_adjustment_remark',
                            transporter.tds_adjustment_remark,
                        )}
                        <InputError
                            message={
                                errors['roles.attributes.tds_adjustment_remark']
                            }
                        />
                    </div>
                </>
            ) : nativeForm && transporter.tds_percentage !== '' ? (
                <>
                    <input
                        type="hidden"
                        name={attrName('tds_percentage')}
                        value={transporter.tds_percentage}
                    />
                    {mirrorInputs('tds_percentage', transporter.tds_percentage)}
                </>
            ) : null}
        </Grid>
    );

    if (isSheet) {
        return <div data-testid="transporter-tds-panel">{body}</div>;
    }

    return (
        <AppFormSection
            title="Payee TDS"
            description="PAN status, declaration and vehicle count drive the live applicable TDS preview."
            className="border-info/20"
        >
            <div data-testid="transporter-tds-panel">{body}</div>
        </AppFormSection>
    );
}
