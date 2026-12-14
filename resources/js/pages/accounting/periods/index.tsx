import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDateSmart } from '@/lib/dates';

type PeriodRow = {
    id: string;
    label: string;
    starts_on: string;
    ends_on: string;
    status: string;
    closed_at: string | null;
    urls: { close: string; reopen: string };
};

type Props = {
    periods: PeriodRow[];
    permissions: { can_lock: boolean };
    urls: { workspace: string };
};

export default function AccountingPeriodsIndex({
    periods,
    permissions,
    urls,
}: Props) {
    const [activeId, setActiveId] = useState<string | null>(null);

    return (
        <>
            <Head title="Financial Years" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Financial Years"
                    toolbar={<AccountingBackAction href={urls.workspace} />}
                >
                    <p className="border-b px-4 py-2 text-sm text-muted-foreground">
                        Closed periods reject new postings until reopened with
                        an audit remark.
                    </p>
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Financial Year
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Starts
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Ends
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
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
                                            FY {period.label}
                                        </td>
                                        <td className="px-3 py-2">
                                            {formatDisplayDateSmart(
                                                period.starts_on,
                                            )}
                                        </td>
                                        <td className="px-3 py-2">
                                            {formatDisplayDateSmart(
                                                period.ends_on,
                                            )}
                                        </td>
                                        <td className="px-3 py-2 capitalize">
                                            {period.status}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            {permissions.can_lock ? (
                                                activeId === period.id ? (
                                                    <Form
                                                        action={
                                                            period.status ===
                                                            'closed'
                                                                ? period.urls
                                                                      .reopen
                                                                : period.urls
                                                                      .close
                                                        }
                                                        method="post"
                                                        className="inline-flex max-w-sm flex-col items-end gap-2"
                                                    >
                                                        {({
                                                            errors,
                                                            processing,
                                                        }) => (
                                                            <>
                                                                <div className="w-full space-y-1 text-left">
                                                                    <Label
                                                                        htmlFor={`remark-${period.id}`}
                                                                    >
                                                                        Remark
                                                                    </Label>
                                                                    <Input
                                                                        id={`remark-${period.id}`}
                                                                        name="remark"
                                                                        required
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
                                                                            setActiveId(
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
                                                                        {period.status ===
                                                                        'closed'
                                                                            ? 'Confirm reopen'
                                                                            : 'Confirm close'}
                                                                    </Button>
                                                                </div>
                                                            </>
                                                        )}
                                                    </Form>
                                                ) : (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            setActiveId(
                                                                period.id,
                                                            )
                                                        }
                                                    >
                                                        {period.status ===
                                                        'closed'
                                                            ? 'Reopen'
                                                            : 'Close'}
                                                    </Button>
                                                )
                                            ) : null}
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
