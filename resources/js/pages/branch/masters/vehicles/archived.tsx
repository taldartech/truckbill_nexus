import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Eye, Filter, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type ArchivedVehicleRow = {
    id: string;
    registration_number: string;
    ownership: string | null;
    vehicle_type: string | null;
    make: string | null;
    model: string | null;
    odometer_km: string | null;
    deleted_at: string | null;
    deleted_by_name: string | null;
    deletion_reason: string | null;
    show_url: string;
};

type Props = {
    branch: { id: string; name: string; status: string };
    ownershipOptions: Array<{ value: string; label: string }>;
    filters: {
        q: string;
        ownership: string;
        vehicle_type: string;
    };
    vehicles: {
        data: ArchivedVehicleRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    links: {
        index: string;
        active_index: string;
    };
};

export default function VehiclesArchivedIndex({
    branch,
    ownershipOptions,
    filters,
    vehicles,
    links,
}: Props) {
    const [q, setQ] = useState(filters.q);
    const [ownership, setOwnership] = useState(filters.ownership);

    const applyFilters = (event: React.FormEvent) => {
        event.preventDefault();
        router.get(
            links.index,
            {
                q: q.trim() || undefined,
                ownership: ownership || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const resetFilters = () => {
        setQ('');
        setOwnership('');
        router.get(links.index, {}, { preserveState: true, replace: true });
    };

    return (
        <>
            <Head title={`Archived Trucks · ${branch.name}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title="Archived Trucks"
                    toolbar={
                        <Link
                            href={links.active_index}
                            className="app-index-header-btn gap-1.5"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" aria-hidden />
                            Back to Vehicles
                        </Link>
                    }
                >
                    <AppIndexFilters onSubmit={applyFilters}>
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="archived-vehicles-q">Search</Label>
                            <Input
                                id="archived-vehicles-q"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder="Registration, make, model…"
                                className="w-full sm:w-auto sm:min-w-[12rem]"
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-auto">
                            <Label htmlFor="archived-vehicles-ownership">
                                Ownership
                            </Label>
                            <select
                                id="archived-vehicles-ownership"
                                value={ownership}
                                onChange={(e) => setOwnership(e.target.value)}
                                className="block h-9 w-full rounded-md border border-input bg-background px-3 text-sm sm:min-w-[10rem]"
                            >
                                <option value="">All ownership</option>
                                {ownershipOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex items-end gap-2">
                            <Button
                                type="submit"
                                className="gap-1.5 bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                <Filter className="size-3.5" aria-hidden />
                                Filter
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={resetFilters}
                                className="gap-1.5"
                            >
                                <RotateCcw className="size-3.5" aria-hidden />
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
                            <thead>
                                <tr>
                                    <th>Registration</th>
                                    <th>Ownership</th>
                                    <th>Type</th>
                                    <th>Make / Model</th>
                                    <th>Meter Reading (KM)</th>
                                    <th>Deleted / Reason</th>
                                    <th className="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {vehicles.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={7}>
                                            <p className="app-index-empty">
                                                No archived trucks found.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    vehicles.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                {row.registration_number}
                                            </td>
                                            <td>
                                                {row.ownership === 'own'
                                                    ? 'Own Vehicle'
                                                    : row.ownership === 'market'
                                                      ? 'Market Vehicle'
                                                      : '—'}
                                            </td>
                                            <td>{row.vehicle_type || '—'}</td>
                                            <td>
                                                {[row.make, row.model]
                                                    .filter(Boolean)
                                                    .join(' ') || '—'}
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {row.odometer_km !== null
                                                    ? `${row.odometer_km} km`
                                                    : '—'}
                                            </td>
                                            <td className="text-xs">
                                                <div className="whitespace-nowrap">
                                                    {row.deleted_at ?? '—'}
                                                </div>
                                                {row.deleted_by_name ? (
                                                    <div className="text-slate-500">
                                                        by {row.deleted_by_name}
                                                    </div>
                                                ) : null}
                                                {row.deletion_reason ? (
                                                    <div className="max-w-[14rem] truncate text-slate-600">
                                                        {row.deletion_reason}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td>
                                                <div className="flex justify-center">
                                                    <AppIconAction
                                                        icon={Eye}
                                                        label="View archived truck"
                                                        href={row.show_url}
                                                        variant="info"
                                                    />
                                                </div>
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
                            meta={vehicles.meta}
                            query={{
                                q: filters.q || undefined,
                                ownership: filters.ownership || undefined,
                            }}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
