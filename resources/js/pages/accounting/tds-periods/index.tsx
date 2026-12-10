import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDateSmart } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type PeriodRow = {
    id: string;
    financial_year: string;
    period_label: string;
    status: string;
    locks_on: string | null;
    total_deducted: string;
    total_adjustments: string;
    tds_payable: string;
    tds_submitted: string;
    pending_liability: string;
    submission_date: string | null;
    challan_reference: string | null;
    urls: { lock: string; submit: string; reopen: string };
};

type Props = {
    periods: PeriodRow[];
    filters: { financial_year: string | null };
    financialYearOptions: string[];
    submissionDay: number;
    permissions: { can_manage: boolean };
    urls: { index: string; workspace: string };
};

type ActionMode = 'lock' | 'submit' | 'reopen';

export default function AccountingTdsPeriodsIndex({
    periods,
    filters,
    financialYearOptions,
    submissionDay,
    permissions,
    urls,
}: Props) {
    const [action, setAction] = useState<{
        id: string;
        mode: ActionMode;
    } | null>(null);

    return (
        <>
            <Head title="TDS Periods" />
            <AppIndexPage>
                <AppIndexListCard
                    title="TDS Period Management"
                    toolbar={<AccountingBackAction href={urls.workspace} />}
                >
                    <p className="mb-3 text-sm text-muted-foreground">
                        Company TDS locking / submission day:{' '}
                        <span className="font-medium text-foreground">
                            {submissionDay}
                        </span>{' '}
                        of the following month (Asia/Kolkata). Internal
                        submission tracking is not government filing.
                    </p>

                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            router.get(
                                urls.index,
                                {
                                    financial_year:
                                        (
                                            form.elements.namedItem(
                                                'financial_year',
                                            ) as HTMLSelectElement
                                        ).value || undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="financial_year">
                                Financial Year
                            </Label>
                            <select
                                id="financial_year"
                                name="financial_year"
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                defaultValue={filters.financial_year ?? ''}
                            >
                                <option value="">All years</option>
                                {financialYearOptions.map((fy) => (
                                    <option key={fy} value={fy}>
                                        {fy}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </AppIndexFilters>

                    <div className="mt-4 overflow-x-auto">
                        <table className="w-full min-w-[980px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Period
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        FY
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Deducted
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Adjustments
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Payable
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Submitted
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Pending
                                    </th>
                                    <th className="px-3 py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {periods.map((period) => (
                                    <tr
                                        key={period.id}
                                        className="border-b align-top last:border-0"
                                    >
                                        <td className="px-3 py-2 font-medium">
                                            {period.period_label}
                                            {period.locks_on ? (
                                                <div className="text-xs text-muted-foreground">
                                                    Locks{' '}
                                                    {formatDisplayDateSmart(
                                                        period.locks_on,
                                                    )}
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-2">
                                            {period.financial_year}
                                        </td>
                                        <td className="px-3 py-2 capitalize">
                                            {period.status}
                                            {period.challan_reference ? (
                                                <div className="text-xs text-muted-foreground">
                                                    {period.challan_reference}
                                                </div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(
                                                period.total_deducted,
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(
                                                period.total_adjustments,
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(period.tds_payable)}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(period.tds_submitted)}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(
                                                period.pending_liability,
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {!permissions.can_manage ? null : action?.id ===
                                              period.id ? (
                                                <Form
                                                    action={
                                                        action.mode === 'lock'
                                                            ? period.urls.lock
                                                            : action.mode ===
                                                                'submit'
                                                              ? period.urls
                                                                    .submit
                                                              : period.urls
                                                                    .reopen
                                                    }
                                                    method="post"
                                                    className="inline-flex w-72 flex-col items-end gap-2"
                                                >
                                                    {({
                                                        errors,
                                                        processing,
                                                    }) => (
                                                        <>
                                                            {action.mode ===
                                                            'submit' ? (
                                                                <>
                                                                    <div className="w-full space-y-1 text-left">
                                                                        <Label
                                                                            htmlFor={`tds-${period.id}`}
                                                                        >
                                                                            TDS
                                                                            Submitted
                                                                        </Label>
                                                                        <NumericInput
                                                                            decimals={
                                                                                2
                                                                            }
                                                                            min={
                                                                                0
                                                                            }
                                                                            id={`tds-${period.id}`}
                                                                            name="tds_submitted"
                                                                            required
                                                                            defaultValue={
                                                                                period.tds_payable
                                                                            }
                                                                        />
                                                                        <InputError
                                                                            message={
                                                                                errors.tds_submitted
                                                                            }
                                                                        />
                                                                    </div>
                                                                    <div className="w-full space-y-1 text-left">
                                                                        <Label
                                                                            htmlFor={`challan-${period.id}`}
                                                                        >
                                                                            Challan
                                                                            /
                                                                            Reference
                                                                        </Label>
                                                                        <Input
                                                                            id={`challan-${period.id}`}
                                                                            name="challan_reference"
                                                                            maxLength={
                                                                                191
                                                                            }
                                                                        />
                                                                    </div>
                                                                    <div className="w-full space-y-1 text-left">
                                                                        <Label
                                                                            htmlFor={`subdate-${period.id}`}
                                                                        >
                                                                            Submission
                                                                            Date
                                                                        </Label>
                                                                        <Input
                                                                            id={`subdate-${period.id}`}
                                                                            name="submission_date"
                                                                            type="date"
                                                                        />
                                                                    </div>
                                                                </>
                                                            ) : null}
                                                            <div className="w-full space-y-1 text-left">
                                                                <Label
                                                                    htmlFor={`remark-${period.id}`}
                                                                >
                                                                    Remark
                                                                    {action.mode ===
                                                                    'reopen'
                                                                        ? ' (required)'
                                                                        : ''}
                                                                </Label>
                                                                <Input
                                                                    id={`remark-${period.id}`}
                                                                    name="remark"
                                                                    required={
                                                                        action.mode ===
                                                                        'reopen'
                                                                    }
                                                                    maxLength={
                                                                        500
                                                                    }
                                                                />
                                                                <InputError
                                                                    message={
                                                                        errors.remark
                                                                    }
                                                                />
                                                            </div>
                                                            <div className="flex gap-2">
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    onClick={() =>
                                                                        setAction(
                                                                            null,
                                                                        )
                                                                    }
                                                                >
                                                                    Cancel
                                                                </Button>
                                                                <Button
                                                                    type="submit"
                                                                    size="sm"
                                                                    disabled={
                                                                        processing
                                                                    }
                                                                >
                                                                    Confirm
                                                                </Button>
                                                            </div>
                                                        </>
                                                    )}
                                                </Form>
                                            ) : (
                                                <div className="flex flex-wrap justify-end gap-2">
                                                    {period.status ===
                                                    'open' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                setAction({
                                                                    id: period.id,
                                                                    mode: 'lock',
                                                                })
                                                            }
                                                        >
                                                            Lock
                                                        </Button>
                                                    ) : null}
                                                    {period.status !==
                                                    'submitted' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            onClick={() =>
                                                                setAction({
                                                                    id: period.id,
                                                                    mode: 'submit',
                                                                })
                                                            }
                                                        >
                                                            Submit
                                                        </Button>
                                                    ) : null}
                                                    {period.status ===
                                                    'locked' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                setAction({
                                                                    id: period.id,
                                                                    mode: 'reopen',
                                                                })
                                                            }
                                                        >
                                                            Reopen
                                                        </Button>
                                                    ) : null}
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
