import { Head, Link, router } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import {
    ArchivedRecordBanner,
    type ArchivedRecordInfo,
} from '@/components/archived-record-banner';
import { DocumentCommunicationPanel } from '@/components/communications/document-communication-panel';
import type { DocumentCommunicationSummary } from '@/components/communications/types';
import {
    DocumentDrawer,
    DocumentSectionList,
    type DocumentDrawerProps,
} from '@/components/masters/document-drawer';
import { PartloadBiltyActionDialog } from '@/components/partload/partload-bilty-action-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount, formatWeightKg, formatRate } from '@/lib/display-format';
import { freightRateTypeLabel } from '@/lib/freight-rate-type-options';

type Props = {
    is_archived?: boolean;
    archived_info?: ArchivedRecordInfo | null;
    bilty: {
        id: string;
        lr_number: string;
        lr_date: string | null;
        status: string;
        status_label: string;
        from_station_name: string | null;
        to_station_name: string | null;
        consignor_name: string | null;
        consignor_city: string | null;
        consignor_state: string | null;
        consignor_contact_number: string | null;
        consignor_gstin: string | null;
        consignee_name: string | null;
        consignee_city: string | null;
        consignee_state: string | null;
        consignee_contact_number: string | null;
        consignee_gstin: string | null;
        billing_customer_name: string | null;
        cartage_type: string | null;
        cartage_account_id: string | null;
        cartage_account_name: string | null;
        freight_payment_term_label: string | null;
        gst_liability_by: string | null;
        gst_payable_by?: {
            applicable: boolean;
            display: string;
        } | null;
        less_advance_received: string | null;
        advance_payment_mode: string | null;
        goods_value: string | null;
        external_gr_number: string | null;
        client_invoice_number: string | null;
        client_reference_number: string | null;
        lc_number: string | null;
        lc_date: string | null;
        seal_number: string | null;
        reference_by: string | null;
        reference_by_party_name: string | null;
        freight_total: string | null;
        additional_charges_total: string | null;
        cancellation_remark: string | null;
        goods: Array<{
            id: string;
            goods_label: string;
            package_type_name: string | null;
            package_count: string | null;
            actual_weight: string | null;
            charged_weight: string | null;
            freight_rate_type: string;
            freight_rate: string | null;
            freight_amount: string | null;
        }>;
        eway_bills: Array<{
            id: string;
            ewb_number: string;
            valid_until_formatted: string | null;
        }>;
        additional_charges: Array<{
            id: string;
            description: string;
            amount: string | null;
        }>;
    };
    operationalLinks: {
        challan: { number: string; status: string; url: string } | null;
        main_challan: { number: string; status: string; url: string } | null;
        inward: { number: string; url: string } | null;
        delivery_receipt: {
            number: string;
            payment_mode: string | null;
            url: string;
        } | null;
        invoice: { number: string; url: string } | null;
    };
    primaryOperation?: {
        kind: string;
        label: string;
        url: string;
    } | null;
    nextOperations?: Array<{
        kind: string;
        label: string;
        url: string;
    }>;
    accountingVouchers: Array<{
        id: string;
        voucher_number: string;
        voucher_type: string;
        voucher_date: string | null;
        status: string;
        show_url: string;
    }>;
    permissions: {
        can_view_freight: boolean;
    };
    urls: {
        index: string;
        edit: string | null;
        cancel: string | null;
        destroy: string | null;
        print: string | null;
    };
    documentDrawer?: Omit<DocumentDrawerProps, 'open' | 'onOpenChange'> | null;
    communication?: DocumentCommunicationSummary | null;
};

export default function PartloadBiltyShow({
    is_archived = false,
    archived_info = null,
    bilty,
    operationalLinks,
    primaryOperation = null,
    nextOperations = [],
    accountingVouchers,
    permissions,
    urls,
    documentDrawer = null,
    communication = null,
}: Props) {
    const toolbarOperations =
        nextOperations.length > 0
            ? nextOperations
            : primaryOperation
              ? [primaryOperation]
              : [];
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelProcessing, setCancelProcessing] = useState(false);
    const [cancelErrors, setCancelErrors] = useState<string[]>([]);
    const [docsOpen, setDocsOpen] = useState(false);

    const freight = Number(bilty.freight_total ?? 0);
    const extras = Number(bilty.additional_charges_total ?? 0);
    const advance = Number(bilty.less_advance_received ?? 0);
    const netAmount = Math.max(0, freight + extras - advance);

    const cartageModeLabel = (() => {
        const type = bilty.cartage_type?.trim();
        if (!type) {
            return null;
        }
        const normalized =
            type.toLowerCase() === 'cash'
                ? 'Cash'
                : type.toLowerCase() === 'due'
                  ? 'Due'
                  : type;
        if (normalized === 'Due' && bilty.cartage_account_name) {
            return `Cartage Mode: Due · ${bilty.cartage_account_name}`;
        }

        return `Cartage Mode: ${normalized}`;
    })();

    return (
        <>
            <Head title={`Partload Bilty ${bilty.lr_number}`} />
            <AppIndexPage>
                {is_archived ? (
                    <ArchivedRecordBanner
                        info={archived_info}
                        backHref={urls.index}
                        backLabel="Back to Archived Bilties"
                        recordLabel="partload bilty"
                    />
                ) : null}
                <AppIndexListCard
                    title={`Partload Bilty ${bilty.lr_number}`}
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {bilty.freight_payment_term_label ? (
                                <Badge variant="secondary">
                                    {bilty.freight_payment_term_label}
                                </Badge>
                            ) : null}
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>
                                    {is_archived
                                        ? 'Back to Archived Bilties'
                                        : 'Booking Register'}
                                </Link>
                            </Button>
                            {!is_archived && urls.print ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.print}>Print</Link>
                                </Button>
                            ) : null}
                            {!is_archived
                                ? toolbarOperations.map((operation, index) => (
                                      <Button
                                          key={operation.kind}
                                          asChild
                                          size="sm"
                                          variant={
                                              index === 0
                                                  ? 'default'
                                                  : 'outline'
                                          }
                                          className={
                                              index === 0
                                                  ? 'bg-[#2FB36F] text-white hover:bg-[#279960]'
                                                  : undefined
                                          }
                                      >
                                          <Link href={operation.url}>
                                              {operation.label}
                                          </Link>
                                      </Button>
                                  ))
                                : null}
                            {!is_archived && urls.edit ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={urls.edit}>Edit Bilty</Link>
                                </Button>
                            ) : null}
                            {!is_archived && urls.cancel ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    onClick={() => {
                                        setCancelErrors([]);
                                        setCancelOpen(true);
                                    }}
                                >
                                    Cancel
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="grid gap-4 p-4 lg:grid-cols-12">
                        {/* Main Detail Column */}
                        <div className="space-y-4 lg:col-span-8">
                            <div className="grid gap-3 rounded-lg border p-4 sm:grid-cols-3">
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Bilty Date
                                    </div>
                                    <div className="font-medium">
                                        {formatDisplayDate(bilty.lr_date)}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Payment Type
                                    </div>
                                    <div className="font-medium">
                                        {bilty.freight_payment_term_label ??
                                            '—'}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-muted-foreground">
                                        Route
                                    </div>
                                    <div className="font-medium">
                                        {bilty.from_station_name ?? '—'} →{' '}
                                        {bilty.to_station_name ?? '—'}
                                    </div>
                                </div>
                                {bilty.freight_payment_term_label === 'TBB' ? (
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Invoice Party (Consignor)
                                        </div>
                                        <div className="font-medium">
                                            {bilty.billing_customer_name ??
                                                bilty.consignor_name ??
                                                '—'}
                                        </div>
                                    </div>
                                ) : null}
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="rounded-lg border p-4">
                                    <div className="mb-1 text-xs font-semibold text-muted-foreground uppercase">
                                        Consignor
                                    </div>
                                    <div className="font-medium">
                                        {bilty.consignor_name ?? '—'}
                                    </div>
                                    <div className="mt-1 text-xs text-muted-foreground">
                                        {[
                                            bilty.consignor_city,
                                            bilty.consignor_state,
                                        ]
                                            .filter(Boolean)
                                            .join(', ') || '—'}
                                    </div>
                                    {bilty.consignor_gstin ? (
                                        <div className="mt-1 text-xs">
                                            GSTIN: {bilty.consignor_gstin}
                                        </div>
                                    ) : null}
                                    {bilty.consignor_contact_number ? (
                                        <div className="text-xs">
                                            Mobile:{' '}
                                            {bilty.consignor_contact_number}
                                        </div>
                                    ) : null}
                                </div>

                                <div className="rounded-lg border p-4">
                                    <div className="mb-1 text-xs font-semibold text-muted-foreground uppercase">
                                        Consignee
                                    </div>
                                    <div className="font-medium">
                                        {bilty.consignee_name ?? '—'}
                                    </div>
                                    <div className="mt-1 text-xs text-muted-foreground">
                                        {[
                                            bilty.consignee_city,
                                            bilty.consignee_state,
                                        ]
                                            .filter(Boolean)
                                            .join(', ') || '—'}
                                    </div>
                                    {bilty.consignee_gstin ? (
                                        <div className="mt-1 text-xs">
                                            GSTIN: {bilty.consignee_gstin}
                                        </div>
                                    ) : null}
                                    {bilty.consignee_contact_number ? (
                                        <div className="text-xs">
                                            Mobile:{' '}
                                            {bilty.consignee_contact_number}
                                        </div>
                                    ) : null}
                                </div>
                            </div>

                            <div className="overflow-x-auto rounded-lg border">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b bg-muted/30 text-xs text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2">
                                                Goods Name
                                            </th>
                                            <th className="px-3 py-2">
                                                Packing
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                No. of Pkg
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Actual Wt (KG)
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Charged Wt (KG)
                                            </th>
                                            {permissions.can_view_freight ? (
                                                <>
                                                    <th className="px-3 py-2">
                                                        Frt. Type
                                                    </th>
                                                    <th className="px-3 py-2 text-right">
                                                        Frt. Rate
                                                    </th>
                                                    <th className="px-3 py-2 text-right">
                                                        Goods Frt.
                                                    </th>
                                                </>
                                            ) : null}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {bilty.goods.map((row) => (
                                            <tr
                                                key={row.id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="px-3 py-2 font-medium">
                                                    {row.goods_label}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {row.package_type_name ??
                                                        '—'}
                                                </td>
                                                <td className="px-3 py-2 text-right">
                                                    {row.package_count ?? '—'}
                                                </td>
                                                <td className="px-3 py-2 text-right">
                                                    {formatWeightKg(
                                                        row.actual_weight,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 text-right">
                                                    {formatWeightKg(
                                                        row.charged_weight,
                                                    )}
                                                </td>
                                                {permissions.can_view_freight ? (
                                                    <>
                                                        <td className="px-3 py-2">
                                                            {freightRateTypeLabel(
                                                                row.freight_rate_type,
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 text-right">
                                                            {row.freight_rate
                                                                ? formatRate(
                                                                      row.freight_rate,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                        <td className="px-3 py-2 text-right font-semibold">
                                                            {row.freight_amount
                                                                ? formatAmount(
                                                                      row.freight_amount,
                                                                  )
                                                                : '—'}
                                                        </td>
                                                    </>
                                                ) : null}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            {(bilty.external_gr_number ||
                                bilty.reference_by ||
                                bilty.goods_value ||
                                bilty.client_invoice_number ||
                                bilty.client_reference_number ||
                                bilty.lc_number ||
                                bilty.lc_date ||
                                bilty.seal_number) && (
                                <div className="grid gap-3 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Private Marka
                                        </div>
                                        <div className="font-medium">
                                            {bilty.external_gr_number ?? '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Delivery At
                                        </div>
                                        <div className="font-medium">
                                            {bilty.reference_by ??
                                                bilty.reference_by_party_name ??
                                                '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Declared Value
                                        </div>
                                        <div className="font-medium">
                                            {bilty.goods_value
                                                ? formatAmount(
                                                      bilty.goods_value,
                                                  )
                                                : '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Invoice No.
                                        </div>
                                        <div className="font-medium">
                                            {bilty.client_invoice_number ?? '—'}
                                        </div>
                                    </div>
                                    {bilty.client_reference_number ? (
                                        <div>
                                            <div className="text-xs text-muted-foreground">
                                                Client Reference Number
                                            </div>
                                            <div className="font-medium">
                                                {bilty.client_reference_number}
                                            </div>
                                        </div>
                                    ) : null}
                                    {bilty.lc_number ? (
                                        <div>
                                            <div className="text-xs text-muted-foreground">
                                                LC Number
                                            </div>
                                            <div className="font-medium">
                                                {bilty.lc_number}
                                            </div>
                                        </div>
                                    ) : null}
                                    {bilty.lc_date ? (
                                        <div>
                                            <div className="text-xs text-muted-foreground">
                                                LC Date
                                            </div>
                                            <div className="font-medium">
                                                {formatDisplayDate(
                                                    bilty.lc_date,
                                                )}
                                            </div>
                                        </div>
                                    ) : null}
                                    {bilty.seal_number ? (
                                        <div>
                                            <div className="text-xs text-muted-foreground">
                                                Seal Number
                                            </div>
                                            <div className="font-medium">
                                                {bilty.seal_number}
                                            </div>
                                        </div>
                                    ) : null}
                                </div>
                            )}

                            {bilty.eway_bills.length > 0 ? (
                                <div className="rounded-lg border p-3">
                                    <div className="mb-1 text-xs font-semibold text-muted-foreground uppercase">
                                        E-Way Bills
                                    </div>
                                    <div className="flex flex-wrap gap-2 text-xs">
                                        {bilty.eway_bills.map((ewb) => (
                                            <Badge
                                                key={ewb.id}
                                                variant="outline"
                                            >
                                                {ewb.ewb_number} (Valid:{' '}
                                                {ewb.valid_until_formatted ??
                                                    '—'}
                                                )
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            ) : null}

                            {documentDrawer ? (
                                <div className="space-y-3 rounded-lg border p-4">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold">
                                            {documentDrawer.title}
                                        </span>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="secondary"
                                            onClick={() => setDocsOpen(true)}
                                        >
                                            <FileText className="mr-1.5 size-3.5" />
                                            Upload Documents
                                        </Button>
                                    </div>
                                    <DocumentSectionList
                                        sections={documentDrawer.sections}
                                        attachments={documentDrawer.attachments}
                                    />
                                </div>
                            ) : null}
                        </div>

                        {/* Sidebar: Charges, Operational Links, Accounting */}
                        <div className="space-y-4 lg:col-span-4">
                            {permissions.can_view_freight ? (
                                <div className="space-y-2 rounded-lg border bg-muted/20 p-4 text-sm">
                                    <div className="font-semibold">
                                        Charges & Total
                                    </div>
                                    <div className="flex justify-between">
                                        <span className="text-muted-foreground">
                                            Freight
                                        </span>
                                        <span>{formatAmount(freight)}</span>
                                    </div>
                                    {bilty.additional_charges.map((c) => (
                                        <div
                                            key={c.id}
                                            className="flex justify-between text-xs"
                                        >
                                            <span className="text-muted-foreground">
                                                {c.description}
                                            </span>
                                            <span>
                                                {formatAmount(c.amount ?? 0)}
                                            </span>
                                        </div>
                                    ))}
                                    {cartageModeLabel ? (
                                        <div className="text-xs text-muted-foreground">
                                            {cartageModeLabel}
                                        </div>
                                    ) : null}
                                    {advance > 0 ? (
                                        <div className="flex justify-between text-xs text-rose-700">
                                            <span>
                                                Less Advance (
                                                {bilty.advance_payment_mode ??
                                                    '—'}
                                                )
                                            </span>
                                            <span>
                                                -{formatAmount(advance)}
                                            </span>
                                        </div>
                                    ) : null}
                                    <div className="flex justify-between border-t pt-2 font-bold">
                                        <span>Net Amount</span>
                                        <span className="text-[#2FB36F]">
                                            {formatAmount(netAmount)}
                                        </span>
                                    </div>
                                    {bilty.gst_liability_by ? (
                                        <div className="text-xs text-muted-foreground">
                                            GST Liability:{' '}
                                            {bilty.gst_liability_by}
                                        </div>
                                    ) : null}
                                    {bilty.gst_payable_by?.applicable ? (
                                        <div className="text-xs text-muted-foreground">
                                            GST Payable By:{' '}
                                            {bilty.gst_payable_by.display}
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}

                            <div className="space-y-2 rounded-lg border p-4 text-sm">
                                <div className="font-semibold">
                                    Partload Lifecycle
                                </div>
                                <div className="flex justify-between text-xs">
                                    <span className="text-muted-foreground">
                                        Challan
                                    </span>
                                    {operationalLinks.challan ? (
                                        <Link
                                            href={operationalLinks.challan.url}
                                            className="text-primary hover:underline"
                                        >
                                            {operationalLinks.challan.number} (
                                            {operationalLinks.challan.status})
                                        </Link>
                                    ) : primaryOperation?.kind ===
                                      'create_challan' ? (
                                        <Link
                                            href={primaryOperation.url}
                                            className="text-primary hover:underline"
                                        >
                                            Create Challan
                                        </Link>
                                    ) : (
                                        <span>Not loaded</span>
                                    )}
                                </div>
                                <div className="flex justify-between text-xs">
                                    <span className="text-muted-foreground">
                                        Main Challan
                                    </span>
                                    {operationalLinks.main_challan ? (
                                        <Link
                                            href={
                                                operationalLinks.main_challan
                                                    .url
                                            }
                                            className="text-primary hover:underline"
                                        >
                                            {
                                                operationalLinks.main_challan
                                                    .number
                                            }{' '}
                                            (
                                            {
                                                operationalLinks.main_challan
                                                    .status
                                            }
                                            )
                                        </Link>
                                    ) : (
                                        <span>—</span>
                                    )}
                                </div>
                                <div className="flex justify-between text-xs">
                                    <span className="text-muted-foreground">
                                        Inward Register
                                    </span>
                                    {operationalLinks.inward ? (
                                        <Link
                                            href={operationalLinks.inward.url}
                                            className="text-primary hover:underline"
                                        >
                                            {operationalLinks.inward.number}
                                        </Link>
                                    ) : (
                                        <span>Pending</span>
                                    )}
                                </div>
                                <div className="flex justify-between text-xs">
                                    <span className="text-muted-foreground">
                                        Delivery Receipt
                                    </span>
                                    {operationalLinks.delivery_receipt ? (
                                        <Link
                                            href={
                                                operationalLinks
                                                    .delivery_receipt.url
                                            }
                                            className="text-primary hover:underline"
                                        >
                                            {
                                                operationalLinks
                                                    .delivery_receipt.number
                                            }
                                        </Link>
                                    ) : (
                                        <span>Pending</span>
                                    )}
                                </div>
                                <div className="flex justify-between text-xs">
                                    <span className="text-muted-foreground">
                                        Customer Invoice
                                    </span>
                                    {operationalLinks.invoice ? (
                                        <Link
                                            href={operationalLinks.invoice.url}
                                            className="text-primary hover:underline"
                                        >
                                            {operationalLinks.invoice.number}
                                        </Link>
                                    ) : (
                                        <span>Unbilled</span>
                                    )}
                                </div>
                            </div>

                            {accountingVouchers.length > 0 ? (
                                <div className="space-y-2 rounded-lg border p-4 text-sm">
                                    <div className="font-semibold">
                                        Accounting Vouchers
                                    </div>
                                    {accountingVouchers.map((v) => (
                                        <div
                                            key={v.id}
                                            className="flex justify-between text-xs"
                                        >
                                            <Link
                                                href={v.show_url}
                                                className="text-primary hover:underline"
                                            >
                                                {v.voucher_number} (
                                                {v.voucher_type})
                                            </Link>
                                            <span>{v.status}</span>
                                        </div>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                    </div>
                </AppIndexListCard>
                {!is_archived && communication ? (
                    <div className="mt-4">
                        <DocumentCommunicationPanel
                            communication={communication}
                        />
                    </div>
                ) : null}
            </AppIndexPage>

            {!is_archived && documentDrawer ? (
                <DocumentDrawer
                    open={docsOpen}
                    onOpenChange={setDocsOpen}
                    {...documentDrawer}
                />
            ) : null}

            {!is_archived ? (
                <PartloadBiltyActionDialog
                    action="cancel"
                    target={
                        cancelOpen
                            ? {
                                  biltyNumber: bilty.lr_number,
                                  biltyDate: bilty.lr_date,
                                  statusLabel: bilty.status_label,
                                  paymentTermLabel:
                                      bilty.freight_payment_term_label,
                                  from: bilty.from_station_name,
                                  to: bilty.to_station_name,
                                  consignor: bilty.consignor_name,
                                  consignee: bilty.consignee_name,
                                  billingCustomer: bilty.billing_customer_name,
                                  units: bilty.goods.reduce(
                                      (sum, row) =>
                                          sum + Number(row.package_count ?? 0),
                                      0,
                                  ),
                                  chargedWeightKg: String(
                                      bilty.goods.reduce(
                                          (sum, row) =>
                                              sum +
                                              Number(row.charged_weight ?? 0),
                                          0,
                                      ),
                                  ),
                                  netAmount: permissions.can_view_freight
                                      ? netAmount
                                      : null,
                              }
                            : null
                    }
                    onOpenChange={setCancelOpen}
                    processing={cancelProcessing}
                    errors={cancelErrors}
                    onConfirm={(remark) =>
                        router.post(
                            urls.cancel!,
                            { remark },
                            {
                                preserveScroll: true,
                                onStart: () => setCancelProcessing(true),
                                onFinish: () => setCancelProcessing(false),
                                onSuccess: () => setCancelOpen(false),
                                onError: (errors) =>
                                    setCancelErrors([
                                        ...new Set(Object.values(errors)),
                                    ]),
                            },
                        )
                    }
                />
            ) : null}
        </>
    );
}
