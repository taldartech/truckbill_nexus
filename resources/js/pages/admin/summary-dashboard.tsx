import { Form, Head } from '@inertiajs/react';
import { Building2, FileText, Truck } from 'lucide-react';
import { useMemo } from 'react';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { FormSection, PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MetricCard } from '@/components/ui/metric-card';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatAmount } from '@/lib/display-format';

type CompanyBreakdownRow = {
    id: string;
    name: string;
    owner_name: string | null;
    is_active: boolean;
    lrs_count: number;
    hires_count: number;
    lr_freight_total: string;
    hire_freight_total: string;
};

type Props = {
    filters: {
        from_date: string;
        to_date: string;
        owner_user_id: string | null;
        customer_company: string | null;
    };
    kpis: {
        total_companies: number;
        total_lrs: number;
        total_hires: number;
        total_lr_freight: string;
        total_hire_freight: string;
    };
    companyBreakdown: CompanyBreakdownRow[];
    owners: { id: string; name: string; email: string }[];
    companyOptions: {
        id: string;
        name: string;
        owner_user_id: string | null;
    }[];
    dashboard_url: string;
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminSummaryDashboard({
    filters,
    kpis,
    companyBreakdown,
    owners,
    companyOptions,
    dashboard_url,
}: Props) {
    const columns = useMemo<DataTableColumn<CompanyBreakdownRow>[]>(
        () => [
            {
                id: 'name',
                header: 'Company',
                priority: 0,
                cell: (row) => (
                    <div className="space-y-0.5">
                        <div className="font-medium text-foreground">
                            {row.name}
                        </div>
                        {row.owner_name ? (
                            <div className="text-xs text-muted-foreground">
                                Owner: {row.owner_name}
                            </div>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 2,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.is_active ? 'active' : 'deactivated'}
                    />
                ),
            },
            {
                id: 'lrs_count',
                header: 'Bilties (LRs)',
                priority: 1,
                cell: (row) => (
                    <span className="tabular-nums">{row.lrs_count}</span>
                ),
            },
            {
                id: 'hires_count',
                header: 'Lorry Hires',
                priority: 1,
                cell: (row) => (
                    <span className="tabular-nums">{row.hires_count}</span>
                ),
            },
            {
                id: 'lr_freight_total',
                header: 'Customer Freight',
                priority: 2,
                cell: (row) => (
                    <span className="tabular-nums">
                        {formatAmount(row.lr_freight_total)}
                    </span>
                ),
            },
            {
                id: 'hire_freight_total',
                header: 'Transporter Freight',
                priority: 2,
                cell: (row) => (
                    <span className="tabular-nums">
                        {formatAmount(row.hire_freight_total)}
                    </span>
                ),
            },
        ],
        [],
    );

    return (
        <>
            <Head title="Summary dashboard" />
            <PageShell title="Summary dashboard">
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <MetricCard
                        label="Companies"
                        value={kpis.total_companies}
                        icon={Building2}
                    />
                    <MetricCard
                        label="Bilties (LRs)"
                        value={kpis.total_lrs}
                        icon={FileText}
                    />
                    <MetricCard
                        label="Lorry Hires"
                        value={kpis.total_hires}
                        icon={Truck}
                    />
                    <MetricCard
                        label="LR Freight Total"
                        value={formatAmount(kpis.total_lr_freight)}
                        icon={FileText}
                    />
                </div>

                <FormSection title="Filters" columns={2}>
                    <Form
                        action={dashboard_url}
                        method="get"
                        className="contents"
                    >
                        <div className="space-y-1.5">
                            <Label htmlFor="from_date">From Date</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="to_date">To Date</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="owner_user_id">Owner</Label>
                            <select
                                id="owner_user_id"
                                name="owner_user_id"
                                defaultValue={filters.owner_user_id ?? ''}
                                className={selectClass}
                            >
                                <option value="">All owners</option>
                                {owners.map((owner) => (
                                    <option key={owner.id} value={owner.id}>
                                        {owner.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="customer_company">Company</Label>
                            <select
                                id="customer_company"
                                name="customer_company"
                                defaultValue={filters.customer_company ?? ''}
                                className={selectClass}
                            >
                                <option value="">All companies</option>
                                {companyOptions.map((company) => (
                                    <option key={company.id} value={company.id}>
                                        {company.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex items-end md:col-span-2">
                            <Button type="submit" variant="info">
                                Apply filters
                            </Button>
                        </div>
                    </Form>
                </FormSection>

                <div className="overflow-hidden rounded-xl border border-border bg-card shadow-xs">
                    <ResponsiveDataTable
                        caption="Company Breakdown"
                        columns={columns}
                        rows={companyBreakdown}
                        rowKey={(row) => row.id}
                        emptyTitle="No companies matched the selected filters"
                        emptyDescription="Try widening the date range or clearing the owner/company filters."
                    />
                </div>
            </PageShell>
        </>
    );
}
