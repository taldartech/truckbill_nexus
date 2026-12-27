import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { dashboard } from '@/routes';

export type DashboardPeriod = {
    key: string;
    label: string;
    from: string;
    to: string;
};

export type DashboardFilters = {
    period: DashboardPeriod;
    product: string;
    company_id: string | null;
    branch_id: string | null;
};

type Option = { id: string; name: string; company_id?: string };

const PRESETS = [
    { key: 'today', label: 'Today' },
    { key: 'yesterday', label: 'Yesterday' },
    { key: '7d', label: 'Last 7 days' },
    { key: 'this_month', label: 'This month' },
    { key: 'last_month', label: 'Last month' },
    { key: 'financial_year', label: 'This financial year' },
] as const;

export function DashboardFilterBar({
    filters,
    products,
    companies = [],
    branches = [],
    owner = false,
}: {
    filters: DashboardFilters;
    products: string[];
    companies?: Option[];
    branches?: Option[];
    owner?: boolean;
}) {
    const [fromDate, setFromDate] = useState(filters.period.from);
    const [toDate, setToDate] = useState(filters.period.to);

    useEffect(() => {
        setFromDate(filters.period.from);
        setToDate(filters.period.to);
    }, [filters.period.from, filters.period.to]);

    const visit = (patch: Record<string, string | undefined>) => {
        const query: Record<string, string> = {
            period: filters.period.key,
            product: filters.product,
        };
        if (filters.period.key === 'custom') {
            query.from_date = filters.period.from;
            query.to_date = filters.period.to;
        }
        if (owner && filters.company_id) {
            query.filter_company = filters.company_id;
        }
        if (owner && filters.branch_id) {
            query.filter_branch = filters.branch_id;
        }
        for (const [key, value] of Object.entries(patch)) {
            if (value) {
                query[key] = value;
            } else {
                delete query[key];
            }
        }
        router.get(dashboard.url(), query, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const visibleBranches = filters.company_id
        ? branches.filter((branch) => branch.company_id === filters.company_id)
        : branches;

    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center gap-2">
                {PRESETS.map((preset) => (
                    <Button
                        key={preset.key}
                        type="button"
                        size="sm"
                        variant={
                            filters.period.key === preset.key
                                ? 'default'
                                : 'outline'
                        }
                        onClick={() => visit({ period: preset.key })}
                    >
                        {preset.label}
                    </Button>
                ))}
                <Button
                    type="button"
                    size="sm"
                    variant={
                        filters.period.key === 'custom' ? 'default' : 'outline'
                    }
                    onClick={() =>
                        visit({
                            period: 'custom',
                            from_date: fromDate,
                            to_date: toDate,
                        })
                    }
                >
                    Custom
                </Button>
            </div>
            {filters.period.key === 'custom' ? (
                <div className="flex flex-wrap items-end gap-2">
                    <label className="grid gap-1 text-xs text-muted-foreground">
                        From
                        <Input
                            type="date"
                            value={fromDate}
                            onChange={(event) =>
                                setFromDate(event.target.value)
                            }
                        />
                    </label>
                    <label className="grid gap-1 text-xs text-muted-foreground">
                        To
                        <Input
                            type="date"
                            value={toDate}
                            onChange={(event) => setToDate(event.target.value)}
                        />
                    </label>
                    <Button
                        type="button"
                        size="sm"
                        onClick={() =>
                            visit({
                                period: 'custom',
                                from_date: fromDate,
                                to_date: toDate,
                            })
                        }
                    >
                        Apply
                    </Button>
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">
                    {filters.period.from} to {filters.period.to}
                </p>
            )}
            <div className="flex flex-wrap items-center gap-2">
                {products.length > 1 ? (
                    <>
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                filters.product === 'all'
                                    ? 'default'
                                    : 'outline'
                            }
                            onClick={() => visit({ product: 'all' })}
                        >
                            All
                        </Button>
                        {products.map((product) => (
                            <Button
                                key={product}
                                type="button"
                                size="sm"
                                variant={
                                    filters.product === product
                                        ? 'default'
                                        : 'outline'
                                }
                                onClick={() => visit({ product })}
                            >
                                {product === 'ownfleet'
                                    ? 'OwnFleet'
                                    : product[0].toUpperCase() +
                                      product.slice(1)}
                            </Button>
                        ))}
                    </>
                ) : null}
                {owner ? (
                    <>
                        <select
                            aria-label="Company filter"
                            className="h-8 rounded-md border border-border bg-background px-2 text-sm"
                            value={filters.company_id ?? ''}
                            onChange={(event) =>
                                visit({
                                    filter_company:
                                        event.target.value || undefined,
                                    filter_branch: undefined,
                                })
                            }
                        >
                            <option value="">All companies</option>
                            {companies.map((company) => (
                                <option key={company.id} value={company.id}>
                                    {company.name}
                                </option>
                            ))}
                        </select>
                        <select
                            aria-label="Branch filter"
                            className="h-8 rounded-md border border-border bg-background px-2 text-sm"
                            value={filters.branch_id ?? ''}
                            onChange={(event) =>
                                visit({
                                    filter_branch:
                                        event.target.value || undefined,
                                })
                            }
                        >
                            <option value="">All branches</option>
                            {visibleBranches.map((branch) => (
                                <option key={branch.id} value={branch.id}>
                                    {branch.name}
                                </option>
                            ))}
                        </select>
                    </>
                ) : null}
            </div>
        </div>
    );
}
