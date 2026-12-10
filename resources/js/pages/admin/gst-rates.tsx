import { Form, Head, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
} from '@/components/form-confirmation/confirmation-layout';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate } from '@/lib/dates';
import { formatPercent } from '@/lib/display-format';

type GstRateRow = {
    id: string;
    label: string;
    rate_percent: string;
    version: number;
    is_active: boolean;
    effective_from: string | null;
    effective_to: string | null;
    deactivate_url: string;
};

type Props = {
    compliance_note: string;
    store_url: string;
    rates: GstRateRow[];
};

export default function AdminGstRates({
    compliance_note,
    store_url,
    rates,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const [deactivateTarget, setDeactivateTarget] = useState<GstRateRow | null>(
        null,
    );

    const columns = useMemo<DataTableColumn<GstRateRow>[]>(
        () => [
            {
                id: 'rate',
                header: 'GST rate',
                priority: 0,
                cell: (row) => (
                    <>
                        <div className="font-medium">{row.label}</div>
                        <div className="text-xs text-muted-foreground">
                            {formatPercent(row.rate_percent)}
                            {row.version > 1 ? ` · v${row.version}` : ''}
                        </div>
                    </>
                ),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_active ? 'active' : 'deactivated'}
                    />
                ),
            },
        ],
        [],
    );

    return (
        <>
            <Head title="GST rate master" />
            <PageShell title="GST rates" description={compliance_note}>
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList
                    errors={errors}
                    keys={['rate_percent', 'remark']}
                />

                <Form action={store_url} method="post">
                    <FormSection title="Create GST rate" columns={2}>
                        <div className="space-y-2">
                            <Label htmlFor="rate_percent" required>
                                GST rate (%)
                            </Label>
                            <NumericInput
                                decimals={3}
                                min={0}
                                max={100}
                                id="rate_percent"
                                name="rate_percent"
                                required
                                placeholder="18"
                            />
                        </div>
                        <div className="flex items-end">
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    name="is_active"
                                    value="1"
                                    defaultChecked
                                    className="size-4 rounded border border-input"
                                />
                                Active
                            </label>
                        </div>
                        <div className="space-y-2 md:col-span-2">
                            <Label htmlFor="remark">Remark</Label>
                            <Input
                                id="remark"
                                name="remark"
                                placeholder="Optional audit remark"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <Button type="submit" variant="default">
                                Create GST rate
                            </Button>
                        </div>
                    </FormSection>
                </Form>

                <div className="overflow-hidden rounded-xl border border-border bg-card shadow-xs">
                    <ResponsiveDataTable
                        caption="GST rates"
                        columns={columns}
                        rows={rates}
                        rowKey={(row) => row.id}
                        emptyTitle="No GST rates yet"
                        emptyDescription="Create a rate using the form above."
                        actions={(rate) =>
                            rate.is_active ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    onClick={() => setDeactivateTarget(rate)}
                                >
                                    Deactivate
                                </Button>
                            ) : (
                                <span className="text-muted-foreground">—</span>
                            )
                        }
                    />
                </div>
            </PageShell>

            <GstRateDeactivateDialog
                rate={deactivateTarget}
                onClose={() => setDeactivateTarget(null)}
            />
        </>
    );
}

function GstRateDeactivateDialog({
    rate,
    onClose,
}: {
    rate: GstRateRow | null;
    onClose: () => void;
}) {
    const visit = useConfirmationVisit();

    if (rate === null) {
        return null;
    }

    const otherErrors = errorMessages(visit.errors, ['remark']);

    return (
        <ConfirmationDialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    visit.clearErrors();
                    onClose();
                }
            }}
            tone="cancel"
            size="compact"
            title="Deactivate GST Rate"
            description={rate.label}
            confirmLabel="Confirm Deactivation"
            processing={visit.processing}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The GST rate"
                        errors={otherErrors}
                        outcome="deactivated"
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Deactivate Remark',
                placeholder: 'Reason for deactivating this GST rate',
                error: visit.errors.remark,
            }}
            onConfirm={(remark) =>
                visit.submit(
                    'post',
                    rate.deactivate_url,
                    { remark: remark ?? '' },
                    { onSuccess: onClose },
                )
            }
        >
            <ConfirmationInfoGrid
                columns={3}
                items={[
                    {
                        label: 'GST Rate',
                        value: (
                            <span className="font-bold text-sky-700 dark:text-sky-300">
                                {formatPercent(rate.rate_percent)}
                            </span>
                        ),
                    },
                    { label: 'Version', value: `v${rate.version}` },
                    {
                        label: 'Effective From',
                        value: formatDisplayDate(rate.effective_from),
                    },
                ]}
            />
            <ConfirmationNotice
                tone="danger"
                title="What happens next"
                items={[
                    'The rate is no longer offered for new GST selections.',
                    'Its history and audit trail are kept.',
                ]}
                testId="confirmation-consequences"
            />
        </ConfirmationDialog>
    );
}
