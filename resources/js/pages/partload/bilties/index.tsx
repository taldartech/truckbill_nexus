import { Head, Link, router } from '@inertiajs/react';
import {
    Archive,
    Ban,
    ClipboardList,
    Eye,
    FileSearch,
    Pencil,
    Plus,
    Printer,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
    IndexFilterSelect,
} from '@/components/index-filter-bar';
import { IndexHeaderAction } from '@/components/index-header-action';
import {
    PartloadBiltyActionDialog,
    type PartloadBiltyAction,
    type PartloadBiltyActionTarget,
} from '@/components/partload/partload-bilty-action-dialog';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { TablePagination } from '@/components/table-pagination';
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';
import { allDatesFlag } from '@/lib/index-filters';

type BiltyRow = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    status: string;
    status_label: string;
    from_station_name: string | null;
    to_station_name: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    billing_customer_name: string | null;
    freight_payment_term: string | null;
    freight_payment_term_label: string | null;
    package_count_total: number;
    charged_weight_total: string;
    freight_total: string | null;
    additional_charges_total: string | null;
    net_amount: string | null;
    show_url: string;
    edit_url: string | null;
    print_url: string;
    cancel_url: string | null;
    destroy_url: string | null;
};

type Props = {
    filters: {
        q: string;
        status: string;
        from_date: string;
        to_date: string;
        consignor_party_id: string;
        consignee_party_id: string;
        freight_payment_term: string;
    };
    filterOptions: {
        consignors: Array<{ id: string; name: string }>;
        consignees: Array<{ id: string; name: string }>;
        paymentTerms: Array<{ value: string; label: string }>;
    };
    statusOptions: Array<{ value: string; label: string }>;
    permissions: {
        can_create: boolean;
        can_view_freight: boolean;
    };
    bilties: {
        data: BiltyRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    urls: {
        index: string;
        create: string;
        pending_loading: string;
        reports: string;
        archived?: string;
        parties_options: string;
    };
};

function actionTargetFor(row: BiltyRow): PartloadBiltyActionTarget {
    return {
        biltyNumber: row.lr_number,
        biltyDate: row.lr_date,
        statusLabel: row.status_label,
        paymentTermLabel: row.freight_payment_term_label,
        from: row.from_station_name,
        to: row.to_station_name,
        consignor: row.consignor_name,
        consignee: row.consignee_name,
        billingCustomer: row.billing_customer_name,
        units: row.package_count_total,
        chargedWeightKg: row.charged_weight_total,
        netAmount: row.net_amount,
    };
}

function cellText(value: string | null | undefined): string {
    const trimmed = value?.trim() ?? '';
    return trimmed !== '' ? trimmed : '—';
}

export default function PartloadBiltiesIndex({
    filters,
    filterOptions,
    statusOptions,
    permissions,
    bilties,
    urls,
}: Props) {
    const [actionTarget, setActionTarget] = useState<{
        action: PartloadBiltyAction;
        row: BiltyRow;
    } | null>(null);
    const [actionProcessing, setActionProcessing] = useState(false);
    const [actionErrors, setActionErrors] = useState<string[]>([]);
    const [consignorPartyId, setConsignorPartyId] = useState(
        filters.consignor_party_id,
    );
    const [consigneePartyId, setConsigneePartyId] = useState(
        filters.consignee_party_id,
    );

    const columnCount = useMemo(
        () => (permissions.can_view_freight ? 9 : 8),
        [permissions.can_view_freight],
    );

    const statusBadgeLabel = (row: BiltyRow): string => {
        if (row.status === 'in_progress') {
            return 'In Transit';
        }

        return row.status_label;
    };

    const openAction = (action: PartloadBiltyAction, row: BiltyRow) => {
        setActionErrors([]);
        setActionTarget({ action, row });
    };

    const submitAction = (remark: string) => {
        if (!actionTarget) {
            return;
        }
        const { action, row } = actionTarget;
        const options = {
            preserveScroll: true,
            onStart: () => setActionProcessing(true),
            onFinish: () => setActionProcessing(false),
            onSuccess: () => setActionTarget(null),
            onError: (errors: Record<string, string>) =>
                setActionErrors([...new Set(Object.values(errors))]),
        };
        if (action === 'cancel' && row.cancel_url) {
            router.post(row.cancel_url, { remark }, options);
        } else if (action === 'delete' && row.destroy_url) {
            router.delete(row.destroy_url, { ...options, data: { remark } });
        }
    };

    return (
        <>
            <Head title="Partload Bilties" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Partload Bilties"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <IndexHeaderAction
                                href={urls.pending_loading}
                                icon={ClipboardList}
                            >
                                Pending Loading
                            </IndexHeaderAction>
                            <IndexHeaderAction
                                href={urls.reports}
                                icon={FileSearch}
                            >
                                Reports
                            </IndexHeaderAction>
                            {urls.archived ? (
                                <IndexHeaderAction
                                    href={urls.archived}
                                    icon={Archive}
                                >
                                    Archived Bilties
                                </IndexHeaderAction>
                            ) : null}
                            {permissions.can_create ? (
                                <IndexHeaderAction
                                    href={urls.create}
                                    icon={Plus}
                                    primary
                                >
                                    Add Bilty
                                </IndexHeaderAction>
                            ) : null}
                        </div>
                    }
                >
                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                {
                                    q: read('q') || undefined,
                                    status: read('status') || undefined,
                                    from_date: read('from_date') || undefined,
                                    to_date: read('to_date') || undefined,
                                    consignor_party_id:
                                        consignorPartyId || undefined,
                                    consignee_party_id:
                                        consigneePartyId || undefined,
                                    freight_payment_term:
                                        read('freight_payment_term') ||
                                        undefined,
                                    all_dates: allDatesFlag(
                                        read('from_date'),
                                        read('to_date'),
                                    ),
                                },
                                { preserveState: true },
                            )
                        }
                        onReset={() => {
                            setConsignorPartyId('');
                            setConsigneePartyId('');
                            router.get(
                                urls.index,
                                { all_dates: '1' },
                                { replace: true },
                            );
                        }}
                    >
                        <IndexFilterField label="Search" htmlFor="q">
                            <Input
                                id="q"
                                name="q"
                                defaultValue={filters.q}
                                placeholder="Bilty#, party, station"
                                className="h-9"
                            />
                        </IndexFilterField>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date}
                            toDefaultValue={filters.to_date}
                        />
                        <IndexFilterField>
                            <SearchablePartySelect
                                id="consignor_party_id"
                                name="consignor_party_id"
                                label="Consignor"
                                options={filterOptions.consignors}
                                searchUrl={urls.parties_options}
                                role="customer"
                                value={consignorPartyId}
                                onValueChange={setConsignorPartyId}
                                emptyMessage="No consignors found."
                            />
                        </IndexFilterField>
                        <IndexFilterField>
                            <SearchablePartySelect
                                id="consignee_party_id"
                                name="consignee_party_id"
                                label="Consignee"
                                options={filterOptions.consignees}
                                searchUrl={urls.parties_options}
                                role="customer"
                                value={consigneePartyId}
                                onValueChange={setConsigneePartyId}
                                emptyMessage="No consignees found."
                            />
                        </IndexFilterField>
                        <IndexFilterSelect
                            id="freight_payment_term"
                            label="Payment"
                            emptyLabel="All"
                            options={filterOptions.paymentTerms}
                            defaultValue={filters.freight_payment_term}
                        />
                        <IndexFilterSelect
                            id="status"
                            label="Status"
                            emptyLabel="Active"
                            options={statusOptions}
                            defaultValue={filters.status}
                        />
                    </IndexFilterBar>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[960px] text-left">
                            <thead>
                                <tr>
                                    <th>Bilty No.</th>
                                    <th>Date</th>
                                    <th>From</th>
                                    <th>To</th>
                                    <th>Consignor</th>
                                    <th>Consignee</th>
                                    {permissions.can_view_freight ? (
                                        <th className="text-right">Amount</th>
                                    ) : null}
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {bilties.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={columnCount}>
                                            <p className="app-index-empty">
                                                No bilties match the selected
                                                filters.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    bilties.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium whitespace-nowrap">
                                                <Link
                                                    href={row.show_url}
                                                    className="text-primary hover:underline"
                                                >
                                                    {row.lr_number}
                                                </Link>
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {formatDisplayDate(row.lr_date)}
                                            </td>
                                            <td
                                                className="max-w-[10rem] truncate"
                                                title={cellText(
                                                    row.from_station_name,
                                                )}
                                            >
                                                {cellText(
                                                    row.from_station_name,
                                                )}
                                            </td>
                                            <td
                                                className="max-w-[10rem] truncate"
                                                title={cellText(
                                                    row.to_station_name,
                                                )}
                                            >
                                                {cellText(row.to_station_name)}
                                            </td>
                                            <td
                                                className="max-w-[12rem] truncate"
                                                title={cellText(
                                                    row.consignor_name,
                                                )}
                                            >
                                                {cellText(row.consignor_name)}
                                            </td>
                                            <td
                                                className="max-w-[12rem] truncate"
                                                title={cellText(
                                                    row.consignee_name,
                                                )}
                                            >
                                                {cellText(row.consignee_name)}
                                            </td>
                                            {permissions.can_view_freight ? (
                                                <td className="text-right font-medium whitespace-nowrap tabular-nums">
                                                    {row.net_amount
                                                        ? formatAmount(
                                                              row.net_amount,
                                                          )
                                                        : '—'}
                                                </td>
                                            ) : null}
                                            <td>
                                                <span className="inline-flex rounded-md bg-muted px-2 py-0.5 text-xs font-medium">
                                                    {statusBadgeLabel(row)}
                                                </span>
                                            </td>
                                            <td>
                                                <div className="flex items-center justify-end gap-1">
                                                    <AppIconAction
                                                        href={row.show_url}
                                                        label="View Bilty"
                                                        icon={Eye}
                                                        variant="info"
                                                        size="sm"
                                                    />
                                                    {row.edit_url ? (
                                                        <AppIconAction
                                                            href={row.edit_url}
                                                            label="Edit Bilty"
                                                            icon={Pencil}
                                                            size="sm"
                                                        />
                                                    ) : null}
                                                    <AppIconAction
                                                        href={row.print_url}
                                                        label="Print Bilty"
                                                        icon={Printer}
                                                        size="sm"
                                                    />
                                                    {row.cancel_url ? (
                                                        <AppIconAction
                                                            label="Cancel Bilty"
                                                            icon={Ban}
                                                            variant="warning"
                                                            size="sm"
                                                            onClick={() =>
                                                                openAction(
                                                                    'cancel',
                                                                    row,
                                                                )
                                                            }
                                                        />
                                                    ) : null}
                                                    {row.destroy_url ? (
                                                        <AppIconAction
                                                            label="Delete Bilty"
                                                            icon={Trash2}
                                                            variant="destructive"
                                                            size="sm"
                                                            onClick={() =>
                                                                openAction(
                                                                    'delete',
                                                                    row,
                                                                )
                                                            }
                                                        />
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <TablePagination
                        baseUrl={urls.index}
                        meta={bilties.meta}
                        query={{
                            q: filters.q || undefined,
                            status: filters.status || undefined,
                            from_date: filters.from_date || undefined,
                            to_date: filters.to_date || undefined,
                            consignor_party_id:
                                filters.consignor_party_id || undefined,
                            consignee_party_id:
                                filters.consignee_party_id || undefined,
                            freight_payment_term:
                                filters.freight_payment_term || undefined,
                            all_dates: allDatesFlag(
                                filters.from_date,
                                filters.to_date,
                            ),
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>

            <PartloadBiltyActionDialog
                action={actionTarget?.action ?? 'cancel'}
                target={actionTarget ? actionTargetFor(actionTarget.row) : null}
                onOpenChange={(open) => {
                    if (!open) {
                        setActionTarget(null);
                    }
                }}
                processing={actionProcessing}
                errors={actionErrors}
                onConfirm={submitAction}
            />
        </>
    );
}
