import { Head, Link, router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import type { ChallanHeaderReview } from '@/components/partload/partload-challan-dialogs';
import {
    PartloadMainChallanCancelDialog,
    PartloadMainChallanDispatchDialog,
    type MainChallanChallanReview,
} from '@/components/partload/partload-main-challan-dialogs';
import { Button } from '@/components/ui/button';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';

type Props = {
    permissions: {
        can_dispatch: boolean;
        can_cancel: boolean;
        can_view_freight?: boolean;
    };
    mainChallan: {
        main_challan_number: string;
        main_challan_date: string | null;
        status_label: string;
        from_station_name: string | null;
        to_station_name: string | null;
        vehicle_registration: string | null;
        driver_name: string | null;
        to_account_party_name: string | null;
        total_balance_type?: string | null;
        truck_freight: string | null;
        labour_charge: string | null;
        kat: string | null;
        home_delivery_charge: string | null;
        other_charge: string | null;
        cash_received: string | null;
        cash_paid: string | null;
        crossing_freight: string | null;
        cartage_dalali_pf: string | null;
        gst_amount: string | null;
        paid_amount: string | null;
        total_packages: string;
        total_weight_kg: string;
        to_pay_amount: string | null;
        total_amount: string | null;
        remark: string | null;
        created_by_name?: string | null;
        lines: Array<{
            id: string;
            challan_number: string | null;
            challan_date: string | null;
            challan_status: string | null;
            challan_status_label: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            vehicle_registration: string | null;
            total_packages: string;
            total_weight_kg: string;
            to_pay_amount: string | null;
            paid_amount: string | null;
            total_amount: string | null;
            urls: { show: string | null };
        }>;
    };
    urls: {
        index: string;
        edit?: string | null;
        print?: string | null;
        dispatch: string | null;
        cancel: string | null;
    };
    communication?: DocumentCommunicationSummary | null;
};

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="space-y-3 rounded-md border p-4">
            <h2 className="text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

export default function PartloadMainChallanShow({
    permissions,
    mainChallan,
    urls,
    communication = null,
}: Props) {
    const [openDialog, setOpenDialog] = useState<'dispatch' | 'cancel' | null>(
        null,
    );
    const [processing, setProcessing] = useState(false);
    const [dialogErrors, setDialogErrors] = useState<string[]>([]);

    const header: ChallanHeaderReview = {
        challanNumber: mainChallan.main_challan_number,
        challanDate: mainChallan.main_challan_date,
        from: mainChallan.from_station_name ?? '',
        to: mainChallan.to_station_name ?? '',
        vehicle: mainChallan.vehicle_registration ?? '—',
        driver: mainChallan.driver_name ?? '—',
    };
    const challans: MainChallanChallanReview[] = mainChallan.lines.map(
        (line) => ({
            id: line.id,
            challanNumber: line.challan_number ?? '—',
            challanDate: line.challan_date,
            from: line.from_station_name,
            to: line.to_station_name,
            vehicle: line.vehicle_registration,
            packages: line.total_packages,
            weightKg: line.total_weight_kg,
            toPay: line.to_pay_amount,
            paid: line.paid_amount,
        }),
    );
    const amount = (value: string | null) =>
        value === null ? null : Number(value || 0);
    const totalBalanceType =
        mainChallan.total_balance_type ??
        (amount(mainChallan.total_amount) !== null &&
        (amount(mainChallan.total_amount) ?? 0) >= 0
            ? 'Dr'
            : 'Cr');

    const show = (dialog: 'dispatch' | 'cancel') => {
        setDialogErrors([]);
        setOpenDialog(dialog);
    };
    const closeDialog = (open: boolean) => {
        if (!open) {
            setOpenDialog(null);
        }
    };
    const visitOptions = {
        preserveScroll: true,
        onStart: () => setProcessing(true),
        onFinish: () => setProcessing(false),
        onSuccess: () => setOpenDialog(null),
        onError: (errors: Record<string, string>) =>
            setDialogErrors([...new Set(Object.values(errors))]),
    };

    return (
        <>
            <Head title={`Main Challan ${mainChallan.main_challan_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Main Challan ${mainChallan.main_challan_number}`}
                    toolbar={
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>Back</Link>
                            </Button>
                            {urls.edit ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.edit}>Edit</Link>
                                </Button>
                            ) : null}
                            {urls.print ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.print}>Print</Link>
                                </Button>
                            ) : null}
                            {urls.dispatch && permissions.can_dispatch ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() => show('dispatch')}
                                >
                                    Dispatch
                                </Button>
                            ) : null}
                            {urls.cancel && permissions.can_cancel ? (
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={() => show('cancel')}
                                >
                                    Cancel
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="space-y-4 p-4">
                        <Section title="Main Challan Details">
                            <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                                {(
                                    [
                                        [
                                            'Main Challan No.',
                                            mainChallan.main_challan_number,
                                        ],
                                        [
                                            'Date',
                                            formatDisplayDate(
                                                mainChallan.main_challan_date,
                                            ),
                                        ],
                                        ['Status', mainChallan.status_label],
                                        [
                                            'Prepared By',
                                            mainChallan.created_by_name ?? '—',
                                        ],
                                    ] as const
                                ).map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="font-medium">{value}</dd>
                                    </div>
                                ))}
                            </dl>
                        </Section>

                        <Section title="Route & Vehicle">
                            <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                                {(
                                    [
                                        [
                                            'From Station',
                                            mainChallan.from_station_name ??
                                                '—',
                                        ],
                                        [
                                            'To Station',
                                            mainChallan.to_station_name ?? '—',
                                        ],
                                        [
                                            'Vehicle',
                                            mainChallan.vehicle_registration ??
                                                '—',
                                        ],
                                        [
                                            'Driver',
                                            mainChallan.driver_name ?? '—',
                                        ],
                                    ] as const
                                ).map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="font-medium">{value}</dd>
                                    </div>
                                ))}
                            </dl>
                        </Section>

                        <Section title="Linked Challans">
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[760px] text-left text-sm">
                                    <thead className="border-b text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2 font-medium">
                                                #
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Challan No
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Date
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                From Station
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                To Station
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Packages
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Weight (KG)
                                            </th>
                                            <th className="px-3 py-2 text-right font-medium">
                                                Amount
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {mainChallan.lines.map(
                                            (line, index) => (
                                                <tr
                                                    key={line.id}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="px-3 py-2">
                                                        {index + 1}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.urls.show ? (
                                                            <Link
                                                                href={
                                                                    line.urls
                                                                        .show
                                                                }
                                                                className="text-primary hover:underline"
                                                            >
                                                                {
                                                                    line.challan_number
                                                                }
                                                            </Link>
                                                        ) : (
                                                            line.challan_number
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {formatDisplayDate(
                                                            line.challan_date,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.from_station_name ??
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.to_station_name ??
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatQuantity(
                                                            line.total_packages,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatWeightKg(
                                                            line.total_weight_kg,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatAmount(
                                                            line.total_amount,
                                                        )}
                                                    </td>
                                                </tr>
                                            ),
                                        )}
                                        {mainChallan.lines.length === 0 ? (
                                            <tr>
                                                <td
                                                    className="px-3 py-6 text-muted-foreground"
                                                    colSpan={8}
                                                >
                                                    No challans loaded
                                                </td>
                                            </tr>
                                        ) : null}
                                    </tbody>
                                </table>
                            </div>
                        </Section>

                        <Section title="Charges & Total">
                            <div className="grid gap-6 lg:grid-cols-2">
                                <dl className="space-y-1.5 text-sm">
                                    {(
                                        [
                                            [
                                                'Total Weight (KG)',
                                                formatWeightKg(
                                                    mainChallan.total_weight_kg,
                                                ),
                                            ],
                                            [
                                                'Total Nugs',
                                                formatQuantity(
                                                    mainChallan.total_packages,
                                                ),
                                            ],
                                            [
                                                'To Pay',
                                                formatAmount(
                                                    mainChallan.to_pay_amount,
                                                ),
                                            ],
                                            [
                                                'Paid/Adv',
                                                formatAmount(
                                                    mainChallan.paid_amount,
                                                ),
                                            ],
                                            [
                                                'Crossing Freight',
                                                formatAmount(
                                                    mainChallan.crossing_freight,
                                                ),
                                            ],
                                            [
                                                'Cartage / Dalali / PF',
                                                formatAmount(
                                                    mainChallan.cartage_dalali_pf,
                                                ),
                                            ],
                                            [
                                                'GST Tax',
                                                formatAmount(
                                                    mainChallan.gst_amount,
                                                ),
                                            ],
                                        ] as const
                                    ).map(([label, value]) => (
                                        <div
                                            key={label}
                                            className="flex justify-between gap-3"
                                        >
                                            <dt className="text-muted-foreground">
                                                {label}
                                            </dt>
                                            <dd className="font-medium tabular-nums">
                                                {value}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                <dl className="space-y-1.5 text-sm">
                                    {(
                                        [
                                            [
                                                'Labour Commission',
                                                mainChallan.labour_charge,
                                            ],
                                            ['Kat', mainChallan.kat],
                                            [
                                                'Home Delivery',
                                                mainChallan.home_delivery_charge,
                                            ],
                                            [
                                                'Truck Freight',
                                                mainChallan.truck_freight,
                                            ],
                                            [
                                                'Cash Receive',
                                                mainChallan.cash_received,
                                            ],
                                            [
                                                'Cash Paid',
                                                mainChallan.cash_paid,
                                            ],
                                            [
                                                'To (Account)',
                                                mainChallan.to_account_party_name ??
                                                    '—',
                                            ],
                                        ] as const
                                    ).map(([label, value]) => (
                                        <div
                                            key={label}
                                            className="flex justify-between gap-3"
                                        >
                                            <dt className="text-muted-foreground">
                                                {label}
                                            </dt>
                                            <dd className="font-medium tabular-nums">
                                                {label === 'To (Account)'
                                                    ? value
                                                    : formatAmount(value)}
                                            </dd>
                                        </div>
                                    ))}
                                    <div className="flex justify-between gap-3 border-t pt-2 font-semibold">
                                        <span>TOTAL</span>
                                        <div className="flex items-center gap-2">
                                            <span className="rounded border px-1.5 py-0.5 text-xs font-semibold uppercase">
                                                {totalBalanceType}
                                            </span>
                                            <span className="tabular-nums">
                                                {formatAmount(
                                                    mainChallan.total_amount,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                </dl>
                            </div>
                        </Section>

                        <Section title="Remark">
                            <p className="text-sm">
                                {mainChallan.remark?.trim()
                                    ? mainChallan.remark
                                    : '—'}
                            </p>
                        </Section>
                    </div>
                </AppIndexListCard>
                <div className="mt-4">
                    <DocumentCommunicationPanel communication={communication} />
                </div>
            </AppIndexPage>

            {urls.dispatch ? (
                <PartloadMainChallanDispatchDialog
                    open={openDialog === 'dispatch'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    challans={challans}
                    settlement={{
                        toPay: amount(mainChallan.to_pay_amount),
                        paid: amount(mainChallan.paid_amount),
                        crossingFreight: amount(mainChallan.crossing_freight),
                        truckFreight: amount(mainChallan.truck_freight),
                        labourCharge: amount(mainChallan.labour_charge),
                        kat: amount(mainChallan.kat),
                        homeDeliveryCharge: amount(
                            mainChallan.home_delivery_charge,
                        ),
                        otherCharge: null,
                        cashPaid: amount(mainChallan.cash_paid),
                        cashReceived: amount(mainChallan.cash_received),
                        cartageDalaliPf: amount(mainChallan.cartage_dalali_pf),
                        gstAmount: amount(mainChallan.gst_amount),
                        netTotal: amount(mainChallan.total_amount),
                        totalBalanceType:
                            totalBalanceType === 'Dr' ||
                            totalBalanceType === 'Cr'
                                ? totalBalanceType
                                : null,
                        settlementParty:
                            mainChallan.to_account_party_name ?? null,
                    }}
                    onConfirm={() =>
                        router.post(urls.dispatch!, {}, visitOptions)
                    }
                />
            ) : null}

            {urls.cancel ? (
                <PartloadMainChallanCancelDialog
                    open={openDialog === 'cancel'}
                    onOpenChange={closeDialog}
                    processing={processing}
                    errors={dialogErrors}
                    header={header}
                    statusLabel={mainChallan.status_label}
                    challanCount={mainChallan.lines.length}
                    total={mainChallan.total_amount}
                    onConfirm={(remark) =>
                        router.post(
                            urls.cancel!,
                            { cancellation_remark: remark },
                            visitOptions,
                        )
                    }
                />
            ) : null}
        </>
    );
}
