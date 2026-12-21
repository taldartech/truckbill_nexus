import { type ReactNode, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { getCsrfToken } from '@/lib/csrf';
import { useUlipFeature } from '@/lib/ulip-availability';
import { lookup as echallanLookup } from '@/routes/echallan';

const ULIP_VEHICLE_PATTERN = /^[A-Z0-9]{5,11}$/;

export type EchallanOffence = {
    act: string | null;
    name: string | null;
};

export type EchallanRow = {
    challan_no?: string | null;
    challan_status?: string | null;
    challan_date_time?: string | null;
    challan_place?: string | null;
    state_code?: string | null;
    department?: string | null;
    owner_name?: string | null;
    name_of_violator?: string | null;
    driver_name?: string | null;
    dl_no?: string | null;
    fine_imposed?: string | number | null;
    amount_of_fine_imposed?: string | number | null;
    received_amount?: string | number | null;
    receipt_no?: string | null;
    remark?: string | null;
    sent_to_reg_court?: string | null;
    sent_to_virtual_court?: string | null;
    sent_to_court_on?: string | null;
    date_of_proceeding?: string | null;
    court_name?: string | null;
    court_address?: string | null;
    rto_distric_name?: string | null;
    document_impounded?: string | null;
    offence_details?: EchallanOffence[];
};

export type EchallanLookupResult = {
    vehicle_number: string;
    status: string | null;
    message: string | null;
    pending_count: number;
    disposed_count: number;
    pending: EchallanRow[];
    disposed: EchallanRow[];
};

function csrfToken(): string {
    const fromMeta = getCsrfToken();
    if (fromMeta !== '') {
        return fromMeta;
    }

    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export function normalizeEchallanVehicleNumber(value: string): string {
    return value
        .trim()
        .toUpperCase()
        .replace(/[\s-]+/g, '');
}

export function isEchallanVehicleNumber(value: string): boolean {
    return ULIP_VEHICLE_PATTERN.test(normalizeEchallanVehicleNumber(value));
}

function displayValue(value: string | number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—';
    }

    const text = String(value).trim();

    return text === '' ? '—' : text;
}

function offenceText(row: EchallanRow): string {
    const offences = row.offence_details ?? [];
    if (offences.length === 0) {
        return '—';
    }

    return offences
        .map((offence) =>
            [offence.act, offence.name].filter(Boolean).join(' — '),
        )
        .filter((text) => text !== '')
        .join('; ');
}

function ChallanTable({ title, rows }: { title: string; rows: EchallanRow[] }) {
    return (
        <div className="overflow-hidden rounded-md border border-border">
            <div className="flex items-center justify-between gap-2 border-b border-border bg-muted/40 px-3 py-2">
                <p className="text-sm font-medium">{title}</p>
                <span className="text-xs text-muted-foreground">
                    {rows.length}
                </span>
            </div>
            {rows.length === 0 ? (
                <p className="px-3 py-3 text-sm text-muted-foreground">
                    No {title.toLowerCase()} challans.
                </p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[56rem] text-left text-sm">
                        <thead className="bg-muted/20 text-xs text-muted-foreground">
                            <tr>
                                <th className="px-3 py-2 font-medium">
                                    Challan no.
                                </th>
                                <th className="px-3 py-2 font-medium">Date</th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">Place</th>
                                <th className="px-3 py-2 font-medium">Fine</th>
                                <th className="px-3 py-2 font-medium">
                                    Received
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Violator
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    DL no.
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Offence
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, index) => (
                                <tr
                                    key={`${row.challan_no ?? 'challan'}-${index}`}
                                    className="border-t border-border align-top"
                                >
                                    <td className="px-3 py-2">
                                        {displayValue(row.challan_no)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.challan_date_time)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.challan_status)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.challan_place)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.fine_imposed)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.received_amount)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.name_of_violator)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {displayValue(row.dl_no)}
                                    </td>
                                    <td className="px-3 py-2">
                                        <p>{offenceText(row)}</p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            Owner:{' '}
                                            {displayValue(row.owner_name)} ·
                                            Driver:{' '}
                                            {displayValue(row.driver_name)} ·
                                            Court:{' '}
                                            {displayValue(row.court_name)} ·{' '}
                                            {displayValue(row.court_address)}
                                        </p>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

export function EchallanLookup({
    vehicleNumber,
    allowed = true,
    children,
}: {
    vehicleNumber: string;
    allowed?: boolean;
    children?: ReactNode;
}) {
    const lookupAvailable = useUlipFeature('echallan_lookup');
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [result, setResult] = useState<EchallanLookupResult | null>(null);
    const requestId = useRef(0);
    const vehicleRef = useRef(vehicleNumber);
    vehicleRef.current = vehicleNumber;

    async function fetchDetails(): Promise<void> {
        const requested = normalizeEchallanVehicleNumber(vehicleNumber);
        if (!isEchallanVehicleNumber(requested) || loading) {
            return;
        }

        const id = ++requestId.current;
        setLoading(true);
        setMessage(null);

        try {
            const response = await fetch(echallanLookup.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    vehicle_number: requested,
                }),
            });
            const body = (await response.json()) as {
                status?: string;
                message?: string;
                result?: EchallanLookupResult;
            };

            if (
                id !== requestId.current ||
                normalizeEchallanVehicleNumber(vehicleRef.current) !== requested
            ) {
                return;
            }

            if (!response.ok || body.status !== 'success' || !body.result) {
                setResult(null);
                setMessage(
                    body.message || 'E-Challan lookup could not be completed.',
                );
                return;
            }

            setResult(body.result);
            setMessage(null);
        } catch {
            if (id === requestId.current) {
                setResult(null);
                setMessage('E-Challan lookup could not be completed.');
            }
        } finally {
            if (id === requestId.current) {
                setLoading(false);
            }
        }
    }

    if (!lookupAvailable || !allowed) {
        return children ? <>{children}</> : null;
    }

    const canFetch = isEchallanVehicleNumber(vehicleNumber);

    return (
        <div className="space-y-2">
            {children ? (
                <div className="flex items-end gap-2">
                    <div className="min-w-0 flex-1">{children}</div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="mb-0.5 shrink-0"
                        disabled={!canFetch || loading}
                        onClick={() => {
                            void fetchDetails();
                        }}
                    >
                        {loading ? 'Fetching…' : 'Fetch details'}
                    </Button>
                </div>
            ) : (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs text-muted-foreground">
                        Live ULIP lookup for {vehicleNumber}. Results are shown
                        here and are not saved to this truck.
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={!canFetch || loading}
                        onClick={() => {
                            void fetchDetails();
                        }}
                    >
                        {loading ? 'Fetching…' : 'Fetch details'}
                    </Button>
                </div>
            )}
            {message ? (
                <p role="status" className="text-sm text-destructive">
                    {message}
                </p>
            ) : null}
            {result ? (
                <div className="space-y-3 rounded-md border border-border bg-muted/30 p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-sm font-medium">
                            E-Challan details for {result.vehicle_number}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            Pending {result.pending_count} · Disposed{' '}
                            {result.disposed_count}
                        </p>
                    </div>
                    <ChallanTable title="Pending" rows={result.pending} />
                    <ChallanTable title="Disposed" rows={result.disposed} />
                </div>
            ) : null}
        </div>
    );
}
