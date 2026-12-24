import { Form, Head, Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import {
    AccountingReportExportActions,
    type AccountingReportExportUrls,
} from '@/components/accounting/accounting-report-export-actions';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type GroupRow = {
    id: string;
    name: string;
    nature: string;
    nature_label: string;
    parent_name: string | null;
    is_system: boolean;
    sort_order: number;
    child_count: number;
};

type Option = { value: string; label: string };

type Props = {
    groups: GroupRow[];
    permissions: { can_create: boolean };
    natureOptions: Option[];
    parentOptions: Option[];
    urls: { store: string; workspace: string; ledgers: string };
    export_urls?: AccountingReportExportUrls | null;
};

export default function AccountingAccountGroupsIndex({
    groups,
    permissions,
    natureOptions,
    parentOptions,
    urls,
    export_urls,
}: Props) {
    const [search, setSearch] = useState('');
    const visibleGroups = useMemo(() => {
        const needle = search.trim().toLowerCase();
        if (needle === '') {
            return groups;
        }

        return groups.filter((group) =>
            group.name.toLowerCase().includes(needle),
        );
    }, [groups, search]);

    return (
        <>
            <Head title="Account groups" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Account groups"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {export_urls ? (
                                <AccountingReportExportActions
                                    exportUrls={export_urls}
                                />
                            ) : null}
                            <Button asChild size="sm" variant="outline">
                                <Link href={urls.ledgers}>Ledgers</Link>
                            </Button>
                            <AccountingBackAction href={urls.workspace} />
                        </div>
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
                                            <Label htmlFor="name">
                                                Group Name
                                            </Label>
                                            <Input
                                                id="name"
                                                name="name"
                                                required
                                                maxLength={191}
                                            />
                                            <InputError message={errors.name} />
                                        </div>
                                        <div className="space-y-1">
                                            <Label htmlFor="nature">
                                                Nature
                                            </Label>
                                            <select
                                                id="nature"
                                                name="nature"
                                                required
                                                className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                defaultValue="asset"
                                            >
                                                {natureOptions.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                message={errors.nature}
                                            />
                                        </div>
                                        <div className="space-y-1">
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
                                            <InputError
                                                message={errors.parent_id}
                                            />
                                        </div>
                                        <div className="md:col-span-4">
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                Create group
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        ) : null}

                        <div>
                            <Label htmlFor="account-group-search">Search</Label>
                            <Input
                                id="account-group-search"
                                type="search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Group name"
                                className="mt-1 h-9 w-52"
                            />
                        </div>

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[720px] text-left text-sm">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            Group
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Nature
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Parent
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Type
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Children
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {visibleGroups.map((group) => (
                                        <tr
                                            key={group.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {group.name}
                                            </td>
                                            <td className="px-3 py-2">
                                                {group.nature_label}
                                            </td>
                                            <td className="px-3 py-2">
                                                {group.parent_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {group.is_system
                                                    ? 'System'
                                                    : 'Custom'}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {group.child_count}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
