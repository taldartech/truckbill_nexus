import { Head, Link, router, usePage } from '@inertiajs/react';
import { Download } from 'lucide-react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import {
    formatAmount,
    formatPercent,
    formatWeightMt,
} from '@/lib/display-format';
import { cn } from '@/lib/utils';

type ReportKey =
    | 'dispatch'
    | 'transporter'
    | 'pending_memo'
    | 'pending_invoice'
    | 'vouchers'
    | 'tds'
    | 'shortage_damage'
    | 'consignor_consignee'
    | 'invoice'
    | 'profitability'
    | 'party_pending_invoice'
    | 'party_ledger'
    | 'eway_bill'
    | 'pump'
    | 'transporter_master'
    | 'bank'
    | 'cash'
    | 'lr_copy'
    | 'memo_copy'
    | 'party_bill';

type SummaryMetric = {
    label: string;
    value: string;
    format: 'count' | 'amount' | 'weight_mt';
    tone: 'neutral' | 'positive' | 'negative' | 'info';
};

type ColumnSpec = {
    key: string;
    label: string;
    format: 'text' | 'amount' | 'weight_mt' | 'percent' | 'badge';
    align: 'left' | 'right';
    link_key?: string;
};

type ReportRow = Record<string, unknown> & {
    id: string;
    _links?: Record<string, string>;
};

type Props = {
    report: {
        report: ReportKey;
        title: string;
        description: string;
        generated?: boolean;
        summary: SummaryMetric[];
        columns: ColumnSpec[];
        rows: ReportRow[];
        lr_copy?: {
            lr_options: Array<{
                id: string;
                lr_number: string;
                customer_id: string;
                lr_date: string;
            }>;
            selected_lr: {
                id: string;
                lr_number: string;
                print_url: string;
                export_url: string;
            } | null;
        };
        memo_copy?: {
            memos: Array<{ memo_number: string; customer_id: string }>;
            selected_memo: string;
            selected_customer_id: string;
            company: { name: string; address: string; phone: string };
            customer: { name: string; address: string } | null;
            date: string;
            summary_rows: Array<{
                lane: string;
                weight: number;
                amount: number;
            }>;
            rows: Array<{
                truck_no: string;
                from_place: string;
                to_place: string;
                lr_number: string;
                lr_date: string;
                lane: string;
                loading_mt: number;
                unloading_mt: number;
                rate: number;
                damage: number;
                shortage: number;
                amount: number;
            }>;
            totals: {
                loading_mt: number;
                unloading_mt: number;
                damage: number;
                shortage: number;
                amount: number;
            };
        };
        party_bill?: {
            invoice_options: Array<{
                id: string;
                invoice_number: string;
                customer_id: string;
                customer_name: string;
            }>;
            selected_invoice_id: string;
            meta: {
                company_name: string;
                company_address: string;
                company_pan: string;
                company_gstin: string;
                customer_name: string;
                customer_address: string;
                customer_gstin: string;
                customer_pan: string;
                customer_state: string;
                bill_no: string;
                bill_date: string;
                reverse_charge: string;
                sac_code: string;
                total_amount: string;
                print_url: string;
            } | null;
        };
    };
    filters: {
        report: ReportKey;
        from_date: string;
        to_date: string;
        balance_as_on_date?: string;
        party_id: string;
        consignor_id?: string;
        consignee_id?: string;
        customer_id?: string;
        transporter_id?: string;
        vehicle_id?: string;
        reference_by?: string;
        memo_number?: string;
        branch_id?: string;
        profit_loss?: string;
        invoice_id?: string;
        payment_mode: string;
        status: string;
        search: string;
    };
    options: {
        parties: Array<{ id: string; name: string }>;
        pumps?: Array<{ id: string; name: string }>;
        customers?: Array<{ id: string; name: string }>;
        transporters?: Array<{ id: string; name: string }>;
        references?: string[];
        paymentModes: Array<{ value: string; label: string }>;
        voucherStatuses: Array<{ value: string; label: string }>;
        vehicles?: Array<{ id: string; registration_number: string }>;
        branches?: Array<{ id: string; name: string }>;
    };
    permissions: {
        can_view_freight: boolean;
    };
    urls: {
        index: string;
        export: string;
    };
    date_defaults?: {
        from_date: string;
        to_date: string;
    } | null;
};

const REPORT_TABS: Array<{ key: ReportKey; label: string }> = [
    { key: 'dispatch', label: 'Dispatch' },
    { key: 'transporter', label: 'Transporter Report' },
    { key: 'pending_memo', label: 'Pending Memo / POD' },
    { key: 'pending_invoice', label: 'Pending Invoice' },
    { key: 'tds', label: 'TDS & Declarations' },
    { key: 'shortage_damage', label: 'Shortage & Damage' },
    { key: 'consignor_consignee', label: 'Consignor / Consignee' },
    { key: 'profitability', label: 'Profitability' },
    { key: 'party_pending_invoice', label: 'Party Pending Invoices' },
    { key: 'party_ledger', label: 'Party Ledger' },
    { key: 'eway_bill', label: 'E-Way Bills' },
    { key: 'pump', label: 'Diesel / Pump' },
    { key: 'transporter_master', label: 'Transporter Master' },
    { key: 'bank', label: 'Bank Register' },
    { key: 'cash', label: 'Cash Register' },
    { key: 'memo_copy', label: 'Memo Copy' },
    { key: 'party_bill', label: 'Party Bill' },
];

function formatSummaryValue(metric: SummaryMetric): string {
    if (metric.format === 'amount') {
        return metric.value === '—' ? '—' : formatAmount(metric.value);
    }
    if (metric.format === 'weight_mt') {
        return formatWeightMt(metric.value);
    }

    return metric.value;
}

function formatCellValue(value: unknown, format: ColumnSpec['format']): string {
    if (
        value === null ||
        value === undefined ||
        value === '' ||
        (typeof value !== 'string' &&
            typeof value !== 'number' &&
            typeof value !== 'boolean')
    ) {
        return '—';
    }
    const raw = String(value);
    if (format === 'amount') {
        return formatAmount(raw);
    }
    if (format === 'weight_mt') {
        return formatWeightMt(raw);
    }
    if (format === 'percent') {
        return formatPercent(raw);
    }

    return raw;
}

function buildExportUrl(baseUrl: string, filters: Props['filters']): string {
    const params = new URLSearchParams();
    params.set('report', filters.report);
    if (filters.from_date) {
        params.set('from_date', filters.from_date);
    }
    if (filters.to_date) {
        params.set('to_date', filters.to_date);
    }
    if (filters.balance_as_on_date) {
        params.set('balance_as_on_date', filters.balance_as_on_date);
    }
    if (filters.party_id) {
        params.set('party_id', filters.party_id);
    }
    if (filters.consignor_id) {
        params.set('consignor_id', filters.consignor_id);
    }
    if (filters.consignee_id) {
        params.set('consignee_id', filters.consignee_id);
    }
    if (filters.customer_id) {
        params.set('customer_id', filters.customer_id);
    }
    if (filters.transporter_id) {
        params.set('transporter_id', filters.transporter_id);
    }
    if (filters.vehicle_id) {
        params.set('vehicle_id', filters.vehicle_id);
    }
    if (filters.reference_by) {
        params.set('reference_by', filters.reference_by);
    }
    if (filters.memo_number) {
        params.set('memo_number', filters.memo_number);
    }
    if (filters.profit_loss) {
        params.set('profit_loss', filters.profit_loss);
    }
    if (filters.invoice_id) {
        params.set('invoice_id', filters.invoice_id);
    }
    if (filters.payment_mode) {
        params.set('payment_mode', filters.payment_mode);
    }
    if (filters.status) {
        params.set('status', filters.status);
    }
    if (filters.search) {
        params.set('search', filters.search);
    }

    return `${baseUrl}?${params.toString()}`;
}

export default function BrokerReportsIndex({
    report,
    filters,
    options,
    urls,
    date_defaults = null,
}: Props) {
    const { flash } = usePage<{
        flash?: { error?: string | null; success?: string | null };
    }>().props;

    const switchTab = (tab: ReportKey) => {
        // Fresh tab: show date defaults in the form, but do not generate until Apply.
        router.get(urls.index, { report: tab });
    };

    const exportHref = buildExportUrl(urls.export, filters);
    const usesDateApply =
        report.report !== 'memo_copy' && report.report !== 'party_bill';
    const fromDateValue =
        filters.from_date ||
        (usesDateApply ? (date_defaults?.from_date ?? '') : '');
    const toDateValue =
        filters.to_date ||
        (usesDateApply ? (date_defaults?.to_date ?? '') : '');

    return (
        <>
            <Head title={`Broker Reports · ${report.title}`} />
            <AppIndexPage className="broker-reports-index">
                {flash?.error ? (
                    <div className="mb-3 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {flash.error}
                    </div>
                ) : null}
                <div className="mb-3 flex flex-wrap gap-1.5" role="tablist">
                    {REPORT_TABS.map((tab) => {
                        const active = tab.key === report.report;

                        return (
                            <Button
                                key={tab.key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                size="sm"
                                variant={active ? 'default' : 'outline'}
                                data-testid={`broker-report-tab-${tab.key}`}
                                onClick={() => switchTab(tab.key)}
                            >
                                {tab.label}
                            </Button>
                        );
                    })}
                </div>

                <AppIndexListCard
                    title={report.title}
                    toolbar={
                        <div className="flex items-center gap-2">
                            {report.party_bill?.meta?.print_url ? (
                                <Button asChild size="sm" variant="destructive">
                                    <a
                                        href={report.party_bill.meta.print_url}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        PDF
                                    </a>
                                </Button>
                            ) : null}
                            {report.report === 'memo_copy' &&
                            (filters.memo_number ||
                                report.memo_copy?.selected_memo) ? (
                                <Button asChild size="sm" variant="destructive">
                                    <a
                                        href={`/broker/reports/memo-copy-print?memo_number=${encodeURIComponent(filters.memo_number ?? report.memo_copy?.selected_memo ?? '')}&customer_id=${encodeURIComponent(filters.customer_id ?? '')}`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        PDF
                                    </a>
                                </Button>
                            ) : null}
                            {((usesDateApply && report.generated !== false) ||
                                (!usesDateApply &&
                                    (report.report !== 'party_bill' ||
                                        Boolean(report.party_bill?.meta)))) &&
                            (report.report !== 'memo_copy' ||
                                Boolean(
                                    filters.memo_number ||
                                    report.memo_copy?.selected_memo,
                                )) ? (
                                <Button
                                    asChild
                                    size="sm"
                                    variant="secondary"
                                    data-testid="broker-report-export-csv"
                                >
                                    <a href={exportHref}>
                                        <Download
                                            className="mr-1.5 size-3.5"
                                            aria-hidden
                                        />
                                        Export CSV
                                    </a>
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <AppIndexFilters
                        className="app-index-filters--legacy"
                        onSubmit={(event) => {
                            event.preventDefault();
                            const data = new FormData(event.currentTarget);
                            router.get(urls.index, {
                                report: report.report,
                                from_date:
                                    (data.get('from_date') as string) ||
                                    undefined,
                                to_date:
                                    (data.get('to_date') as string) ||
                                    undefined,
                                balance_as_on_date:
                                    (data.get(
                                        'balance_as_on_date',
                                    ) as string) || undefined,
                                party_id:
                                    (data.get('party_id') as string) ||
                                    undefined,
                                consignor_id:
                                    (data.get('consignor_id') as string) ||
                                    undefined,
                                consignee_id:
                                    (data.get('consignee_id') as string) ||
                                    undefined,
                                customer_id:
                                    (data.get('customer_id') as string) ||
                                    undefined,
                                transporter_id:
                                    (data.get('transporter_id') as string) ||
                                    undefined,
                                vehicle_id:
                                    (data.get('vehicle_id') as string) ||
                                    undefined,
                                reference_by:
                                    (data.get('reference_by') as string) ||
                                    undefined,
                                memo_number:
                                    (data.get('memo_number') as string) ||
                                    undefined,
                                profit_loss:
                                    (data.get('profit_loss') as string) ||
                                    undefined,
                                invoice_id:
                                    (data.get('invoice_id') as string) ||
                                    undefined,
                                lr_id:
                                    (data.get('lr_id') as string) || undefined,
                                show_freight: data.get('show_freight')
                                    ? '1'
                                    : undefined,
                                payment_mode:
                                    (data.get('payment_mode') as string) ||
                                    undefined,
                                status:
                                    (data.get('status') as string) || undefined,
                                search:
                                    (data.get('search') as string) || undefined,
                            });
                        }}
                    >
                        {usesDateApply ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="from_date">
                                        Start Date
                                        <span className="text-destructive">
                                            {' '}
                                            *
                                        </span>
                                    </Label>
                                    <Input
                                        id="from_date"
                                        name="from_date"
                                        type="date"
                                        defaultValue={fromDateValue}
                                        required
                                        className="broker-filter-control h-8 text-xs"
                                    />
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="to_date">
                                        End Date
                                        <span className="text-destructive">
                                            {' '}
                                            *
                                        </span>
                                    </Label>
                                    <Input
                                        id="to_date"
                                        name="to_date"
                                        type="date"
                                        defaultValue={toDateValue}
                                        required
                                        className="broker-filter-control h-8 text-xs"
                                    />
                                </div>
                                {report.report === 'dispatch' ? (
                                    <div className="broker-filter-field">
                                        <Label htmlFor="balance_as_on_date">
                                            Balance As On Date
                                        </Label>
                                        <Input
                                            id="balance_as_on_date"
                                            name="balance_as_on_date"
                                            type="date"
                                            defaultValue={
                                                filters.balance_as_on_date ?? ''
                                            }
                                            className="broker-filter-control h-8 text-xs"
                                        />
                                    </div>
                                ) : null}
                            </>
                        ) : null}
                        {report.report === 'consignor_consignee' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="consignor_id">
                                        Consignor
                                    </Label>
                                    <select
                                        id="consignor_id"
                                        name="consignor_id"
                                        defaultValue={
                                            filters.consignor_id ?? ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All consignors</option>
                                        {(
                                            options.transporters ??
                                            options.parties
                                        ).map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="consignee_id">
                                        Consignee
                                    </Label>
                                    <select
                                        id="consignee_id"
                                        name="consignee_id"
                                        defaultValue={
                                            filters.consignee_id ?? ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All consignees</option>
                                        {(
                                            options.transporters ??
                                            options.parties
                                        ).map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </>
                        ) : report.report === 'dispatch' ||
                          report.report === 'profitability' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="customer_id">
                                        Customer
                                    </Label>
                                    <select
                                        id="customer_id"
                                        name="customer_id"
                                        defaultValue={filters.customer_id ?? ''}
                                        onChange={(e) => {
                                            const lrSelect =
                                                document.getElementById(
                                                    'lr_id',
                                                ) as HTMLSelectElement | null;
                                            if (!lrSelect) return;
                                            const cid = e.target.value;
                                            Array.from(
                                                lrSelect.options,
                                            ).forEach((opt) => {
                                                if (!opt.value) return;
                                                const optCid =
                                                    opt.getAttribute(
                                                        'data-customer-id',
                                                    ) ?? '';
                                                opt.hidden =
                                                    Boolean(cid) &&
                                                    optCid !== cid;
                                            });
                                            lrSelect.value = '';
                                        }}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All Customers</option>
                                        {(
                                            options.customers ?? options.parties
                                        ).map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="transporter_id">
                                        Transporter
                                    </Label>
                                    <select
                                        id="transporter_id"
                                        name="transporter_id"
                                        defaultValue={
                                            filters.transporter_id ?? ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            All Transporters
                                        </option>
                                        {(
                                            options.transporters ??
                                            options.parties
                                        ).map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                {report.report === 'profitability' ? (
                                    <>
                                        <div className="broker-filter-field">
                                            <Label htmlFor="profit_loss">
                                                Profit / Loss
                                            </Label>
                                            <select
                                                id="profit_loss"
                                                name="profit_loss"
                                                defaultValue={
                                                    filters.profit_loss ?? ''
                                                }
                                                className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                            >
                                                <option value="">All</option>
                                                <option value="profit">
                                                    Profit
                                                </option>
                                                <option value="loss">
                                                    Loss
                                                </option>
                                            </select>
                                        </div>
                                        <div className="broker-filter-field">
                                            <Label htmlFor="vehicle_id">
                                                Vehicle
                                            </Label>
                                            <select
                                                id="vehicle_id"
                                                name="vehicle_id"
                                                defaultValue={
                                                    filters.vehicle_id ?? ''
                                                }
                                                className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                            >
                                                <option value="">
                                                    All Vehicles
                                                </option>
                                                {(options.vehicles ?? []).map(
                                                    (v) => (
                                                        <option
                                                            key={v.id}
                                                            value={v.id}
                                                        >
                                                            {
                                                                v.registration_number
                                                            }
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </div>
                                        <div className="broker-filter-field">
                                            <Label htmlFor="status">
                                                Status
                                            </Label>
                                            <select
                                                id="status"
                                                name="status"
                                                defaultValue={
                                                    filters.status ?? ''
                                                }
                                                className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                            >
                                                <option value="">
                                                    All Status
                                                </option>
                                                <option value="created">
                                                    Pending
                                                </option>
                                                <option value="in_transit">
                                                    In Progress
                                                </option>
                                                <option value="delivered">
                                                    Delivered
                                                </option>
                                                <option value="invoiced">
                                                    Invoiced
                                                </option>
                                            </select>
                                        </div>
                                        <div className="broker-filter-field">
                                            <Label htmlFor="branch_id">
                                                Branch
                                            </Label>
                                            <select
                                                id="branch_id"
                                                name="branch_id"
                                                defaultValue={
                                                    filters.branch_id ?? ''
                                                }
                                                className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                            >
                                                <option value="">
                                                    All Branches
                                                </option>
                                                {(options.branches ?? []).map(
                                                    (b) => (
                                                        <option
                                                            key={b.id}
                                                            value={b.id}
                                                        >
                                                            {b.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </div>
                                    </>
                                ) : null}
                            </>
                        ) : report.report === 'pending_memo' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="party_id">
                                        Customer
                                        <span className="text-destructive">
                                            {' '}
                                            *
                                        </span>
                                    </Label>
                                    <select
                                        id="party_id"
                                        name="party_id"
                                        defaultValue={filters.party_id}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Search customer…
                                        </option>
                                        {(options.customers ?? []).map(
                                            (party) => (
                                                <option
                                                    key={party.id}
                                                    value={party.id}
                                                >
                                                    {party.name}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="status">Status</Label>
                                    <select
                                        id="status"
                                        name="status"
                                        defaultValue={
                                            filters.status || 'delivered'
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="delivered">
                                            Delivered
                                        </option>
                                        <option value="in_progress">
                                            In-Progress
                                        </option>
                                        <option value="both">Both</option>
                                    </select>
                                </div>
                            </>
                        ) : report.report === 'pending_invoice' ||
                          report.report === 'party_pending_invoice' ||
                          report.report === 'party_ledger' ? (
                            <div className="broker-filter-field">
                                <Label htmlFor="party_id">Customer</Label>
                                <select
                                    id="party_id"
                                    name="party_id"
                                    defaultValue={filters.party_id}
                                    className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                >
                                    <option value="">All Customers</option>
                                    {(options.customers ?? []).map((party) => (
                                        <option key={party.id} value={party.id}>
                                            {party.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : report.report === 'transporter_master' ? (
                            <div className="broker-filter-field">
                                <Label htmlFor="status">Type</Label>
                                <select
                                    id="status"
                                    name="status"
                                    defaultValue={filters.status}
                                    className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                >
                                    <option value="">All</option>
                                    <option value="transporter">
                                        Transporter
                                    </option>
                                    <option value="truck_owner">
                                        Truck Owner
                                    </option>
                                    <option value="both">Both</option>
                                </select>
                            </div>
                        ) : report.report === 'pump' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="party_id">Pump</Label>
                                    <select
                                        id="party_id"
                                        name="party_id"
                                        defaultValue={filters.party_id}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All Pumps</option>
                                        {(options.pumps ?? []).map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="status">
                                        Payment Status
                                    </Label>
                                    <select
                                        id="status"
                                        name="status"
                                        defaultValue={filters.status}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All Statuses</option>
                                        {options.voucherStatuses.map(
                                            (status) => (
                                                <option
                                                    key={status.value}
                                                    value={status.value}
                                                >
                                                    {status.label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                            </>
                        ) : report.report === 'transporter' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="transporter_id">
                                        Transporter/Owner
                                    </Label>
                                    <select
                                        id="transporter_id"
                                        name="transporter_id"
                                        defaultValue={
                                            filters.transporter_id ?? ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select Transporter/Truck Owner
                                        </option>
                                        {(
                                            options.transporters ??
                                            options.parties
                                        ).map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="vehicle_id">Truck No</Label>
                                    <select
                                        id="vehicle_id"
                                        name="vehicle_id"
                                        defaultValue={filters.vehicle_id ?? ''}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select Truck No
                                        </option>
                                        {(options.vehicles ?? []).map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {v.registration_number}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="reference_by">
                                        Reference
                                    </Label>
                                    <select
                                        id="reference_by"
                                        name="reference_by"
                                        defaultValue={
                                            filters.reference_by ?? ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select Reference By
                                        </option>
                                        {(options.references ?? []).map(
                                            (ref) => (
                                                <option key={ref} value={ref}>
                                                    {ref}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                            </>
                        ) : report.report === 'memo_copy' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="customer_id">
                                        Customer *
                                    </Label>
                                    <select
                                        id="customer_id"
                                        name="customer_id"
                                        defaultValue={filters.customer_id ?? ''}
                                        onChange={(e) => {
                                            const memoSelect =
                                                document.getElementById(
                                                    'memo_number',
                                                ) as HTMLSelectElement | null;
                                            if (!memoSelect) return;
                                            const cid = e.target.value;
                                            Array.from(
                                                memoSelect.options,
                                            ).forEach((opt) => {
                                                if (!opt.value) return;
                                                const optCid =
                                                    opt.getAttribute(
                                                        'data-customer-id',
                                                    ) ?? '';
                                                opt.hidden =
                                                    Boolean(cid) &&
                                                    optCid !== cid;
                                            });
                                            memoSelect.value = '';
                                        }}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select Customer
                                        </option>
                                        {(options.customers ?? []).map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="memo_number">
                                        Memo ID / POD *
                                    </Label>
                                    <select
                                        id="memo_number"
                                        name="memo_number"
                                        defaultValue={filters.memo_number ?? ''}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select Memo / POD ID
                                        </option>
                                        {(report.memo_copy?.memos ?? []).map(
                                            (m) => (
                                                <option
                                                    key={`${m.memo_number}-${m.customer_id}`}
                                                    value={m.memo_number}
                                                    data-customer-id={
                                                        m.customer_id
                                                    }
                                                >
                                                    {m.memo_number}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                            </>
                        ) : report.report !== 'cash' &&
                          report.report !== 'bank' &&
                          report.report !== 'eway_bill' &&
                          report.report !== 'shortage_damage' &&
                          report.report !== 'tds' &&
                          report.report !== 'dispatch' &&
                          report.report !== 'party_bill' ? (
                            <div className="broker-filter-field">
                                <Label htmlFor="party_id">Party</Label>
                                <select
                                    id="party_id"
                                    name="party_id"
                                    defaultValue={filters.party_id}
                                    className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                >
                                    <option value="">All parties</option>
                                    {options.parties.map((party) => (
                                        <option key={party.id} value={party.id}>
                                            {party.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        {report.report === 'lr_copy' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="lr_id">LR Number *</Label>
                                    <select
                                        id="lr_id"
                                        name="lr_id"
                                        defaultValue={
                                            report.lr_copy?.selected_lr?.id ??
                                            (filters as { lr_id?: string })
                                                .lr_id ??
                                            ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select LR Number...
                                        </option>
                                        {(report.lr_copy?.lr_options ?? []).map(
                                            (opt) => (
                                                <option
                                                    key={opt.id}
                                                    value={opt.id}
                                                    data-customer-id={
                                                        opt.customer_id
                                                    }
                                                    hidden={
                                                        Boolean(
                                                            filters.customer_id,
                                                        ) &&
                                                        opt.customer_id !==
                                                            filters.customer_id
                                                    }
                                                >
                                                    {opt.lr_number} (
                                                    {opt.lr_date})
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                                <div className="broker-filter-field flex items-end pb-1">
                                    <label className="inline-flex cursor-pointer items-center gap-2 text-xs font-medium">
                                        <input
                                            type="checkbox"
                                            name="show_freight"
                                            value="1"
                                            defaultChecked={Boolean(
                                                (
                                                    filters as {
                                                        show_freight?: boolean;
                                                    }
                                                ).show_freight,
                                            )}
                                            className="h-4 w-4 rounded border-input"
                                        />
                                        <span>Show Freight</span>
                                    </label>
                                </div>
                            </>
                        ) : null}
                        {report.report === 'party_bill' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="party_id">
                                        Party
                                        <span className="text-destructive">
                                            {' '}
                                            *
                                        </span>
                                    </Label>
                                    <select
                                        id="party_id"
                                        name="party_id"
                                        key={`party-${filters.party_id || 'none'}`}
                                        defaultValue={filters.party_id || ''}
                                        onChange={(e) => {
                                            const partyId = e.target.value;
                                            // Load invoice options for this billing party immediately.
                                            router.get(
                                                urls.index,
                                                {
                                                    report: 'party_bill',
                                                    ...(partyId !== ''
                                                        ? {
                                                              party_id: partyId,
                                                          }
                                                        : {}),
                                                },
                                                {
                                                    preserveScroll: true,
                                                    replace: true,
                                                    only: ['report', 'filters'],
                                                },
                                            );
                                        }}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            Select party...
                                        </option>
                                        {options.parties.map((party) => (
                                            <option
                                                key={party.id}
                                                value={party.id}
                                            >
                                                {party.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="invoice_id">
                                        Invoice Number
                                        <span className="text-destructive">
                                            {' '}
                                            *
                                        </span>
                                    </Label>
                                    <select
                                        id="invoice_id"
                                        name="invoice_id"
                                        key={`invoice-${filters.party_id || 'none'}`}
                                        defaultValue={
                                            report.party_bill
                                                ?.selected_invoice_id ??
                                            filters.invoice_id ??
                                            ''
                                        }
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">
                                            {filters.party_id
                                                ? (report.party_bill
                                                      ?.invoice_options
                                                      ?.length ?? 0) > 0
                                                    ? 'Select invoice...'
                                                    : 'No invoices for this party'
                                                : 'Select party first...'}
                                        </option>
                                        {(
                                            report.party_bill
                                                ?.invoice_options ?? []
                                        ).map((inv) => (
                                            <option key={inv.id} value={inv.id}>
                                                {inv.invoice_number} (
                                                {inv.customer_name})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </>
                        ) : null}
                        {report.report === 'vouchers' ? (
                            <>
                                <div className="broker-filter-field">
                                    <Label htmlFor="payment_mode">Mode</Label>
                                    <select
                                        id="payment_mode"
                                        name="payment_mode"
                                        defaultValue={filters.payment_mode}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All modes</option>
                                        {options.paymentModes.map((mode) => (
                                            <option
                                                key={mode.value}
                                                value={mode.value}
                                            >
                                                {mode.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="broker-filter-field">
                                    <Label htmlFor="status">Status</Label>
                                    <select
                                        id="status"
                                        name="status"
                                        defaultValue={filters.status}
                                        className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                    >
                                        <option value="">All statuses</option>
                                        {options.voucherStatuses.map(
                                            (status) => (
                                                <option
                                                    key={status.value}
                                                    value={status.value}
                                                >
                                                    {status.label}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                            </>
                        ) : null}
                        {report.report === 'cash' ||
                        report.report === 'bank' ? (
                            <div className="broker-filter-field">
                                <Label htmlFor="status">Payment Status</Label>
                                <select
                                    id="status"
                                    name="status"
                                    defaultValue={filters.status}
                                    className="broker-filter-control h-8 rounded-md border border-input bg-white px-2 text-xs"
                                >
                                    <option value="">All Statuses</option>
                                    {options.voucherStatuses.map((status) => (
                                        <option
                                            key={status.value}
                                            value={status.value}
                                        >
                                            {status.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="flex items-end gap-2">
                            <Button type="submit" size="sm">
                                Apply
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    router.get(urls.index, {
                                        report: report.report,
                                    })
                                }
                            >
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    {report.report !== 'memo_copy' &&
                    report.report !== 'party_bill' &&
                    report.generated !== false ? (
                        <div className="grid gap-3 border-b border-slate-200 bg-slate-50/70 px-4 py-3 sm:grid-cols-2 lg:grid-cols-5">
                            {report.summary.map((metric) => (
                                <div
                                    key={metric.label}
                                    className="rounded-lg border border-slate-200 bg-white px-3 py-2"
                                >
                                    <p className="text-[11px] font-medium tracking-wide text-slate-500 uppercase">
                                        {metric.label}
                                    </p>
                                    <p
                                        className={cn(
                                            'mt-0.5 text-sm font-semibold tabular-nums',
                                            metric.tone === 'positive' &&
                                                'text-emerald-700',
                                            metric.tone === 'negative' &&
                                                'text-rose-700',
                                            metric.tone === 'info' &&
                                                'text-sky-700',
                                            metric.tone === 'neutral' &&
                                                'text-slate-900',
                                        )}
                                    >
                                        {formatSummaryValue(metric)}
                                    </p>
                                </div>
                            ))}
                        </div>
                    ) : null}

                    {report.report === 'lr_copy' &&
                    report.generated !== false ? (
                        report.lr_copy?.selected_lr?.print_url ? (
                            <div className="space-y-3 p-4">
                                <div className="flex items-center justify-between">
                                    <div className="text-sm font-semibold">
                                        Good Receipt (Bilty) Copy —{' '}
                                        {report.lr_copy.selected_lr.lr_number}
                                    </div>
                                    <a
                                        href={
                                            report.lr_copy.selected_lr
                                                .export_url
                                        }
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex h-8 items-center rounded-md bg-amber-500 px-3 text-xs font-medium text-white hover:bg-amber-600"
                                    >
                                        Export
                                    </a>
                                </div>
                                <iframe
                                    title={`LR Copy ${report.lr_copy.selected_lr.lr_number}`}
                                    src={report.lr_copy.selected_lr.print_url}
                                    className="h-[760px] w-full rounded-md border bg-white"
                                />
                            </div>
                        ) : (
                            <div className="m-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                                Please select the Customer to generate the
                                report.
                            </div>
                        )
                    ) : null}
                    {report.report === 'memo_copy' ? (
                        !report.memo_copy?.selected_memo ? (
                            <div className="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                                Please select the Customer and Memo ID / POD to
                                generate the report.
                            </div>
                        ) : (
                            <div className="overflow-x-auto rounded-md border bg-white p-3">
                                <table className="w-full border-collapse text-xs">
                                    <tbody>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 py-1.5 text-center text-base font-bold"
                                            >
                                                {report.memo_copy.company.name}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 py-1 text-center text-xs font-semibold"
                                            >
                                                {
                                                    report.memo_copy.company
                                                        .address
                                                }
                                            </td>
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 py-1 text-center text-xs font-semibold"
                                            >
                                                Phone No{' '}
                                                {report.memo_copy.company.phone}
                                            </td>
                                        </tr>
                                        <tr className="font-semibold">
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            >
                                                Memo No.:{' '}
                                                {report.memo_copy.selected_memo}
                                            </td>
                                            <td
                                                colSpan={9}
                                                className="border border-slate-300 px-2 py-1"
                                            >
                                                {report.memo_copy.customer
                                                    ? `${report.memo_copy.customer.name}${report.memo_copy.customer.address ? `, ${report.memo_copy.customer.address}` : ''}`
                                                    : '—'}
                                            </td>
                                            <td
                                                colSpan={3}
                                                className="border border-slate-300 px-2 py-1"
                                            >
                                                Dt: {report.memo_copy.date}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 py-1 text-center font-bold"
                                            >
                                                Summary
                                            </td>
                                        </tr>
                                        <tr className="bg-slate-50 font-semibold">
                                            <td
                                                colSpan={7}
                                                className="border border-slate-300 px-2 py-1"
                                            >
                                                Charge Type
                                            </td>
                                            <td
                                                colSpan={3}
                                                className="border border-slate-300 px-2 py-1 text-right"
                                            >
                                                QTY (MT)
                                            </td>
                                            <td
                                                colSpan={4}
                                                className="border border-slate-300 px-2 py-1 text-right"
                                            >
                                                Amount
                                            </td>
                                        </tr>
                                        {report.memo_copy.summary_rows.map(
                                            (s) => (
                                                <tr key={s.lane}>
                                                    <td
                                                        colSpan={7}
                                                        className="border border-slate-300 px-2 py-1"
                                                    >
                                                        {s.lane}
                                                    </td>
                                                    <td
                                                        colSpan={3}
                                                        className="border border-slate-300 px-2 py-1 text-right"
                                                    >
                                                        {s.weight.toFixed(2)}
                                                    </td>
                                                    <td
                                                        colSpan={4}
                                                        className="border border-slate-300 px-2 py-1 text-right"
                                                    >
                                                        {s.amount.toFixed(2)}
                                                    </td>
                                                </tr>
                                            ),
                                        )}
                                        <tr className="bg-slate-50 font-semibold">
                                            <td className="border border-slate-300 px-2 py-1">
                                                Truck No
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1">
                                                From Place
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1">
                                                To Place
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1">
                                                Consignment No
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1">
                                                Date
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1">
                                                Lane
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                Loading QTY(MT)
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                Unloading QTY(MT)
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                Rate
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                Damage
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                Shortage
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                Amt.
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                S.Tax
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                S.B.Cess
                                            </td>
                                        </tr>
                                        {report.memo_copy.rows.map((r, idx) => (
                                            <tr key={idx}>
                                                <td className="border border-slate-300 px-2 py-1">
                                                    {r.truck_no}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1">
                                                    {r.from_place}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1">
                                                    {r.to_place}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1">
                                                    {r.lr_number}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1">
                                                    {r.lr_date}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1">
                                                    {r.lane}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    {r.loading_mt.toFixed(3)}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    {r.unloading_mt.toFixed(3)}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    {r.rate.toFixed(2)}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    {r.damage.toFixed(2)}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    {r.shortage.toFixed(2)}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    {r.amount.toFixed(2)}
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    0.00
                                                </td>
                                                <td className="border border-slate-300 px-2 py-1 text-right">
                                                    0.00
                                                </td>
                                            </tr>
                                        ))}
                                        <tr>
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right font-bold"
                                            >
                                                Gross Total:
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right font-bold">
                                                {report.memo_copy.totals.amount.toFixed(
                                                    2,
                                                )}
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right font-bold"
                                            >
                                                Less :Shortage
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                {report.memo_copy.totals.shortage.toFixed(
                                                    2,
                                                )}
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right font-bold"
                                            >
                                                Less: Damage
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                {report.memo_copy.totals.damage.toFixed(
                                                    2,
                                                )}
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr className="bg-slate-50 font-bold">
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right"
                                            >
                                                Net Total
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                {(
                                                    report.memo_copy.totals
                                                        .amount -
                                                    report.memo_copy.totals
                                                        .shortage -
                                                    report.memo_copy.totals
                                                        .damage
                                                ).toFixed(2)}
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right font-bold"
                                            >
                                                Service Tax
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                0.00
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right font-bold"
                                            >
                                                Swachh Bharat cess
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                0.00
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr className="bg-slate-50 font-bold">
                                            <td
                                                colSpan={11}
                                                className="border border-slate-300 px-2 py-1 text-right"
                                            >
                                                Total Value :
                                            </td>
                                            <td className="border border-slate-300 px-2 py-1 text-right">
                                                {(
                                                    report.memo_copy.totals
                                                        .amount -
                                                    report.memo_copy.totals
                                                        .shortage -
                                                    report.memo_copy.totals
                                                        .damage
                                                ).toFixed(2)}
                                            </td>
                                            <td
                                                colSpan={2}
                                                className="border border-slate-300 px-2 py-1"
                                            />
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 py-1 text-center font-bold"
                                            >
                                                DECLARATION
                                            </td>
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 px-2 py-1 text-[11px]"
                                            >
                                                We hereby declare that we have
                                                not availed GST credit paid on
                                                input or capital goods used for
                                                providing services under GST
                                                rules 2017. GST service file
                                                under RCM &amp; GST liabilities
                                                is of service recipient.
                                            </td>
                                        </tr>
                                        <tr>
                                            <td
                                                colSpan={14}
                                                className="border border-slate-300 px-2 pt-6 pb-2 text-right font-bold"
                                            >
                                                <div>
                                                    For{' '}
                                                    {
                                                        report.memo_copy.company
                                                            .name
                                                    }
                                                </div>
                                                <div className="mt-4">
                                                    Authorized Signatory
                                                </div>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        )
                    ) : null}
                    {report.report === 'party_bill' &&
                    report.party_bill?.meta ? (
                        <div className="mb-4 rounded-lg border border-slate-200 bg-white p-4 text-xs">
                            <table className="w-full border-collapse text-xs">
                                <tbody>
                                    <tr>
                                        <td
                                            colSpan={2}
                                            className="py-1 text-center text-base font-bold text-slate-900"
                                        >
                                            {
                                                report.party_bill.meta
                                                    .company_name
                                            }
                                        </td>
                                    </tr>
                                    {report.party_bill.meta.company_address ? (
                                        <tr>
                                            <td
                                                colSpan={2}
                                                className="py-0.5 text-center font-semibold text-slate-700"
                                            >
                                                {
                                                    report.party_bill.meta
                                                        .company_address
                                                }
                                            </td>
                                        </tr>
                                    ) : null}
                                    <tr>
                                        <td
                                            colSpan={2}
                                            className="py-1.5 text-center font-bold tracking-wider text-slate-800 uppercase"
                                        >
                                            TRANSPORTATION BILL
                                        </td>
                                    </tr>
                                    <tr>
                                        <td className="w-1/2 p-1 align-top">
                                            <p className="font-semibold text-slate-700">
                                                To,
                                            </p>
                                            <p className="font-semibold text-slate-900">
                                                {
                                                    report.party_bill.meta
                                                        .customer_name
                                                }
                                            </p>
                                            {report.party_bill.meta
                                                .customer_address ? (
                                                <p className="text-slate-600">
                                                    {
                                                        report.party_bill.meta
                                                            .customer_address
                                                    }
                                                </p>
                                            ) : null}
                                            <p>
                                                GSTIN:{' '}
                                                {
                                                    report.party_bill.meta
                                                        .customer_gstin
                                                }
                                            </p>
                                            <p>
                                                PAN No.:{' '}
                                                {
                                                    report.party_bill.meta
                                                        .customer_pan
                                                }
                                            </p>
                                            <p>
                                                State:{' '}
                                                {
                                                    report.party_bill.meta
                                                        .customer_state
                                                }
                                            </p>
                                        </td>
                                        <td className="w-1/2 p-1 align-top sm:text-right">
                                            <p>
                                                <span className="text-slate-500">
                                                    PAN No.:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {
                                                        report.party_bill.meta
                                                            .company_pan
                                                    }
                                                </span>
                                            </p>
                                            <p>
                                                <span className="text-slate-500">
                                                    Bill No.:{' '}
                                                </span>
                                                <span className="font-semibold">
                                                    {
                                                        report.party_bill.meta
                                                            .bill_no
                                                    }
                                                </span>
                                            </p>
                                            <p>
                                                <span className="text-slate-500">
                                                    Bill Date:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {
                                                        report.party_bill.meta
                                                            .bill_date
                                                    }
                                                </span>
                                            </p>
                                            <p>
                                                <span className="text-slate-500">
                                                    GSTIN:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {
                                                        report.party_bill.meta
                                                            .company_gstin
                                                    }
                                                </span>
                                            </p>
                                            <p>
                                                <span className="text-slate-500">
                                                    Reverse Charge:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {
                                                        report.party_bill.meta
                                                            .reverse_charge
                                                    }
                                                </span>
                                            </p>
                                            <p>
                                                <span className="text-slate-500">
                                                    SAC Code:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {
                                                        report.party_bill.meta
                                                            .sac_code
                                                    }
                                                </span>
                                            </p>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>

                            <div className="mt-3 overflow-x-auto">
                                <table className="w-full border-collapse text-xs">
                                    <thead>
                                        <tr className="border-y border-slate-300 bg-slate-50 text-left font-bold text-slate-800">
                                            {report.columns.map((column) => (
                                                <th
                                                    key={column.key}
                                                    className={cn(
                                                        'px-2 py-1.5 whitespace-nowrap',
                                                        column.align ===
                                                            'right' &&
                                                            'text-right',
                                                    )}
                                                >
                                                    {column.label}
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {report.rows.map((row, idx) => (
                                            <tr
                                                key={String(row.id ?? idx)}
                                                className="border-b border-slate-200"
                                            >
                                                {report.columns.map(
                                                    (column) => (
                                                        <td
                                                            key={column.key}
                                                            className={cn(
                                                                'px-2 py-1.5 whitespace-nowrap',
                                                                column.align ===
                                                                    'right' &&
                                                                    'text-right',
                                                            )}
                                                        >
                                                            {formatCellValue(
                                                                row[column.key],
                                                                column,
                                                            )}
                                                        </td>
                                                    ),
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="mt-4 grid gap-4 text-xs sm:grid-cols-2">
                                <div className="space-y-1">
                                    <p>
                                        <span className="font-semibold">
                                            Account No:{' '}
                                        </span>
                                        <span>—</span>
                                    </p>
                                    <p>
                                        <span className="font-semibold">
                                            IFSC CODE:{' '}
                                        </span>
                                        <span>—</span>
                                    </p>
                                    <p>
                                        <span className="font-semibold">
                                            BANK:{' '}
                                        </span>
                                        <span>—</span>
                                    </p>
                                </div>
                                <div className="space-y-1 sm:text-right">
                                    {report.summary.map((metric) => (
                                        <p key={metric.label}>
                                            <span className="font-semibold">
                                                {metric.label}:{' '}
                                            </span>
                                            <span>
                                                {formatSummaryValue(metric)}
                                            </span>
                                        </p>
                                    ))}
                                </div>
                            </div>

                            <div className="mt-4 flex flex-col justify-between gap-4 border-t border-slate-200 pt-3 text-xs sm:flex-row sm:items-end">
                                <div className="font-semibold text-slate-800">
                                    For {report.party_bill.meta.company_name}
                                </div>
                                <div className="text-right">
                                    <div className="mt-6 font-semibold text-slate-800">
                                        Authorized Signature
                                    </div>
                                    <div className="mt-1 text-[10px] text-slate-500">
                                        Digitally Managed by TruckBill
                                        (www.truckbill.in)
                                    </div>
                                </div>
                            </div>
                        </div>
                    ) : null}

                    {usesDateApply && report.generated === false ? (
                        <div className="m-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                            Please generate the report by selecting Dates.
                        </div>
                    ) : null}

                    {report.report === 'party_bill' &&
                    !report.party_bill?.meta ? (
                        <div className="m-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                            {filters.party_id
                                ? 'Select an Invoice Number, then Apply to generate the Party Bill.'
                                : 'Select a Party to load its invoices, then choose Invoice Number and Apply.'}
                        </div>
                    ) : null}

                    {report.report !== 'lr_copy' &&
                    report.report !== 'memo_copy' &&
                    report.report !== 'party_bill' &&
                    report.generated !== false ? (
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-slate-200 text-xs">
                                <thead className="bg-slate-50 text-left text-[11px] font-semibold tracking-wide text-slate-600 uppercase">
                                    <tr>
                                        {report.columns.map((column) => (
                                            <th
                                                key={column.key}
                                                className={cn(
                                                    'px-3 py-2.5 whitespace-nowrap',
                                                    column.align === 'right' &&
                                                        'text-right',
                                                )}
                                            >
                                                {column.label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100 bg-white">
                                    {report.rows.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={report.columns.length}
                                                className="px-4 py-8 text-center text-sm text-slate-500"
                                            >
                                                No records found for the
                                                selected criteria.
                                            </td>
                                        </tr>
                                    ) : (
                                        report.rows.map((row) => (
                                            <tr
                                                key={row.id}
                                                className="hover:bg-slate-50/80"
                                            >
                                                {report.columns.map(
                                                    (column) => {
                                                        const rawValue =
                                                            row[column.key];
                                                        const text =
                                                            formatCellValue(
                                                                rawValue,
                                                                column.format,
                                                            );
                                                        const href =
                                                            column.link_key
                                                                ? row._links?.[
                                                                      column
                                                                          .link_key
                                                                  ]
                                                                : undefined;

                                                        return (
                                                            <td
                                                                key={column.key}
                                                                className={cn(
                                                                    'px-3 py-2 whitespace-nowrap',
                                                                    column.align ===
                                                                        'right' &&
                                                                        'text-right tabular-nums',
                                                                )}
                                                            >
                                                                {column.format ===
                                                                'badge' ? (
                                                                    <WorkspaceStatusBadge
                                                                        status={
                                                                            text
                                                                        }
                                                                    />
                                                                ) : href &&
                                                                  text !==
                                                                      '—' ? (
                                                                    <Link
                                                                        href={
                                                                            href
                                                                        }
                                                                        className="font-medium text-emerald-700 hover:underline"
                                                                    >
                                                                        {text}
                                                                    </Link>
                                                                ) : (
                                                                    text
                                                                )}
                                                            </td>
                                                        );
                                                    },
                                                )}
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    ) : null}
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
