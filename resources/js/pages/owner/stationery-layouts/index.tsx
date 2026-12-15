import { Head, Link, router, usePage } from '@inertiajs/react';
import { Copy, FilePlus2, Pencil, Printer } from 'lucide-react';
import { useState } from 'react';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type LayoutRow = {
    id: string;
    name: string;
    document_type: string;
    paper_width_mm: number;
    paper_height_mm: number;
    orientation: string;
    copies_per_sheet: number;
    is_active: boolean;
    provisional: boolean;
    updated_at: string | null;
};

type CalibrationRow = {
    id: string;
    name: string;
    printer_label: string | null;
    offset_x_mm: number;
    offset_y_mm: number;
    scale_x: number;
    scale_y: number;
    is_active: boolean;
};

type Props = {
    company: { id: string; name: string; status: string } | null;
    companyOptions: Array<{ id: string; name: string }>;
    layouts: LayoutRow[];
    calibrations: CalibrationRow[];
    links: {
        index: string;
        create: string;
        seed_tirupati: string;
        calibration_store: string;
        print_configuration: string;
    };
    canManage: boolean;
};

type FlashPageProps = {
    flash?: { success?: string | null };
};

export default function StationeryLayoutsIndex({
    company,
    companyOptions,
    layouts,
    calibrations,
    links,
    canManage,
}: Props) {
    const { flash } = usePage<FlashPageProps>().props;
    const [calName, setCalName] = useState('');
    const [offsetX, setOffsetX] = useState('0');
    const [offsetY, setOffsetY] = useState('0');

    return (
        <>
            <Head title="Stationery Layouts" />
            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 p-6">
                <OwnerPageHeader
                    title="Pre-printed stationery layouts"
                    description="Configure data-only field positions for customer stationery. Standard branded printing remains under Print Configuration."
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" asChild>
                                <Link href={links.print_configuration}>
                                    Standard print config
                                </Link>
                            </Button>
                            {company && canManage ? (
                                <>
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            router.post(links.seed_tirupati)
                                        }
                                    >
                                        Seed Tirupati provisional
                                    </Button>
                                    <Button asChild>
                                        <Link href={links.create}>
                                            <FilePlus2 className="mr-2 size-4" />
                                            New layout
                                        </Link>
                                    </Button>
                                </>
                            ) : null}
                        </div>
                    }
                />

                {flash?.success ? (
                    <p className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                        {flash.success}
                    </p>
                ) : null}

                <div className="flex flex-wrap items-end gap-3">
                    <div className="space-y-1">
                        <Label htmlFor="company">Company</Label>
                        <select
                            id="company"
                            className="h-9 min-w-64 rounded-md border border-input bg-background px-2 text-sm"
                            value={company?.id ?? ''}
                            onChange={(event) =>
                                router.get(links.index, {
                                    company: event.target.value || undefined,
                                })
                            }
                        >
                            {companyOptions.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    {company ? (
                        <WorkspaceStatusBadge status={company.status} />
                    ) : null}
                </div>

                {!company ? (
                    <p className="text-sm text-muted-foreground">
                        Select a company to manage stationery layouts.
                    </p>
                ) : (
                    <>
                        <section className="space-y-3">
                            <h2 className="text-lg font-semibold">Layouts</h2>
                            {layouts.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No stationery layouts yet. Create one or
                                    seed the Tirupati Road Lines provisional
                                    template.
                                </p>
                            ) : (
                                <div className="overflow-hidden rounded-md border">
                                    <table className="w-full text-sm">
                                        <thead className="bg-muted/40 text-left">
                                            <tr>
                                                <th className="px-3 py-2">
                                                    Name
                                                </th>
                                                <th className="px-3 py-2">
                                                    Paper
                                                </th>
                                                <th className="px-3 py-2">
                                                    Copies
                                                </th>
                                                <th className="px-3 py-2">
                                                    Status
                                                </th>
                                                <th className="px-3 py-2" />
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {layouts.map((layout) => (
                                                <tr
                                                    key={layout.id}
                                                    className="border-t"
                                                >
                                                    <td className="px-3 py-2">
                                                        <div className="font-medium">
                                                            {layout.name}
                                                        </div>
                                                        {layout.provisional ? (
                                                            <div className="text-xs text-amber-700">
                                                                Provisional —
                                                                measure &amp;
                                                                test-print
                                                                required
                                                            </div>
                                                        ) : null}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {layout.paper_width_mm}×
                                                        {layout.paper_height_mm}
                                                        mm ({layout.orientation}
                                                        )
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {
                                                            layout.copies_per_sheet
                                                        }
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {layout.is_active
                                                            ? 'Active'
                                                            : 'Inactive'}
                                                    </td>
                                                    <td className="px-3 py-2 text-right">
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={`/management/companies/${company.id}/stationery-layouts/${layout.id}/edit`}
                                                            >
                                                                <Pencil className="mr-1 size-3.5" />
                                                                Design
                                                            </Link>
                                                        </Button>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </section>

                        <section className="space-y-3">
                            <h2 className="flex items-center gap-2 text-lg font-semibold">
                                <Printer className="size-4" />
                                Printer calibration profiles
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Offsets and scale apply at render time without
                                changing saved template coordinates.
                            </p>
                            {canManage ? (
                                <form
                                    className="flex flex-wrap items-end gap-2"
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        router.post(links.calibration_store, {
                                            name: calName,
                                            offset_x_mm: Number(offsetX),
                                            offset_y_mm: Number(offsetY),
                                            scale_x: 1,
                                            scale_y: 1,
                                            is_active: true,
                                        });
                                        setCalName('');
                                    }}
                                >
                                    <div className="space-y-1">
                                        <Label htmlFor="cal-name">Name</Label>
                                        <input
                                            id="cal-name"
                                            className="h-9 rounded-md border border-input px-2 text-sm"
                                            value={calName}
                                            onChange={(event) =>
                                                setCalName(event.target.value)
                                            }
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="ox">Offset X mm</Label>
                                        <input
                                            id="ox"
                                            className="h-9 w-24 rounded-md border border-input px-2 text-sm"
                                            value={offsetX}
                                            onChange={(event) =>
                                                setOffsetX(event.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="oy">Offset Y mm</Label>
                                        <input
                                            id="oy"
                                            className="h-9 w-24 rounded-md border border-input px-2 text-sm"
                                            value={offsetY}
                                            onChange={(event) =>
                                                setOffsetY(event.target.value)
                                            }
                                        />
                                    </div>
                                    <Button type="submit">
                                        <Copy className="mr-1 size-3.5" />
                                        Save profile
                                    </Button>
                                </form>
                            ) : null}
                            {calibrations.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No calibration profiles yet.
                                </p>
                            ) : (
                                <ul className="space-y-1 text-sm">
                                    {calibrations.map((profile) => (
                                        <li key={profile.id}>
                                            <span className="font-medium">
                                                {profile.name}
                                            </span>
                                            {' — '}
                                            ox {profile.offset_x_mm}mm, oy{' '}
                                            {profile.offset_y_mm}mm, scale{' '}
                                            {profile.scale_x}×{profile.scale_y}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    </>
                )}
            </div>
        </>
    );
}
