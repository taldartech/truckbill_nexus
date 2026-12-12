import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    BookOpen,
    Eye,
    Pencil,
    Plus,
    Trash2,
    Upload,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { BookBalanceDialog } from '@/components/broker/book-balance-dialog';
import { MasterAuditRemarkDialog } from '@/components/masters/master-audit-remark-dialog';
import { TablePagination } from '@/components/table-pagination';
import { PartyBulkUploadDialog } from '@/components/masters/party-master/party-bulk-upload-dialog';
import { PartyRoleBadges } from '@/components/masters/party-master/party-role-badges';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatInr } from '@/lib/money';

type PartyRow = {
    id: string;
    name: string;
    contact_person: string | null;
    contact_number: string | null;
    gstin: string | null;
    city: string | null;
    state: string | null;
    status: 'active' | 'deleted';
    roles: string[];
    is_transporter?: boolean;
    book_balance?: string | null;
};

type Option = { value: string; label: string };

type Filters = {
    q: string;
    role: string;
    state_id: string;
    city: string;
    status: 'active' | 'deleted';
};

type Props = {
    permissions: {
        can_create: boolean;
        can_edit: boolean;
        can_delete: boolean;
    };
    filters: Filters;
    roleOptions: Option[];
    stateOptions: Option[];
    parties: {
        data: PartyRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    bookBalance?: {
        can_view: boolean;
        can_manage: boolean;
        today: string | null;
        bank_cash_accounts: Array<{
            id: string;
            name: string;
            account_kind?: string;
        }>;
        can_create_bank_cash: boolean;
    };
    links: {
        index: string;
        create: string;
        book_balance_store?: string | null;
        book_balance_context?: string | null;
        book_balance_index?: string | null;
        bank_cash_store?: string | null;
        bulk_upload_template?: string | null;
        bulk_upload?: string | null;
    };
};

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm sm:w-auto sm:min-w-[9rem]';

function activeQuery(filters: Filters): Record<string, string | undefined> {
    return {
        q: filters.q || undefined,
        role: filters.role || undefined,
        state_id: filters.state_id || undefined,
        city: filters.city || undefined,
        status: filters.status === 'deleted' ? 'deleted' : undefined,
    };
}

export default function PartiesIndex({
    permissions,
    filters,
    roleOptions,
    stateOptions,
    parties,
    bookBalance,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const [deleteRow, setDeleteRow] = useState<PartyRow | null>(null);
    const [deleteProcessing, setDeleteProcessing] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);
    const [bookBalanceParty, setBookBalanceParty] = useState<PartyRow | null>(
        null,
    );
    const [bulkUploadOpen, setBulkUploadOpen] = useState(false);
    const showBookBalanceCol = bookBalance?.can_view === true;
    const perPage = parties.meta.per_page ?? parties.data.length;
    const serialFrom =
        (Math.max(parties.meta.current_page, 1) - 1) * Math.max(perPage, 1) + 1;

    const roleLabel = (role: string) =>
        roleOptions.find((option) => option.value === role)?.label ?? role;

    const closeDeleteDialog = () => {
        setDeleteRow(null);
        setDeleteError(null);
        setDeleteProcessing(false);
    };

    return (
        <>
            <Head title="Parties" />
            <AppIndexPage>
                <AppIndexListCard
                    title={
                        <span className="flex flex-col gap-0.5">
                            <span>Manage Parties</span>
                            <span className="text-xs font-normal text-white/85">
                                Consignees / Customers
                            </span>
                        </span>
                    }
                    toolbar={
                        permissions.can_create ? (
                            <span className="flex flex-wrap items-center gap-2">
                                {links.bulk_upload &&
                                links.bulk_upload_template ? (
                                    <button
                                        type="button"
                                        className="app-index-header-btn"
                                        onClick={() => setBulkUploadOpen(true)}
                                    >
                                        <Upload className="h-3.5 w-3.5" />
                                        Bulk upload
                                    </button>
                                ) : null}
                                <Link
                                    href={links.create}
                                    className="app-index-header-btn"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    Create party
                                </Link>
                            </span>
                        ) : null
                    }
                >
                    {flash?.success ? (
                        <p
                            role="status"
                            className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-[#334155]"
                        >
                            {flash.success}
                        </p>
                    ) : null}

                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const data = new FormData(event.currentTarget);
                            const read = (key: string) => {
                                const value = data.get(key);
                                return typeof value === 'string'
                                    ? value.trim()
                                    : '';
                            };
                            router.get(
                                links.index,
                                activeQuery({
                                    q: read('q'),
                                    role: read('role'),
                                    state_id: read('state_id'),
                                    city: read('city'),
                                    status:
                                        read('status') === 'deleted'
                                            ? 'deleted'
                                            : 'active',
                                }),
                                { preserveState: true, replace: true },
                            );
                        }}
                    >
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="party-q">Search</Label>
                            <Input
                                id="party-q"
                                name="q"
                                defaultValue={filters.q}
                                placeholder="Name, contact, phone, GSTIN, PAN"
                                className="w-full sm:w-auto sm:min-w-[14rem]"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="party-role">Role</Label>
                            <select
                                id="party-role"
                                name="role"
                                defaultValue={filters.role}
                                className={SELECT_CLASS}
                            >
                                <option value="">All roles</option>
                                {roleOptions.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="party-state">State</Label>
                            <select
                                id="party-state"
                                name="state_id"
                                defaultValue={filters.state_id}
                                className={SELECT_CLASS}
                            >
                                <option value="">All states</option>
                                {stateOptions.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="party-city">City</Label>
                            <Input
                                id="party-city"
                                name="city"
                                defaultValue={filters.city}
                                placeholder="City"
                                className="w-full sm:w-auto sm:min-w-[9rem]"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="party-status">Status</Label>
                            <select
                                id="party-status"
                                name="status"
                                defaultValue={filters.status}
                                className={SELECT_CLASS}
                            >
                                <option value="active">Active</option>
                                <option value="deleted">Deleted</option>
                            </select>
                        </div>
                        <Button
                            type="submit"
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        >
                            Filter
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
                            <thead>
                                <tr>
                                    <th className="w-16">Sr No.</th>
                                    <th>Name</th>
                                    <th>Roles</th>
                                    <th>Mobile</th>
                                    <th>Location</th>
                                    <th>GST Number</th>
                                    {showBookBalanceCol ? (
                                        <th className="text-end">
                                            Book Balance
                                        </th>
                                    ) : null}
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {parties.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={showBookBalanceCol ? 9 : 8}
                                        >
                                            <p className="app-index-empty">
                                                No parties found for selected
                                                filters.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    parties.data.map((row, index) => (
                                        <tr key={row.id}>
                                            <td className="text-slate-600 tabular-nums">
                                                {serialFrom + index}
                                            </td>
                                            <td>
                                                <Link
                                                    href={`/parties/${row.id}`}
                                                    className="font-semibold text-[#0f766e] hover:underline"
                                                >
                                                    {row.name}
                                                </Link>
                                                {row.contact_person ? (
                                                    <div className="text-xs text-slate-500">
                                                        {row.contact_person}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td>
                                                <PartyRoleBadges
                                                    labels={row.roles.map(
                                                        roleLabel,
                                                    )}
                                                />
                                            </td>
                                            <td className="text-slate-600">
                                                {row.contact_number || 'N/A'}
                                            </td>
                                            <td className="text-slate-600">
                                                {[row.city, row.state]
                                                    .filter(Boolean)
                                                    .join(', ') || '—'}
                                            </td>
                                            <td className="font-mono text-xs text-slate-600">
                                                {row.gstin || 'N/A'}
                                            </td>
                                            {showBookBalanceCol ? (
                                                <td className="text-end font-medium tabular-nums">
                                                    {row.status === 'active' &&
                                                    row.is_transporter ? (
                                                        links.book_balance_index ? (
                                                            <Link
                                                                href={`${links.book_balance_index}?transporter_party_id=${row.id}`}
                                                                className="text-[#0f766e] hover:underline"
                                                            >
                                                                {row.book_balance !==
                                                                    null &&
                                                                row.book_balance !==
                                                                    undefined
                                                                    ? formatInr(
                                                                          row.book_balance,
                                                                      )
                                                                    : '—'}
                                                            </Link>
                                                        ) : row.book_balance !==
                                                              null &&
                                                          row.book_balance !==
                                                              undefined ? (
                                                            formatInr(
                                                                row.book_balance,
                                                            )
                                                        ) : (
                                                            '—'
                                                        )
                                                    ) : (
                                                        <span className="text-slate-400">
                                                            —
                                                        </span>
                                                    )}
                                                </td>
                                            ) : null}
                                            <td>
                                                <Badge
                                                    variant={
                                                        row.status === 'active'
                                                            ? 'outline'
                                                            : 'destructive'
                                                    }
                                                >
                                                    {row.status === 'active'
                                                        ? 'Active'
                                                        : 'Deleted'}
                                                </Badge>
                                            </td>
                                            <td>
                                                {row.status === 'active' ? (
                                                    <div className="flex items-center justify-end gap-1">
                                                        {row.is_transporter &&
                                                        bookBalance?.can_manage &&
                                                        links.book_balance_store ? (
                                                            <AppIconAction
                                                                icon={Wallet}
                                                                label="Book Balance"
                                                                type="button"
                                                                variant="primary"
                                                                onClick={() =>
                                                                    setBookBalanceParty(
                                                                        row,
                                                                    )
                                                                }
                                                            />
                                                        ) : null}
                                                        {row.is_transporter &&
                                                        bookBalance?.can_view &&
                                                        links.book_balance_index ? (
                                                            <AppIconAction
                                                                icon={BookOpen}
                                                                label="View Book Balance Statement"
                                                                href={`${links.book_balance_index}?transporter_party_id=${row.id}`}
                                                                variant="outline"
                                                            />
                                                        ) : null}
                                                        <AppIconAction
                                                            icon={Eye}
                                                            label="View party"
                                                            href={`/parties/${row.id}`}
                                                            variant="info"
                                                        />
                                                        <AppIconAction
                                                            icon={Pencil}
                                                            label="Edit party"
                                                            href={`/parties/${row.id}/edit`}
                                                            variant="warning"
                                                            visible={
                                                                permissions.can_edit
                                                            }
                                                        />
                                                        <AppIconAction
                                                            icon={Trash2}
                                                            label="Delete party"
                                                            type="button"
                                                            variant="destructive"
                                                            visible={
                                                                permissions.can_delete
                                                            }
                                                            onClick={() =>
                                                                setDeleteRow(
                                                                    row,
                                                                )
                                                            }
                                                        />
                                                    </div>
                                                ) : (
                                                    <p className="text-center text-xs text-slate-400">
                                                        —
                                                    </p>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="border-t border-[#e5e7eb] px-4 py-3">
                        <TablePagination
                            baseUrl={links.index}
                            meta={parties.meta}
                            query={activeQuery(filters)}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>

            <MasterAuditRemarkDialog
                open={deleteRow !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        closeDeleteDialog();
                    }
                }}
                title="Delete party?"
                description={deleteRow?.name ?? 'This party'}
                consequences={[
                    'The party is removed from active lists and selectors.',
                    'Existing Bilties, hires, invoices and audit history keep their party details.',
                ]}
                confirmLabel="Delete party"
                processing={deleteProcessing}
                errorMessage={deleteError}
                onConfirm={(remark) => {
                    if (!deleteRow) {
                        return;
                    }
                    setDeleteProcessing(true);
                    setDeleteError(null);
                    router.delete(`/parties/${deleteRow.id}`, {
                        data: { remark },
                        preserveScroll: true,
                        onSuccess: closeDeleteDialog,
                        onError: (errors) => {
                            setDeleteError(
                                Object.values(errors)[0] ??
                                    'The party could not be deleted.',
                            );
                        },
                        onFinish: () => setDeleteProcessing(false),
                    });
                }}
            />

            {bookBalance?.can_manage &&
            links.book_balance_store &&
            bookBalance.today ? (
                <BookBalanceDialog
                    open={bookBalanceParty !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setBookBalanceParty(null);
                        }
                    }}
                    transporter={
                        bookBalanceParty
                            ? {
                                  id: bookBalanceParty.id,
                                  name: bookBalanceParty.name,
                                  available_balance:
                                      bookBalanceParty.book_balance,
                              }
                            : null
                    }
                    contextUrl={links.book_balance_context}
                    storeUrl={links.book_balance_store}
                    bankCashAccounts={bookBalance.bank_cash_accounts}
                    bankCashStoreUrl={links.bank_cash_store}
                    canCreateBankCash={bookBalance.can_create_bank_cash}
                    today={bookBalance.today}
                    onRecorded={() => router.reload()}
                />
            ) : null}

            {links.bulk_upload && links.bulk_upload_template ? (
                <PartyBulkUploadDialog
                    open={bulkUploadOpen}
                    onOpenChange={setBulkUploadOpen}
                    templateUrl={links.bulk_upload_template}
                    uploadUrl={links.bulk_upload}
                    onSuccess={() => {
                        router.reload({ only: ['parties', 'flash'] });
                    }}
                />
            ) : null}
        </>
    );
}
