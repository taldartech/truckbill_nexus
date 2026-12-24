import { Form, Head, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import {
    AccountingReportExportActions,
    type AccountingReportExportUrls,
} from '@/components/accounting/accounting-report-export-actions';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type CentreRow = {
    id: string;
    name: string;
    code: string | null;
    kind: string;
    kind_label: string;
    parent_name: string | null;
    is_active: boolean;
};

type SummaryRow = {
    cost_centre_id: string;
    name: string;
    kind: string;
    debit: string;
    credit: string;
    net: string;
};

type Option = { value: string; label: string };

type Props = {
    centres: CentreRow[];
    summary: SummaryRow[];
    filters: { from_date: string | null; to_date: string | null };
    permissions: { can_create: boolean };
    kindOptions: Option[];
    parentOptions: Option[];
    urls: { store: string; index: string; workspace: string };
    export_urls?: AccountingReportExportUrls | null;
};

export default function AccountingCostCentresIndex({
    centres,
    summary,
    filters,
    permissions,
    kindOptions,
    parentOptions,
    urls,
    export_urls,
}: Props) {
    const [search, setSearch] = useState('');
    const visibleCentres = useMemo(() => {
        const needle = search.trim().toLowerCase();
        if (needle === '') {
            return centres;
        }

        return centres.filter(
            (centre) =>
                centre.name.toLowerCase().includes(needle) ||
                (centre.code?.toLowerCase().includes(needle) ?? false),
        );
    }, [centres, search]);

    return (
        <>
            <Head title="Cost centres" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Cost centres"
                    toolbar={
                        <>
                            {export_urls ? (
                                <AccountingReportExportActions
                                    exportUrls={export_urls}
                                />
                            ) : null}
                            <AccountingBackAction href={urls.workspace} />
                        </>
                    }
                >
                    <div className="space-y-4 p-4">
                        {permissions.can_create ? (
                            <Form
                                action={urls.store}
                                method="post"
                                className="grid gap-3 border-b pb-4 md:grid-cols-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="space-y-1 md:col-span-2">
                                            <Label htmlFor="name">Name</Label>
                                            <Input
                                                id="name"
                                                name="name"
                                                required
                                                maxLength={191}
                                            />
                                            <InputError message={errors.name} />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="code">Code</Label>
                                            <Input
                                                id="code"
                                                name="code"
                                                maxLength={64}
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="kind">Kind</Label>
                                            <select
                                                id="kind"
                                                name="kind"
                                                required
                                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                defaultValue="custom"
                                            >
                                                {kindOptions.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError message={errors.kind} />
                                        </div>
                                        <div className="space-y-1 md:col-span-2">
                                            <Label htmlFor="parent_id">
                                                Parent (optional)
                                            </Label>
                                            <select
                                                id="parent_id"
                                                name="parent_id"
                                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                defaultValue=""
                                            >
                                                <option value="">
                                                    — None —
                                                </option>
                                                {parentOptions.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="md:col-span-4">
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                Create Cost Centre
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        ) : null}

                        <div>
                            <Label htmlFor="cost-centre-search">Search</Label>
                            <Input
                                id="cost-centre-search"
                                type="search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Name or code"
                                className="mt-1 h-9 w-52"
                            />
                        </div>

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[720px] text-left text-sm">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            Name
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Code
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Kind
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Parent
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Status
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {visibleCentres.map((centre) => (
                                        <tr
                                            key={centre.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {centre.name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {centre.code ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {centre.kind_label}
                                            </td>
                                            <td className="px-3 py-2">
                                                {centre.parent_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {centre.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="mt-8">
                            <h3 className="mb-3 text-sm font-medium">
                                Summary
                            </h3>
                            <AppIndexFilters
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    const form = event.currentTarget;
                                    router.get(
                                        urls.index,
                                        {
                                            from_date:
                                                (
                                                    form.elements.namedItem(
                                                        'from_date',
                                                    ) as HTMLInputElement
                                                ).value || undefined,
                                            to_date:
                                                (
                                                    form.elements.namedItem(
                                                        'to_date',
                                                    ) as HTMLInputElement
                                                ).value || undefined,
                                        },
                                        { preserveState: true },
                                    );
                                }}
                            >
                                <div className="space-y-1">
                                    <Label htmlFor="from_date">From</Label>
                                    <Input
                                        id="from_date"
                                        name="from_date"
                                        type="date"
                                        defaultValue={filters.from_date ?? ''}
                                        className="h-9 w-52"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="to_date">To</Label>
                                    <Input
                                        id="to_date"
                                        name="to_date"
                                        type="date"
                                        defaultValue={filters.to_date ?? ''}
                                        className="h-9 w-52"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="outline"
                                >
                                    Apply
                                </Button>
                            </AppIndexFilters>

                            <div className="mt-3 overflow-x-auto">
                                <table className="w-full min-w-[640px] text-left text-sm">
                                    <thead className="border-b text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2 font-medium">
                                                Cost Centre
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Debit
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Credit
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Net
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {summary.map((row) => (
                                            <tr
                                                key={row.cost_centre_id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="px-3 py-2 font-medium">
                                                    {row.name}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatAmount(row.debit)}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatAmount(row.credit)}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatAmount(row.net)}
                                                </td>
                                            </tr>
                                        ))}
                                        {summary.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={4}
                                                    className="px-3 py-6 text-center text-muted-foreground"
                                                >
                                                    No posted allocations in
                                                    this period.
                                                </td>
                                            </tr>
                                        ) : null}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
