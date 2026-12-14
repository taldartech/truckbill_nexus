import { Head, Link, router } from '@inertiajs/react';
import { Fragment, useMemo, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';

const ADD_FOR_ALL = '__all__';

type StationOption = StationSelectOption;
type VehicleOption = VehicleSelectOption & {
    label?: string;
    registration_number?: string;
};
type DriverOption = {
    id: string;
    name: string;
    city?: string | null;
    state?: string | null;
};

type EligibleRow = {
    id: string;
    lorry_receipt_id: string;
    partload_inward_line_id?: string;
    lr_number: string;
    lr_date: string | null;
    from_station_id?: string | null;
    from_station_name: string | null;
    to_station_id?: string | null;
    to_station_name: string | null;
    consignee_name: string | null;
    goods_name: string;
    packages: string;
    weight_kg: string;
};

type Props = {
    stations: StationOption[];
    trucks: VehicleOption[];
    drivers: DriverOption[];
    bilties: EligibleRow[];
    inwardDetails: EligibleRow[];
    defaultDate: string;
    errors?: Record<string, string>;
    urls: { print: string; pending_loading: string };
};

type DisplayRow = EligibleRow & {
    key: string;
    kind: 'Booking' | 'Transshipment';
};

type StationGroup = {
    key: string;
    stationName: string;
    rows: DisplayRow[];
    packages: number;
    weight: number;
};

export default function PartloadLoadingReportCreate({
    stations,
    trucks,
    drivers,
    bilties,
    inwardDetails,
    defaultDate,
    errors = {},
    urls,
}: Props) {
    const [fromStationId, setFromStationId] = useState('');
    const [toStationId, setToStationId] = useState('');
    const [vehicleId, setVehicleId] = useState('');
    const [driverPartyId, setDriverPartyId] = useState('');
    const [driverName, setDriverName] = useState('');
    const [date, setDate] = useState(defaultDate);
    const [remark, setRemark] = useState('');
    const [addForStationId, setAddForStationId] = useState('');
    const [addForMessage, setAddForMessage] = useState<string | null>(null);
    const [selectedKeys, setSelectedKeys] = useState<Record<string, boolean>>(
        {},
    );
    const [markaByKey, setMarkaByKey] = useState<Record<string, string>>({});

    const rows: DisplayRow[] = useMemo(
        () => [
            ...bilties.map((b) => ({
                key: `lr:${b.id}`,
                kind: 'Booking' as const,
                ...b,
            })),
            ...inwardDetails.map((d) => ({
                key: `inward:${d.id}`,
                kind: 'Transshipment' as const,
                ...d,
            })),
        ],
        [bilties, inwardDetails],
    );

    const destinationStations = useMemo(() => {
        const byId = new Map<string, StationOption>();

        for (const station of stations) {
            byId.set(station.id, station);
        }

        for (const row of rows) {
            if (row.to_station_id && !byId.has(row.to_station_id)) {
                byId.set(row.to_station_id, {
                    id: row.to_station_id,
                    name: row.to_station_name ?? 'Station',
                });
            }
        }

        return [...byId.values()].sort((a, b) =>
            (a.name ?? '').localeCompare(b.name ?? ''),
        );
    }, [rows, stations]);

    const stationGroups = useMemo((): StationGroup[] => {
        const selected = rows.filter((row) => selectedKeys[row.key]);
        const groups = new Map<string, StationGroup>();

        for (const row of selected) {
            const stationId = row.to_station_id ?? '';
            const key = `station:${stationId || 'none'}`;
            const existing = groups.get(key);

            if (existing === undefined) {
                groups.set(key, {
                    key,
                    stationName: row.to_station_name?.trim() || 'No Station',
                    rows: [row],
                    packages: Number(row.packages) || 0,
                    weight: Number(row.weight_kg) || 0,
                });
                continue;
            }

            existing.rows.push(row);
            existing.packages += Number(row.packages) || 0;
            existing.weight += Number(row.weight_kg) || 0;
        }

        return [...groups.values()].sort((a, b) =>
            a.stationName.localeCompare(b.stationName),
        );
    }, [rows, selectedKeys]);

    const unselectedRows = useMemo(
        () => rows.filter((row) => !selectedKeys[row.key]),
        [rows, selectedKeys],
    );

    const toggleRow = (key: string) => {
        setSelectedKeys((prev) => ({ ...prev, [key]: !prev[key] }));
    };

    const selectKeys = (keys: string[]) => {
        setSelectedKeys((prev) => {
            const next = { ...prev };

            for (const key of keys) {
                next[key] = true;
            }

            return next;
        });
    };

    const clearSelection = () => {
        setSelectedKeys({});
        setAddForMessage(null);
    };

    const handleAddFor = (stationId: string) => {
        setAddForStationId(stationId);

        if (stationId === '') {
            setAddForMessage(null);

            return;
        }

        const matching =
            stationId === ADD_FOR_ALL
                ? unselectedRows
                : unselectedRows.filter(
                      (row) => row.to_station_id === stationId,
                  );

        if (matching.length === 0) {
            setAddForMessage(
                stationId === ADD_FOR_ALL
                    ? 'No pending bilties or inward entries remain to add.'
                    : 'No pending bilties or inward entries found for this station.',
            );
            setAddForStationId('');

            return;
        }

        selectKeys(matching.map((row) => row.key));
        setAddForMessage(
            `Added ${matching.length} line${matching.length === 1 ? '' : 's'}.`,
        );
        setAddForStationId('');
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        const details = rows
            .filter((row) => selectedKeys[row.key])
            .map((row) => ({
                lorry_receipt_id: row.lorry_receipt_id,
                partload_inward_line_id: row.partload_inward_line_id ?? null,
                private_marka: markaByKey[row.key] || null,
            }));

        router.post(urls.print, {
            from_station_id: fromStationId,
            to_station_id: toStationId,
            vehicle_id: vehicleId,
            driver_party_id: driverPartyId || null,
            driver_name: driverName || null,
            date,
            remark: remark || null,
            details,
        });
    };

    return (
        <>
            <Head title="Generate Loading Report" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Generate Loading Report"
                    toolbar={
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.pending_loading}>
                                Pending Loading
                            </Link>
                        </Button>
                    }
                >
                    <form onSubmit={handleSubmit} className="space-y-4 p-4">
                        <div className="grid gap-3 md:grid-cols-3">
                            <SearchableStationSelect
                                id="from_station_id"
                                name="from_station_id"
                                label="From Station"
                                options={stations}
                                value={fromStationId}
                                onValueChange={(value) =>
                                    setFromStationId(value)
                                }
                                required
                                error={errors.from_station_id}
                            />
                            <SearchableStationSelect
                                id="to_station_id"
                                name="to_station_id"
                                label="To Station"
                                options={stations}
                                value={toStationId}
                                onValueChange={(value) => setToStationId(value)}
                                required
                                error={errors.to_station_id}
                            />
                            <SearchableVehicleSelect
                                id="vehicle_id"
                                name="vehicle_id"
                                label="Vehicle / Truck"
                                options={trucks}
                                value={vehicleId}
                                onValueChange={(value) => setVehicleId(value)}
                                required
                                error={errors.vehicle_id}
                            />
                            <SearchablePartySelect
                                id="driver_party_id"
                                name="driver_party_id"
                                label="Driver"
                                options={drivers}
                                value={driverPartyId}
                                onValueChange={(value) =>
                                    setDriverPartyId(value)
                                }
                                error={errors.driver_party_id}
                            />
                            <div className="space-y-1">
                                <Label htmlFor="driver_name">
                                    Driver Name (optional)
                                </Label>
                                <Input
                                    id="driver_name"
                                    value={driverName}
                                    onChange={(e) =>
                                        setDriverName(e.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="date" required>
                                    Report Date
                                </Label>
                                <Input
                                    id="date"
                                    type="date"
                                    value={date}
                                    onChange={(e) => setDate(e.target.value)}
                                    required
                                />
                            </div>
                            <div className="space-y-1 md:col-span-3">
                                <Label htmlFor="remark">Remark</Label>
                                <Input
                                    id="remark"
                                    value={remark}
                                    onChange={(e) => setRemark(e.target.value)}
                                />
                            </div>
                        </div>

                        {errors.details ? (
                            <p className="text-sm text-destructive">
                                {errors.details}
                            </p>
                        ) : null}

                        <div className="flex flex-col gap-3 border-t border-border/60 pt-4 sm:flex-row sm:items-end sm:justify-between">
                            <div className="min-w-[14rem] flex-1 space-y-1 sm:max-w-sm">
                                <Label htmlFor="add_for_station_id">
                                    Add For
                                </Label>
                                <select
                                    id="add_for_station_id"
                                    value={addForStationId}
                                    onChange={(e) =>
                                        handleAddFor(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                >
                                    <option value="">
                                        Select destination station…
                                    </option>
                                    <option value={ADD_FOR_ALL}>
                                        All stations
                                    </option>
                                    {destinationStations.map((station) => (
                                        <option
                                            key={station.id}
                                            value={station.id}
                                        >
                                            {station.name}
                                        </option>
                                    ))}
                                </select>
                                {addForMessage ? (
                                    <p className="text-xs text-muted-foreground">
                                        {addForMessage}
                                    </p>
                                ) : (
                                    <p className="text-xs text-muted-foreground">
                                        Select a destination to add matching
                                        pending bilties and inward GRs.
                                    </p>
                                )}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        selectKeys(rows.map((row) => row.key))
                                    }
                                >
                                    Select All
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={clearSelection}
                                >
                                    Clear
                                </Button>
                            </div>
                        </div>

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[760px] text-left text-sm">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-2 py-2">Select</th>
                                        <th className="px-2 py-2">Source</th>
                                        <th className="px-2 py-2">Bilty</th>
                                        <th className="px-2 py-2">Station</th>
                                        <th className="px-2 py-2">Consignee</th>
                                        <th className="px-2 py-2">Goods</th>
                                        <th className="px-2 py-2">Pkgs</th>
                                        <th className="px-2 py-2">Weight</th>
                                        <th className="px-2 py-2">
                                            Private Marka
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {stationGroups.length > 0
                                        ? stationGroups.map((group) => (
                                              <Fragment key={group.key}>
                                                  <tr className="border-b border-border/40 bg-muted/40">
                                                      <td
                                                          colSpan={6}
                                                          className="px-2 py-2 font-semibold uppercase"
                                                      >
                                                          {group.stationName}{' '}
                                                          <span className="font-normal text-muted-foreground normal-case">
                                                              (
                                                              {
                                                                  group.rows
                                                                      .length
                                                              }
                                                              )
                                                          </span>
                                                      </td>
                                                      <td className="px-2 py-2 font-semibold">
                                                          {formatQuantity(
                                                              String(
                                                                  group.packages,
                                                              ),
                                                          )}
                                                      </td>
                                                      <td className="px-2 py-2 font-semibold">
                                                          {formatKgAsMt(
                                                              String(
                                                                  group.weight,
                                                              ),
                                                          )}
                                                      </td>
                                                      <td />
                                                  </tr>
                                                  {group.rows.map((row) => (
                                                      <LoadingReportLineRow
                                                          key={row.key}
                                                          row={row}
                                                          selected={Boolean(
                                                              selectedKeys[
                                                                  row.key
                                                              ],
                                                          )}
                                                          marka={
                                                              markaByKey[
                                                                  row.key
                                                              ] ?? ''
                                                          }
                                                          onToggle={() =>
                                                              toggleRow(row.key)
                                                          }
                                                          onMarkaChange={(
                                                              value,
                                                          ) =>
                                                              setMarkaByKey(
                                                                  (prev) => ({
                                                                      ...prev,
                                                                      [row.key]:
                                                                          value,
                                                                  }),
                                                              )
                                                          }
                                                      />
                                                  ))}
                                              </Fragment>
                                          ))
                                        : null}
                                    {unselectedRows.map((row) => (
                                        <LoadingReportLineRow
                                            key={row.key}
                                            row={row}
                                            selected={false}
                                            marka={markaByKey[row.key] ?? ''}
                                            onToggle={() => toggleRow(row.key)}
                                            onMarkaChange={(value) =>
                                                setMarkaByKey((prev) => ({
                                                    ...prev,
                                                    [row.key]: value,
                                                }))
                                            }
                                        />
                                    ))}
                                    {rows.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={9}
                                                className="px-2 py-6 text-center text-muted-foreground"
                                            >
                                                No pending bilties or forward
                                                inward lines available.
                                            </td>
                                        </tr>
                                    ) : null}
                                </tbody>
                            </table>
                        </div>

                        <Button
                            type="submit"
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        >
                            Print Loading Report
                        </Button>
                    </form>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}

function LoadingReportLineRow({
    row,
    selected,
    marka,
    onToggle,
    onMarkaChange,
}: {
    row: DisplayRow;
    selected: boolean;
    marka: string;
    onToggle: () => void;
    onMarkaChange: (value: string) => void;
}) {
    return (
        <tr className="border-b border-border/60">
            <td className="px-2 py-2">
                <input type="checkbox" checked={selected} onChange={onToggle} />
            </td>
            <td className="px-2 py-2">{row.kind}</td>
            <td className="px-2 py-2 font-medium">{row.lr_number}</td>
            <td className="px-2 py-2">{row.to_station_name ?? '—'}</td>
            <td className="px-2 py-2">{row.consignee_name ?? '—'}</td>
            <td className="px-2 py-2">{row.goods_name}</td>
            <td className="px-2 py-2">{formatQuantity(row.packages)}</td>
            <td className="px-2 py-2">{formatKgAsMt(row.weight_kg)}</td>
            <td className="px-2 py-2">
                <Input
                    className="h-9"
                    value={marka}
                    onChange={(e) => onMarkaChange(e.target.value)}
                />
            </td>
        </tr>
    );
}
