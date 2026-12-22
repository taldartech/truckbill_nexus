import { Head, Link } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';
import { GstPayableByTicks } from '@/components/bilty/gst-payable-by-ticks';
import { Button } from '@/components/ui/button';
import { LegacyPartloadBiltyCopy } from '@/components/partload/legacy-partload-bilty-copy';
import { PartloadBilingualBiltyCopy } from '@/components/partload/partload-bilingual-bilty-copy';
import { PrintDocumentShell } from '@/components/print/print-document-shell';
import { TruckBillPrintBrand } from '@/components/print/truckbill-print-brand';
import {
    isLegacyPartloadLayout,
    supportsMultiCopyPerPage,
    type PrintTemplateProps,
} from '@/lib/print-template';
import {
    formatAmount,
    formatKgAsMt,
    formatPercent,
} from '@/lib/display-format';
import { goodsDescriptionWithHsn } from '@/lib/bilty-goods';
import { formatPostalAddressLine } from '@/lib/postal-address';

type PrintCopy = {
    key: string;
    label: string;
    show_amount: boolean;
    payment_stamp: string;
};

type GstSummary = {
    gst_rate_percent: number;
    gst_exemption_limit: number;
    exempted: boolean;
    gst_amount: number;
    grand_total: number;
    gst_liability_by: string | null;
};

type LorryReceipt = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow_context: string;
    trip_pickup_code?: string | null;
    trip_drop_code?: string | null;
    status: string;
    from_text: string | null;
    to_text: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    consignor_name: string | null;
    consignor_address?: string | null;
    consignor_city?: string | null;
    consignor_state?: string | null;
    consignor_gstin?: string | null;
    consignor_contact_number?: string | null;
    consignee_name: string | null;
    consignee_address?: string | null;
    consignee_city?: string | null;
    consignee_state?: string | null;
    consignee_gstin?: string | null;
    consignee_contact_number?: string | null;
    client_invoice_number?: string | null;
    lc_number?: string | null;
    lc_date?: string | null;
    seal_number?: string | null;
    billing_customer_name?: string | null;
    billing_customer_gstin?: string | null;
    vehicle_registration?: string | null;
    driver_name?: string | null;
    intended_payee_type?: string | null;
    intended_payee_party_name?: string | null;
    reference_by?: string | null;
    reference_by_party_name?: string | null;
    goods_value: string | null;
    declared_value?: string | null;
    freight_total: string;
    additional_charges_total: string;
    freight_payment_term?: string | null;
    freight_payment_term_label?: string | null;
    gst_liability_by?: string | null;
    gst_payable_by?: {
        applicable: boolean;
        options: Array<{ key: string; label: string; ticked: boolean }>;
    } | null;
    less_advance_received?: string | null;
    advance_payment_mode?: string | null;
    trip_planning?: {
        trip_type?: string | null;
        route_legs?: Array<{
            id: string;
            sequence_no: number;
            from_station_name: string | null;
            to_station_name: string | null;
            lorry_receipt_id: string | null;
            is_return_leg: boolean;
            is_empty_leg: boolean;
            goods_type_name: string | null;
            goods_description: string | null;
            actual_weight: string | null;
            charged_weight: string | null;
            freight_amount: string | null;
        }>;
        sibling_bilties?: Array<{
            id: string;
            lr_number: string;
            trip_pickup_code: string | null;
            trip_drop_code: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
        }>;
    } | null;
    goods: Array<{
        id: string;
        goods_type_name?: string | null;
        goods_description: string | null;
        goods_label?: string | null;
        hsn_code?: string | null;
        package_count: string | null;
        actual_weight: string | null;
        charged_weight: string | null;
        freight_rate_type: string;
        freight_rate: string;
        freight_amount: string;
    }>;
    eway_bills: Array<{
        id: string;
        ewb_number: string;
        ewb_date?: string | null;
        valid_until: string | null;
        valid_until_formatted?: string | null;
    }>;
    additional_charges: Array<{
        id: string;
        description: string;
        amount: string;
    }>;
};

type Props = {
    company: {
        name: string;
        gstin?: string | null;
        pan?: string | null;
        registered_address?: string | null;
        city?: string | null;
        state?: string | null;
        pin?: string | null;
        mobile?: string | null;
        logo_url?: string | null;
        signature_url?: string | null;
    };
    branch: {
        name: string;
        address?: string | null;
        gstin?: string | null;
        contact_number?: string | null;
    };
    lorryReceipt: LorryReceipt;
    tripLorryReceipts?: LorryReceipt[];
    copies?: PrintCopy[];
    gstSummary?: GstSummary | null;
    urls: { show: string; pdf?: string };
    printTemplate?: PrintTemplateProps;
};

const LEGACY_CAUTION =
    "This consignment will not be detained, delivered, re-quoted, or re-booked without consignee Bank's written permission.";

const LEGACY_INSURANCE =
    'The Consignor has stated that* He has not insured the consignment or* He has insured the consignment Policy No. Date Amount Risk.Question is that:';

const LEGACY_NOTICE =
    'The consignment covered by this set of Special Good Receipt (Bilty) form shall be stored under control of the Transport Operator and shall be delivered to the consignee Party, whose name as mentioned in the Good Receipt (Bilty). It will under no circumstances be delivered to anyone without the written authority from the Consignee party or its order recorded on the Consignee copy or on separate Letter of Authority.';

function formatLegacyLrDate(lrDate: string | null): string {
    if (!lrDate) {
        return '—';
    }
    const [year, month, day] = lrDate.slice(0, 10).split('-');
    if (!year || !month || !day) {
        return lrDate;
    }

    return `${day}.${month}.${year}`;
}

function formatPrintDate(value: string | null | undefined): string {
    if (!value) {
        return '';
    }
    const [year, month, day] = value.slice(0, 10).split('-');
    if (!year || !month || !day) {
        return value;
    }

    return `${day}-${month}-${year}`;
}

function companyAddressLine(
    company: Props['company'],
    branch: Props['branch'],
): string {
    const contact = branch.contact_number || company.mobile;
    const base = formatPostalAddressLine(
        branch.address || company.registered_address || '',
        company.city,
        company.state,
        company.pin,
    );
    if (base && contact) {
        return `${base}, Ph. ${contact}`;
    }

    return base || (contact ? `Ph. ${contact}` : '—');
}

function partyPostalAddress(party: {
    address?: string | null;
    city?: string | null;
    state?: string | null;
}): string {
    return formatPostalAddressLine(party.address, party.city, party.state);
}

function sumGoodsPackages(goods: LorryReceipt['goods']): string {
    let total = 0;
    let hasValue = false;
    for (const row of goods) {
        const parsed = Number.parseInt(String(row.package_count ?? ''), 10);
        if (!Number.isNaN(parsed)) {
            total += parsed;
            hasValue = true;
        }
    }

    return hasValue ? String(total) : '—';
}

function sumGoodsWeightMt(goods: LorryReceipt['goods']): string {
    let totalKg = 0;
    let hasValue = false;
    for (const row of goods) {
        const charged = Number.parseFloat(String(row.charged_weight ?? ''));
        if (!Number.isNaN(charged)) {
            totalKg += charged;
            hasValue = true;
        }
    }

    return hasValue ? formatKgAsMt(String(totalKg)) : '—';
}

function primaryGoodsDescription(lorryReceipt: LorryReceipt): string {
    if (lorryReceipt.goods.length === 0) {
        return '—';
    }

    const first = lorryReceipt.goods[0];
    return (
        first.goods_label ||
        first.goods_description ||
        first.goods_type_name ||
        '—'
    );
}

type LegacyCopyProps = {
    variant: 'a' | 'c';
    copy: PrintCopy;
    company: Props['company'];
    branch: Props['branch'];
    lorryReceipt: LorryReceipt;
    showFreight: boolean;
    gstSummary?: GstSummary | null;
};

function LegacyModernBiltyCopy({
    copy,
    company,
    branch,
    lorryReceipt,
    showFreight,
    gstSummary,
    hideBranding = false,
}: LegacyCopyProps & { hideBranding?: boolean }) {
    const gstin = branch.gstin || company.gstin || '—';
    const fromRoute =
        [lorryReceipt.from_station_name, lorryReceipt.from_text]
            .filter(Boolean)
            .join(', ') || '—';
    const toRoute =
        [lorryReceipt.to_station_name, lorryReceipt.to_text]
            .filter(Boolean)
            .join(', ') || '—';
    const unloading =
        lorryReceipt.to_station_name || lorryReceipt.to_text || '—';
    const eway = lorryReceipt.eway_bills[0];
    const ewayLine = eway
        ? `${eway.ewb_number}${eway.valid_until_formatted || eway.valid_until ? ` (${eway.valid_until_formatted || eway.valid_until})` : ''}`
        : null;
    const showAmount = copy.show_amount && showFreight;
    const totalFreight =
        gstSummary && !gstSummary.exempted
            ? formatAmount(String(gstSummary.grand_total))
            : formatAmount(lorryReceipt.freight_total);

    return (
        <>
            <div className="lr-sheet__ribbon">
                Lorry Receipt / Good Receipt / Bilty Copy —{' '}
                <span className="font-bold">{lorryReceipt.lr_number}</span>
            </div>
            <div className="lr-sheet__inner">
                <table className="lr-bilty-table">
                    <tbody>
                        <tr>
                            <td colSpan={12} className="text-center font-bold">
                                <p className="legacy-lr-fs-5">{company.name}</p>
                                <p>{companyAddressLine(company, branch)}</p>
                                <p>GST No: {gstin}</p>
                            </td>
                        </tr>
                        <tr className="legacy-lr-caution-row">
                            <td colSpan={3} className="text-center font-bold">
                                CAUTION
                            </td>
                            <td colSpan={3} className="text-center font-bold">
                                INSURANCE
                            </td>
                            <td colSpan={6} className="text-center font-bold">
                                NOTICE
                            </td>
                        </tr>
                        <tr>
                            <td colSpan={3} className="legacy-lr-values">
                                {LEGACY_CAUTION}
                            </td>
                            <td colSpan={3} className="legacy-lr-values">
                                {LEGACY_INSURANCE}
                            </td>
                            <td colSpan={6} className="legacy-lr-values">
                                {LEGACY_NOTICE}
                            </td>
                        </tr>
                        <tr>
                            <td colSpan={3}>
                                <p className="font-bold">LR No.:</p>
                                <p className="legacy-lr-values font-bold">
                                    {lorryReceipt.lr_number}
                                </p>
                            </td>
                            <td colSpan={3}>
                                <p className="font-bold">Truck Owner PAN:</p>
                                <p className="legacy-lr-values">—</p>
                            </td>
                            <td colSpan={2}>
                                <p className="font-bold">LR Date:</p>
                                <p className="legacy-lr-values">
                                    {formatLegacyLrDate(lorryReceipt.lr_date)}
                                </p>
                            </td>
                            <td colSpan={2}>
                                <p className="font-bold">Truck Number:</p>
                                <p className="legacy-lr-values font-bold">
                                    {lorryReceipt.vehicle_registration ?? '—'}
                                </p>
                            </td>
                            <td colSpan={2}>
                                <p className="font-bold">Invoice No:</p>
                                <p className="legacy-lr-values">
                                    {lorryReceipt.client_invoice_number ?? ''}
                                </p>
                            </td>
                        </tr>
                        {lorryReceipt.seal_number ? (
                            <tr>
                                <td colSpan={8}>
                                    <p>
                                        <span className="font-bold">
                                            Seal Number:
                                        </span>{' '}
                                        <span className="legacy-lr-values">
                                            {lorryReceipt.seal_number}
                                        </span>
                                    </p>
                                </td>
                            </tr>
                        ) : null}
                        <tr>
                            <td colSpan={8}>
                                <p>
                                    <span className="font-bold">
                                        Consignor&apos;s Name:
                                    </span>{' '}
                                    <span className="legacy-lr-values">
                                        {lorryReceipt.consignor_name ?? '—'}
                                    </span>{' '}
                                    <span className="font-bold">GST NO:</span>{' '}
                                    <span className="legacy-lr-values">
                                        {lorryReceipt.consignor_gstin ?? '—'}
                                    </span>
                                </p>
                                <p>
                                    <span className="font-bold">
                                        Consignee&apos;s Name:
                                    </span>{' '}
                                    <span className="legacy-lr-values">
                                        {lorryReceipt.consignee_name ?? '—'}
                                    </span>{' '}
                                    <span className="font-bold">GST NO</span>{' '}
                                    <span className="legacy-lr-values">
                                        {lorryReceipt.consignee_gstin ?? '—'}
                                    </span>
                                </p>
                            </td>
                            <td colSpan={4} className="font-bold">
                                <p>
                                    <span className="font-bold">From:</span>{' '}
                                    <span className="legacy-lr-values">
                                        {fromRoute}
                                    </span>
                                </p>
                                <p>
                                    <span className="font-bold">To:</span>{' '}
                                    <span className="legacy-lr-values">
                                        {toRoute}
                                    </span>
                                </p>
                                <p>
                                    <span className="font-bold">
                                        Unloading Station:
                                    </span>{' '}
                                    <span className="legacy-lr-values">
                                        {unloading}
                                    </span>
                                </p>
                            </td>
                        </tr>
                        <tr className="text-center">
                            <td colSpan={7} className="text-center font-bold">
                                Description(said to contain)/ Product
                                Description
                            </td>
                            <td colSpan={3} className="text-center font-bold">
                                No Of Units
                            </td>
                            <td colSpan={2} className="text-center font-bold">
                                Weight(MT)
                            </td>
                        </tr>
                        <tr className="text-center">
                            <td colSpan={7} className="legacy-lr-values">
                                {primaryGoodsDescription(lorryReceipt)}
                            </td>
                            <td colSpan={3} className="legacy-lr-values">
                                {sumGoodsPackages(lorryReceipt.goods)}
                            </td>
                            <td colSpan={2} className="legacy-lr-values">
                                {sumGoodsWeightMt(lorryReceipt.goods)}
                            </td>
                        </tr>
                        <tr className="text-center">
                            <td colSpan={7} className="legacy-lr-values">
                                Total
                            </td>
                            <td colSpan={3} className="legacy-lr-values">
                                {sumGoodsPackages(lorryReceipt.goods)}
                            </td>
                            <td colSpan={2} className="legacy-lr-values">
                                {sumGoodsWeightMt(lorryReceipt.goods)}
                            </td>
                        </tr>
                        <tr>
                            <td colSpan={9}>
                                {ewayLine ? (
                                    <>
                                        <span className="font-bold">
                                            Eway Bill:
                                        </span>{' '}
                                        <span className="legacy-lr-values">
                                            {ewayLine}
                                        </span>
                                    </>
                                ) : null}
                            </td>
                            <td colSpan={3}>
                                <span className="font-bold">TotalFreight:</span>{' '}
                                <span className="legacy-lr-values">
                                    {showAmount ? totalFreight : ''}
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td colSpan={8}>
                                <p>AT OWNERS RISK</p>
                                <p>
                                    Declaration: We hereby declare that we have
                                    not availed input credit on capital goods
                                    and for providing services.
                                </p>
                                {lorryReceipt.gst_liability_by ? (
                                    <p>
                                        GST liability:{' '}
                                        {lorryReceipt.gst_liability_by}
                                    </p>
                                ) : null}
                                <GstPayableByTicks
                                    applicable={
                                        lorryReceipt.gst_payable_by?.applicable
                                    }
                                    options={
                                        lorryReceipt.gst_payable_by?.options
                                    }
                                />
                                <p>{copy.label}</p>
                            </td>
                            <td colSpan={4} className="text-right align-bottom">
                                <div>For {company.name}</div>
                                {company.signature_url ? (
                                    <img
                                        src={company.signature_url}
                                        alt="Authorized signature"
                                        className="ml-auto max-h-9 max-w-[100px] object-contain"
                                    />
                                ) : (
                                    <div className="h-9" />
                                )}
                                <div>Authorized Signature</div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                {!hideBranding ? <TruckBillPrintBrand /> : null}
            </div>
        </>
    );
}

export default function LorryReceiptPrint(props: Props) {
    const lrsToPrint =
        props.tripLorryReceipts && props.tripLorryReceipts.length > 1
            ? props.tripLorryReceipts
            : [props.lorryReceipt];

    return (
        <>
            {lrsToPrint.map((lr, index) => (
                <div
                    key={lr.id}
                    className={index > 0 ? 'break-before-page' : undefined}
                >
                    <SingleLorryReceiptPrint
                        {...props}
                        lorryReceipt={lr}
                        hideToolbar={index > 0}
                    />
                </div>
            ))}
        </>
    );
}

function SingleLorryReceiptPrint({
    company,
    branch,
    lorryReceipt,
    copies,
    gstSummary,
    urls,
    printTemplate,
    hideToolbar = false,
}: Props & { hideToolbar?: boolean }) {
    const activeCopies: PrintCopy[] =
        copies && copies.length > 0
            ? copies
            : [
                  {
                      key: 'office',
                      label: 'Office Copy',
                      show_amount: true,
                      payment_stamp:
                          lorryReceipt.freight_payment_term_label?.toUpperCase() ??
                          '',
                  },
              ];

    const canToggleFreight =
        printTemplate?.any_copy_allows_freight !== false &&
        activeCopies.some((c) => c.show_amount);

    const canFitMultiPerPage = supportsMultiCopyPerPage(
        printTemplate,
        activeCopies.length,
    );

    const [copiesPerPage, setCopiesPerPage] = useState<'multi' | 'single'>(
        canFitMultiPerPage ? 'multi' : 'single',
    );
    const effectiveCopiesPerPage = canFitMultiPerPage
        ? copiesPerPage
        : 'single';

    const [showFreight, setShowFreight] = useState<boolean>(() => {
        if (!canToggleFreight) {
            return false;
        }
        if (typeof window !== 'undefined') {
            const params = new URLSearchParams(window.location.search);
            if (params.has('with_freight')) {
                return params.get('with_freight') === '1';
            }
        }
        return true;
    });
    // Each Bilty prints only the legs it bills: a Round Trip return customer never sees outward freight.
    const printedRouteLegs = (
        lorryReceipt.trip_planning?.route_legs ?? []
    ).filter(
        (leg) =>
            leg.lorry_receipt_id === lorryReceipt.id ||
            leg.lorry_receipt_id === null,
    );

    const declaredValue = lorryReceipt.declared_value ?? '';
    const layoutVariant = printTemplate?.layout_variant ?? null;
    const isLegacyModernA = layoutVariant === 'legacy_modern_a';
    const isLegacyModernC = layoutVariant === 'legacy_modern_c';
    const isBrokerClassic = layoutVariant === 'broker_classic';
    const isOwnFleetBiltyGst = layoutVariant === 'ownfleet_bilty_gst';
    const isOwnFleetBilty =
        layoutVariant === 'ownfleet_bilty' || isOwnFleetBiltyGst;
    const isLegacyModern =
        isLegacyModernA || isLegacyModernC || isBrokerClassic;
    const isLegacyPartload = isLegacyPartloadLayout(printTemplate);
    const isPartloadBilingual =
        printTemplate?.layout_variant === 'partload_bilingual' ||
        printTemplate?.template_key === 'partload_bilingual';

    const copyPages: PrintCopy[][] = [];
    if (isLegacyPartload || isPartloadBilingual) {
        const step = effectiveCopiesPerPage === 'multi' ? 2 : 1;
        for (let index = 0; index < activeCopies.length; index += step) {
            copyPages.push(activeCopies.slice(index, index + step));
        }
    }

    const renderLegacyCopy = (copy: PrintCopy, sheetClass: string) => (
        <article
            key={copy.key}
            data-copy-label={copy.label}
            className={`lr-bilty-wrap lr-sheet ${sheetClass}`}
        >
            <LegacyModernBiltyCopy
                variant={isLegacyModernC ? 'c' : 'a'}
                copy={copy}
                company={company}
                branch={branch}
                lorryReceipt={lorryReceipt}
                showFreight={showFreight}
                gstSummary={gstSummary}
                hideBranding={isBrokerClassic}
            />
        </article>
    );

    return (
        <>
            <Head title={`Print LR ${lorryReceipt.lr_number}`} />
            <PrintDocumentShell
                printTemplate={printTemplate}
                className={
                    isLegacyPartload
                        ? 'mx-auto max-w-[980px] print:max-w-none'
                        : isLegacyModern
                          ? 'mx-auto max-w-4xl p-6 print:max-w-none print:p-0'
                          : 'mx-auto max-w-4xl space-y-8 p-6 print:p-0'
                }
            >
                {!hideToolbar ? (
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3 print:hidden">
                        <Button asChild variant="secondary">
                            <Link href={urls.show}>Back</Link>
                        </Button>
                        <div className="flex items-center gap-2">
                            {canFitMultiPerPage ? (
                                <div className="inline-flex rounded-md border border-border bg-muted/40 p-0.5 text-xs">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setCopiesPerPage('multi')
                                        }
                                        className={`rounded px-2.5 py-1 font-medium transition ${
                                            effectiveCopiesPerPage === 'multi'
                                                ? 'bg-background text-foreground shadow-xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        Multi per page
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setCopiesPerPage('single')
                                        }
                                        className={`rounded px-2.5 py-1 font-medium transition ${
                                            effectiveCopiesPerPage === 'single'
                                                ? 'bg-background text-foreground shadow-xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        Single per page
                                    </button>
                                </div>
                            ) : null}
                            {canToggleFreight ? (
                                <div
                                    className="inline-flex rounded-md border border-border bg-muted/40 p-0.5 text-xs"
                                    role="group"
                                    aria-label="Freight display on bilty"
                                >
                                    <button
                                        type="button"
                                        onClick={() => setShowFreight(false)}
                                        className={`rounded px-2.5 py-1 font-medium transition ${
                                            !showFreight
                                                ? 'bg-background text-foreground shadow-xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        Without freight
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setShowFreight(true)}
                                        className={`rounded px-2.5 py-1 font-medium transition ${
                                            showFreight
                                                ? 'bg-background text-foreground shadow-xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        With freight
                                    </button>
                                </div>
                            ) : null}
                            {urls.pdf ? (
                                <Button asChild variant="outline" size="sm">
                                    <a
                                        href={`${urls.pdf}${urls.pdf.includes('?') ? '&' : '?'}with_freight=${showFreight ? '1' : '0'}`}
                                        data-testid="download-document-pdf"
                                    >
                                        <Download className="mr-1.5 size-4" />
                                        Download PDF
                                    </a>
                                </Button>
                            ) : null}
                            <Button
                                type="button"
                                onClick={() => window.print()}
                            >
                                Print
                            </Button>
                        </div>
                    </div>
                ) : null}

                {isPartloadBilingual
                    ? copyPages.map((pageCopies, pageIndex) => (
                          <div key={`pb-page-${pageIndex}`}>
                              <div className="space-y-3">
                                  {pageCopies.map((copy) => (
                                      <PartloadBilingualBiltyCopy
                                          key={copy.key}
                                          copy={copy}
                                          company={company}
                                          branch={branch}
                                          lorryReceipt={lorryReceipt}
                                          showFreight={showFreight}
                                          gstSummary={gstSummary}
                                          showInvocation={
                                              printTemplate?.options
                                                  ?.show_invocation ?? true
                                          }
                                          showLogoWatermark={
                                              printTemplate?.options
                                                  ?.show_logo_watermark ?? true
                                          }
                                          showCompanyLogo={
                                              printTemplate?.options
                                                  ?.show_company_logo ?? true
                                          }
                                      />
                                  ))}
                              </div>
                              {pageIndex < copyPages.length - 1 ? (
                                  <div className="h-4 print:hidden" />
                              ) : null}
                          </div>
                      ))
                    : null}

                {isLegacyPartload && !isPartloadBilingual
                    ? copyPages.map((pageCopies, pageIndex) => (
                          <div key={`pl-page-${pageIndex}`}>
                              <div className="pl-bilty-page">
                                  {pageCopies.map((copy) => (
                                      <LegacyPartloadBiltyCopy
                                          key={copy.key}
                                          copy={copy}
                                          company={company}
                                          branch={branch}
                                          lorryReceipt={lorryReceipt}
                                          showFreight={showFreight}
                                          gstSummary={gstSummary}
                                      />
                                  ))}
                              </div>
                              {pageIndex < copyPages.length - 1 ? (
                                  <div className="h-4 print:hidden" />
                              ) : null}
                          </div>
                      ))
                    : null}

                {isLegacyModern && !isLegacyPartload && !isOwnFleetBilty ? (
                    isLegacyModernC ? (
                        <div className="lr-theme-c lr-bilty-page-pair">
                            {activeCopies.map((copy, copyIndex) => (
                                <div key={copy.key}>
                                    {copyIndex > 0 ? (
                                        <div className="lr-cut-line">
                                            Cut here — separate copies
                                        </div>
                                    ) : null}
                                    {renderLegacyCopy(copy, 'lr-sheet--c')}
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div
                            className={
                                isBrokerClassic
                                    ? 'lr-theme-classic'
                                    : 'lr-theme-a'
                            }
                        >
                            {activeCopies.map((copy, copyIndex) => (
                                <div
                                    key={copy.key}
                                    className={`break-inside-avoid ${
                                        isBrokerClassic
                                            ? 'mb-3 border border-black bg-white px-1 pt-1 pb-0.5'
                                            : ''
                                    } ${
                                        effectiveCopiesPerPage === 'single'
                                            ? copyIndex > 0
                                                ? 'break-before-page'
                                                : ''
                                            : copyIndex > 0 &&
                                                copyIndex % 2 === 0
                                              ? 'break-before-page'
                                              : ''
                                    }`}
                                >
                                    {renderLegacyCopy(copy, 'lr-sheet--a')}
                                    {isBrokerClassic ? (
                                        <TruckBillPrintBrand />
                                    ) : null}
                                </div>
                            ))}
                        </div>
                    )
                ) : null}

                {isOwnFleetBilty && !isLegacyPartload
                    ? activeCopies.map((copy, copyIndex) => {
                          const showAmount = copy.show_amount && showFreight;
                          const ewb = lorryReceipt.eway_bills[0];
                          const consignorAddressLine = partyPostalAddress({
                              address: lorryReceipt.consignor_address,
                              city: lorryReceipt.consignor_city,
                              state: lorryReceipt.consignor_state,
                          });
                          const consigneeAddressLine = partyPostalAddress({
                              address: lorryReceipt.consignee_address,
                              city: lorryReceipt.consignee_city,
                              state: lorryReceipt.consignee_state,
                          });
                          const companyHeaderAddress = (() => {
                              const line = formatPostalAddressLine(
                                  branch.address ?? company.registered_address,
                                  company.city,
                                  company.state,
                                  company.pin,
                              );
                              const phone =
                                  branch.contact_number || company.mobile;
                              if (line && phone) {
                                  return `${line}, Ph. ${phone}`;
                              }

                              return line || (phone ? `Ph. ${phone}` : '');
                          })();
                          const totalPkgs = lorryReceipt.goods.reduce(
                              (sum, g) => sum + Number(g.package_count ?? 0),
                              0,
                          );
                          const totalWeight = lorryReceipt.goods.reduce(
                              (sum, g) =>
                                  sum +
                                  Number(
                                      g.charged_weight ?? g.actual_weight ?? 0,
                                  ),
                              0,
                          );
                          return (
                              <div
                                  key={copy.key}
                                  className={`break-inside-avoid border border-black bg-white px-1 pt-1 pb-0.5 ${copyIndex > 0 ? 'print:break-before-page' : ''}`}
                              >
                                  <article
                                      data-copy-label={copy.label}
                                      className="border border-black bg-white p-2 text-[10px] text-black"
                                  >
                                      <div className="flex items-start justify-between px-1 pb-2">
                                          <div>
                                              <div className="mb-0.5 flex items-center gap-2.5">
                                                  {(printTemplate?.options
                                                      ?.show_company_logo ??
                                                      true) &&
                                                  company.logo_url ? (
                                                      <img
                                                          src={company.logo_url}
                                                          alt={`${company.name} logo`}
                                                          className="max-h-[38px] max-w-[90px] object-contain"
                                                      />
                                                  ) : null}
                                                  <p className="text-[15px] font-bold">
                                                      {company.name}
                                                  </p>
                                              </div>
                                              <p className="text-[8.5px] leading-[1.35]">
                                                  {companyHeaderAddress}
                                              </p>
                                              <p className="text-[8.5px] leading-[1.35]">
                                                  GST:{' '}
                                                  {branch.gstin ??
                                                      company.gstin ??
                                                      '—'}{' '}
                                                  | PAN: {company.pan ?? '—'}
                                              </p>
                                          </div>
                                          <div className="text-right">
                                              <p className="text-[15px] font-extrabold tracking-wide">
                                                  LORRY RECEIPT (LR)
                                              </p>
                                              <p className="text-[10px]">
                                                  LR No:{' '}
                                                  {lorryReceipt.lr_number}
                                              </p>
                                              <p className="text-[10px]">
                                                  Date: {lorryReceipt.lr_date}
                                              </p>
                                              <p className="text-[8.5px] font-bold uppercase">
                                                  {copy.label}
                                              </p>
                                          </div>
                                      </div>

                                      <table className="mt-1 w-full border-collapse text-[10px]">
                                          <thead>
                                              <tr>
                                                  <th className="w-1/2 border border-black px-2.5 py-1.5 text-left font-bold">
                                                      CONSIGNOR (FROM)
                                                  </th>
                                                  <th className="w-1/2 border border-black px-2.5 py-1.5 text-left font-bold">
                                                      CONSIGNEE (TO)
                                                  </th>
                                              </tr>
                                          </thead>
                                          <tbody>
                                              <tr>
                                                  <td className="border border-black p-2.5 align-top font-semibold">
                                                      {lorryReceipt.consignor_name ??
                                                          '—'}
                                                      {consignorAddressLine ? (
                                                          <div className="mt-0.5 text-[9.5px] leading-snug font-semibold">
                                                              {
                                                                  consignorAddressLine
                                                              }
                                                          </div>
                                                      ) : null}
                                                      {lorryReceipt.consignor_gstin ? (
                                                          <div className="mt-0.5 text-[9px] font-normal">
                                                              GSTIN:{' '}
                                                              {
                                                                  lorryReceipt.consignor_gstin
                                                              }
                                                          </div>
                                                      ) : null}
                                                  </td>
                                                  <td className="border border-black p-2.5 align-top font-semibold">
                                                      {lorryReceipt.consignee_name ??
                                                          '—'}
                                                      {consigneeAddressLine ? (
                                                          <div className="mt-0.5 text-[9.5px] leading-snug font-semibold">
                                                              {
                                                                  consigneeAddressLine
                                                              }
                                                          </div>
                                                      ) : null}
                                                      {lorryReceipt.consignee_gstin ? (
                                                          <div className="mt-0.5 text-[9px] font-normal">
                                                              GSTIN:{' '}
                                                              {
                                                                  lorryReceipt.consignee_gstin
                                                              }
                                                          </div>
                                                      ) : null}
                                                  </td>
                                              </tr>
                                          </tbody>
                                      </table>

                                      {isOwnFleetBiltyGst ? (
                                          <table className="mt-2 w-full border-collapse text-[10px]">
                                              <tbody>
                                                  <tr>
                                                      <td className="w-[22%] border border-black px-2 py-1 font-bold">
                                                          Billing Customer
                                                      </td>
                                                      <td
                                                          className="border border-black px-2 py-1"
                                                          colSpan={3}
                                                      >
                                                          {lorryReceipt.billing_customer_name ||
                                                              '—'}
                                                      </td>
                                                  </tr>
                                              </tbody>
                                          </table>
                                      ) : null}

                                      <table className="mt-2 w-full border-collapse text-[10px]">
                                          <thead>
                                              <tr>
                                                  <th
                                                      colSpan={4}
                                                      className="border border-black px-2.5 py-1.5 text-left font-bold"
                                                  >
                                                      SHIPMENT DETAILS
                                                  </th>
                                              </tr>
                                          </thead>
                                          <tbody>
                                              <tr>
                                                  <td className="w-[22%] border border-black px-2 py-1 font-bold">
                                                      Vehicle No.
                                                  </td>
                                                  <td className="w-[28%] border border-black px-2 py-1">
                                                      {lorryReceipt.vehicle_registration ??
                                                          '—'}
                                                  </td>
                                                  <td className="w-[22%] border border-black px-2 py-1 font-bold">
                                                      Load Type
                                                  </td>
                                                  <td className="w-[28%] border border-black px-2 py-1">
                                                      {lorryReceipt.freight_payment_term_label ??
                                                          'Full Truck Load'}
                                                  </td>
                                              </tr>
                                              <tr>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      Origin
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {lorryReceipt.from_station_name ??
                                                          lorryReceipt.from_text ??
                                                          '—'}
                                                  </td>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      Destination
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {lorryReceipt.to_station_name ??
                                                          lorryReceipt.to_text ??
                                                          '—'}
                                                  </td>
                                              </tr>
                                              <tr>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      Goods Description
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {lorryReceipt.goods
                                                          .map(
                                                              (g) =>
                                                                  g.goods_label ??
                                                                  g.goods_description ??
                                                                  g.goods_type_name,
                                                          )
                                                          .filter(Boolean)
                                                          .join(', ') || ''}
                                                  </td>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      Pickup Date
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {lorryReceipt.lr_date}
                                                  </td>
                                              </tr>
                                              <tr>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      Total Weight
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {formatKgAsMt(
                                                          String(totalWeight),
                                                      )}
                                                  </td>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      No. of Packages
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {totalPkgs > 0
                                                          ? totalPkgs
                                                          : ''}
                                                  </td>
                                              </tr>
                                              <tr>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      {declaredValue !== ''
                                                          ? 'Declared Value'
                                                          : ''}
                                                  </td>
                                                  <td className="border border-black px-2 py-1">
                                                      {declaredValue}
                                                  </td>
                                                  <td className="border border-black px-2 py-1 font-bold">
                                                      Freight Charges
                                                  </td>
                                                  <td className="border border-black px-2 py-1 font-semibold">
                                                      {showAmount
                                                          ? formatAmount(
                                                                lorryReceipt.freight_total,
                                                            )
                                                          : copy.payment_stamp ||
                                                            '( TO BE BILLED )'}
                                                  </td>
                                              </tr>
                                          </tbody>
                                      </table>

                                      <table className="mt-2 w-full border-collapse text-[10px]">
                                          <thead>
                                              <tr>
                                                  <th
                                                      colSpan={4}
                                                      className="border border-black px-2.5 py-1.5 text-left font-bold"
                                                  >
                                                      E-WAY BILL &amp;
                                                      COMPLIANCE
                                                  </th>
                                              </tr>
                                          </thead>
                                          <tbody>
                                              <tr>
                                                  <td className="w-[22%] border border-black px-2 py-1 font-bold">
                                                      E-Way Bill No.
                                                  </td>
                                                  <td className="w-[28%] border border-black px-2 py-1">
                                                      {ewb?.ewb_number ?? ''}
                                                  </td>
                                                  <td className="w-[22%] border border-black px-2 py-1 font-bold">
                                                      E-Way Bill Date
                                                  </td>
                                                  <td className="w-[28%] border border-black px-2 py-1">
                                                      {ewb?.ewb_date ?? ''}
                                                  </td>
                                              </tr>
                                              {isOwnFleetBiltyGst ? (
                                                  <>
                                                      <tr>
                                                          <td className="border border-black px-2 py-1 font-bold">
                                                              EWB Validity
                                                          </td>
                                                          <td className="border border-black px-2 py-1">
                                                              {ewb?.valid_until_formatted ??
                                                                  ewb?.valid_until ??
                                                                  ''}
                                                          </td>
                                                          <td className="border border-black px-2 py-1 font-bold">
                                                              Invoice Number
                                                          </td>
                                                          <td className="border border-black px-2 py-1">
                                                              {lorryReceipt.client_invoice_number ??
                                                                  ''}
                                                          </td>
                                                      </tr>
                                                      {lorryReceipt.seal_number ? (
                                                          <tr>
                                                              <td className="border border-black px-2 py-1 font-bold">
                                                                  Seal Number
                                                              </td>
                                                              <td
                                                                  className="border border-black px-2 py-1"
                                                                  colSpan={3}
                                                              >
                                                                  {
                                                                      lorryReceipt.seal_number
                                                                  }
                                                              </td>
                                                          </tr>
                                                      ) : null}
                                                      {lorryReceipt.lc_number ||
                                                      lorryReceipt.lc_date ? (
                                                          <tr>
                                                              {lorryReceipt.lc_number ? (
                                                                  <>
                                                                      <td className="border border-black px-2 py-1 font-bold">
                                                                          LC
                                                                          Number
                                                                      </td>
                                                                      <td
                                                                          className="border border-black px-2 py-1"
                                                                          colSpan={
                                                                              lorryReceipt.lc_date
                                                                                  ? 1
                                                                                  : 3
                                                                          }
                                                                      >
                                                                          {
                                                                              lorryReceipt.lc_number
                                                                          }
                                                                      </td>
                                                                  </>
                                                              ) : null}
                                                              {lorryReceipt.lc_date ? (
                                                                  <>
                                                                      <td className="border border-black px-2 py-1 font-bold">
                                                                          LC
                                                                          Date
                                                                      </td>
                                                                      <td
                                                                          className="border border-black px-2 py-1"
                                                                          colSpan={
                                                                              lorryReceipt.lc_number
                                                                                  ? 1
                                                                                  : 3
                                                                          }
                                                                      >
                                                                          {formatPrintDate(
                                                                              lorryReceipt.lc_date,
                                                                          )}
                                                                      </td>
                                                                  </>
                                                              ) : null}
                                                          </tr>
                                                      ) : null}
                                                  </>
                                              ) : (
                                                  <>
                                                      <tr>
                                                          <td className="border border-black px-2 py-1 font-bold">
                                                              GST Number
                                                          </td>
                                                          <td className="border border-black px-2 py-1">
                                                              {lorryReceipt.billing_customer_gstin ??
                                                                  ''}
                                                          </td>
                                                          <td className="border border-black px-2 py-1 font-bold">
                                                              EWB Validity
                                                          </td>
                                                          <td className="border border-black px-2 py-1">
                                                              {ewb?.valid_until_formatted ??
                                                                  ewb?.valid_until ??
                                                                  ''}
                                                          </td>
                                                      </tr>
                                                      <tr>
                                                          <td className="border border-black px-2 py-1 font-bold">
                                                              Invoice Number
                                                          </td>
                                                          <td className="border border-black px-2 py-1">
                                                              {lorryReceipt.client_invoice_number ??
                                                                  ''}
                                                          </td>
                                                          {lorryReceipt.seal_number ? (
                                                              <>
                                                                  <td className="border border-black px-2 py-1 font-bold">
                                                                      Seal
                                                                      Number
                                                                  </td>
                                                                  <td className="border border-black px-2 py-1">
                                                                      {
                                                                          lorryReceipt.seal_number
                                                                      }
                                                                  </td>
                                                              </>
                                                          ) : (
                                                              <>
                                                                  <td className="border border-black px-2 py-1 font-bold" />
                                                                  <td className="border border-black px-2 py-1" />
                                                              </>
                                                          )}
                                                      </tr>
                                                  </>
                                              )}
                                          </tbody>
                                      </table>

                                      {isOwnFleetBilty &&
                                      lorryReceipt.gst_payable_by?.applicable &&
                                      lorryReceipt.gst_payable_by?.options
                                          ?.length ? (
                                          <table className="mt-2 w-full border-collapse text-[10px]">
                                              <tbody>
                                                  <tr>
                                                      <td className="w-[22%] border border-black px-2 py-1 font-bold">
                                                          GST PAYABLE BY
                                                      </td>
                                                      <td
                                                          className="border border-black px-2 py-1"
                                                          colSpan={3}
                                                      >
                                                          <div className="flex flex-wrap gap-x-4 gap-y-1">
                                                              {lorryReceipt.gst_payable_by.options.map(
                                                                  (option) => (
                                                                      <span
                                                                          key={
                                                                              option.key
                                                                          }
                                                                          className="whitespace-nowrap"
                                                                      >
                                                                          {
                                                                              option.label
                                                                          }{' '}
                                                                          {option.ticked
                                                                              ? '☑'
                                                                              : '☐'}
                                                                      </span>
                                                                  ),
                                                              )}
                                                          </div>
                                                      </td>
                                                  </tr>
                                              </tbody>
                                          </table>
                                      ) : null}

                                      {isOwnFleetBiltyGst ? (
                                          <div className="mt-9 grid grid-cols-2 gap-6 px-3 pb-2 text-[9px]">
                                              {copy.key === 'consignor' ||
                                              copy.key === 'consignee' ? (
                                                  <>
                                                      <div>
                                                          <div className="border-t border-black pt-1 text-center font-bold">
                                                              {copy.key ===
                                                              'consignor'
                                                                  ? "Consignor's Signature"
                                                                  : "Consignee's Signature"}
                                                          </div>
                                                          <div className="mt-1 leading-5">
                                                              Company
                                                              <br />
                                                              Date
                                                          </div>
                                                      </div>
                                                      <div>
                                                          {company.signature_url ? (
                                                              <img
                                                                  src={
                                                                      company.signature_url
                                                                  }
                                                                  alt="Authorized signature"
                                                                  className="mx-auto mb-1 h-8 object-contain"
                                                              />
                                                          ) : null}
                                                          <div className="border-t border-black pt-1 text-center font-bold">
                                                              {company.name}
                                                          </div>
                                                          <div className="mt-1 leading-5">
                                                              Authorized
                                                              Signatory
                                                              <br />
                                                              Date
                                                          </div>
                                                      </div>
                                                  </>
                                              ) : (
                                                  <>
                                                      <div />
                                                      <div>
                                                          {company.signature_url ? (
                                                              <img
                                                                  src={
                                                                      company.signature_url
                                                                  }
                                                                  alt="Authorized signature"
                                                                  className="mx-auto mb-1 h-8 object-contain"
                                                              />
                                                          ) : null}
                                                          <div className="border-t border-black pt-1 text-center font-bold">
                                                              Transporter's
                                                              Signature
                                                          </div>
                                                          <div className="mt-1 leading-5">
                                                              {company.name}
                                                              <br />
                                                              Date
                                                          </div>
                                                      </div>
                                                  </>
                                              )}
                                          </div>
                                      ) : (
                                          <div className="mt-14 grid grid-cols-3 gap-6 px-3 pb-2 text-[9px]">
                                              <div>
                                                  <div className="border-t border-black pt-1 text-center font-bold">
                                                      Consignor Signature
                                                  </div>
                                                  <div className="mt-1 leading-5">
                                                      Company
                                                      <br />
                                                      Date
                                                  </div>
                                              </div>
                                              <div>
                                                  {company.signature_url ? (
                                                      <img
                                                          src={
                                                              company.signature_url
                                                          }
                                                          alt="Authorized signature"
                                                          className="mx-auto mb-1 h-8 object-contain"
                                                      />
                                                  ) : null}
                                                  <div className="border-t border-black pt-1 text-center font-bold">
                                                      {company.name}
                                                  </div>
                                                  <div className="mt-1 leading-5">
                                                      Date
                                                  </div>
                                              </div>
                                              <div>
                                                  <div className="border-t border-black pt-1 text-center font-bold">
                                                      Consignee Signature
                                                  </div>
                                                  <div className="mt-1 leading-5">
                                                      Company
                                                      <br />
                                                      Date
                                                  </div>
                                              </div>
                                          </div>
                                      )}
                                  </article>
                                  <TruckBillPrintBrand />
                              </div>
                          );
                      })
                    : null}

                {!isLegacyModern &&
                !isLegacyPartload &&
                !isOwnFleetBilty &&
                !isPartloadBilingual
                    ? activeCopies.map((copy, copyIndex) => (
                          <article
                              key={copy.key}
                              data-copy-label={copy.label}
                              className={`space-y-6 rounded-lg border border-border bg-background p-6 print:rounded-none print:border-0 print:p-0 ${
                                  copyIndex > 0 ? 'print:break-before-page' : ''
                              }`}
                          >
                              <header className="flex flex-wrap items-start justify-between gap-4 border-b border-border pb-4">
                                  <div className="flex items-start gap-3">
                                      {(printTemplate?.options
                                          ?.show_company_logo ??
                                          true) &&
                                      company.logo_url ? (
                                          <img
                                              src={company.logo_url}
                                              alt={`${company.name} logo`}
                                              className="max-h-14 max-w-24 object-contain"
                                          />
                                      ) : null}
                                      <div className="space-y-1">
                                          <p className="text-sm text-muted-foreground">
                                              {company.name} · {branch.name}
                                          </p>
                                          <h1 className="text-2xl font-semibold tracking-tight">
                                              Lorry Receipt{' '}
                                              {lorryReceipt.lr_number}
                                          </h1>
                                          <p className="text-sm text-muted-foreground">
                                              {lorryReceipt.lr_date}
                                              {lorryReceipt.trip_planning
                                                  ?.trip_type
                                                  ? ` · ${lorryReceipt.trip_planning.trip_type.replaceAll('_', ' ')}`
                                                  : ''}
                                              {lorryReceipt.trip_pickup_code &&
                                              lorryReceipt.trip_drop_code
                                                  ? ` (${lorryReceipt.trip_pickup_code} → ${lorryReceipt.trip_drop_code})`
                                                  : ''}{' '}
                                              · {lorryReceipt.status}
                                          </p>
                                          {branch.gstin || company.gstin ? (
                                              <p className="text-xs text-muted-foreground">
                                                  GSTIN:{' '}
                                                  {branch.gstin ||
                                                      company.gstin}
                                              </p>
                                          ) : null}
                                      </div>
                                  </div>
                                  <div className="text-right text-xs">
                                      <span className="inline-block rounded border border-border px-2 py-0.5 font-semibold tracking-wide uppercase">
                                          {copy.label}
                                      </span>
                                      {copy.payment_stamp ? (
                                          <p className="mt-2 text-base font-bold tracking-wider uppercase">
                                              {copy.payment_stamp}
                                          </p>
                                      ) : null}
                                  </div>
                              </header>

                              <section className="grid gap-3 text-sm md:grid-cols-2">
                                  <p>
                                      <span className="text-muted-foreground">
                                          Loading Station:
                                      </span>{' '}
                                      {lorryReceipt.from_station_name ||
                                          lorryReceipt.from_text ||
                                          '—'}
                                  </p>
                                  <p>
                                      <span className="text-muted-foreground">
                                          Unloading Station:
                                      </span>{' '}
                                      {lorryReceipt.to_station_name ||
                                          lorryReceipt.to_text ||
                                          '—'}
                                  </p>
                                  <p>
                                      <span className="text-muted-foreground">
                                          Consignor:
                                      </span>{' '}
                                      {lorryReceipt.consignor_name || '—'}
                                  </p>
                                  <p>
                                      <span className="text-muted-foreground">
                                          Consignee:
                                      </span>{' '}
                                      {lorryReceipt.consignee_name || '—'}
                                  </p>
                                  {lorryReceipt.vehicle_registration ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              Vehicle:
                                          </span>{' '}
                                          {lorryReceipt.vehicle_registration}
                                      </p>
                                  ) : null}
                                  {lorryReceipt.driver_name ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              Driver:
                                          </span>{' '}
                                          {lorryReceipt.driver_name}
                                      </p>
                                  ) : null}
                                  {lorryReceipt.billing_customer_name ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              Billing Party:
                                          </span>{' '}
                                          {lorryReceipt.billing_customer_name}
                                      </p>
                                  ) : null}
                                  {lorryReceipt.lc_number ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              LC Number:
                                          </span>{' '}
                                          {lorryReceipt.lc_number}
                                      </p>
                                  ) : null}
                                  {lorryReceipt.lc_date ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              LC Date:
                                          </span>{' '}
                                          {formatPrintDate(
                                              lorryReceipt.lc_date,
                                          )}
                                      </p>
                                  ) : null}
                                  {lorryReceipt.reference_by_party_name ||
                                  lorryReceipt.reference_by ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              Reference By:
                                          </span>{' '}
                                          {lorryReceipt.reference_by_party_name ??
                                              lorryReceipt.reference_by}
                                      </p>
                                  ) : null}
                                  {lorryReceipt.workflow_context ===
                                      'own_fleet' && declaredValue !== '' ? (
                                      <p>
                                          <span className="text-muted-foreground">
                                              Declared Value:
                                          </span>{' '}
                                          {declaredValue}
                                      </p>
                                  ) : null}
                              </section>

                              <section>
                                  <h2 className="mb-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                      Goods
                                  </h2>
                                  <table className="w-full text-left text-sm">
                                      <thead>
                                          <tr className="border-b border-border">
                                              <th className="py-2 pr-3 font-medium">
                                                  Description
                                              </th>
                                              <th className="py-2 pr-3 font-medium">
                                                  Packages
                                              </th>
                                              <th className="py-2 pr-3 font-medium">
                                                  Weight
                                              </th>
                                              {copy.show_amount &&
                                              showFreight ? (
                                                  <th className="py-2 font-medium">
                                                      Freight
                                                  </th>
                                              ) : null}
                                          </tr>
                                      </thead>
                                      <tbody>
                                          {lorryReceipt.goods.map((row) => (
                                              <tr
                                                  key={row.id}
                                                  className="border-b border-border/60"
                                              >
                                                  <td className="py-2 pr-3">
                                                      {goodsDescriptionWithHsn(
                                                          row.goods_label ||
                                                              row.goods_description ||
                                                              row.goods_type_name ||
                                                              '—',
                                                          row.goods_label?.includes(
                                                              'HSN ',
                                                          )
                                                              ? ''
                                                              : row.hsn_code,
                                                      )}
                                                  </td>
                                                  <td className="py-2 pr-3">
                                                      {row.package_count || '—'}
                                                  </td>
                                                  <td className="py-2 pr-3">
                                                      {formatKgAsMt(
                                                          row.actual_weight,
                                                      )}
                                                  </td>
                                                  {copy.show_amount &&
                                                  showFreight ? (
                                                      <td className="py-2">
                                                          {formatAmount(
                                                              row.freight_amount,
                                                          )}
                                                      </td>
                                                  ) : null}
                                              </tr>
                                          ))}
                                      </tbody>
                                  </table>
                              </section>

                              {printedRouteLegs.length > 0 ? (
                                  <section>
                                      <h2 className="mb-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
                                          {lorryReceipt.trip_planning
                                              ?.trip_type === 'round_trip'
                                              ? 'Round Trip Route Legs'
                                              : lorryReceipt.trip_planning
                                                      ?.trip_type ===
                                                  'multi_point'
                                                ? 'Multi-Point Route Legs'
                                                : 'Route Legs'}
                                      </h2>
                                      <table className="w-full text-left text-sm">
                                          <thead>
                                              <tr className="border-b border-border">
                                                  <th className="py-1.5 pr-3 font-medium">
                                                      Leg
                                                  </th>
                                                  <th className="py-1.5 pr-3 font-medium">
                                                      Route
                                                  </th>
                                                  <th className="py-1.5 pr-3 font-medium">
                                                      Cargo / Status
                                                  </th>
                                                  <th className="py-1.5 pr-3 font-medium">
                                                      Weight
                                                  </th>
                                                  {copy.show_amount &&
                                                  showFreight ? (
                                                      <th className="py-1.5 font-medium">
                                                          Freight
                                                      </th>
                                                  ) : null}
                                              </tr>
                                          </thead>
                                          <tbody>
                                              {printedRouteLegs.map((leg) => (
                                                  <tr
                                                      key={leg.id}
                                                      className="border-b border-border/60"
                                                  >
                                                      <td className="py-1.5 pr-3">
                                                          #{leg.sequence_no}{' '}
                                                          {leg.is_empty_leg
                                                              ? 'Empty'
                                                              : leg.is_return_leg
                                                                ? 'Return'
                                                                : 'Outward'}
                                                      </td>
                                                      <td className="py-1.5 pr-3">
                                                          {leg.from_station_name ??
                                                              '—'}{' '}
                                                          →{' '}
                                                          {leg.to_station_name ??
                                                              '—'}
                                                      </td>
                                                      <td className="py-1.5 pr-3">
                                                          {leg.is_empty_leg
                                                              ? 'Empty deadhead'
                                                              : leg.goods_description ||
                                                                leg.goods_type_name ||
                                                                'Loaded'}
                                                      </td>
                                                      <td className="py-1.5 pr-3">
                                                          {leg.is_empty_leg
                                                              ? '0.000 MT'
                                                              : formatKgAsMt(
                                                                    leg.actual_weight,
                                                                )}
                                                      </td>
                                                      {copy.show_amount &&
                                                      showFreight ? (
                                                          <td className="py-1.5">
                                                              {formatAmount(
                                                                  leg.freight_amount,
                                                              )}
                                                          </td>
                                                      ) : null}
                                                  </tr>
                                              ))}
                                          </tbody>
                                      </table>
                                  </section>
                              ) : null}

                              {lorryReceipt.eway_bills.length > 0 ? (
                                  <section className="text-sm">
                                      <h2 className="mb-2 font-semibold tracking-wide text-muted-foreground uppercase">
                                          E-Way Bills
                                      </h2>
                                      <ul className="space-y-1">
                                          {lorryReceipt.eway_bills.map(
                                              (bill) => (
                                                  <li key={bill.id}>
                                                      {bill.ewb_number} (valid
                                                      until{' '}
                                                      {bill.valid_until_formatted ||
                                                          bill.valid_until ||
                                                          '—'}
                                                      )
                                                  </li>
                                              ),
                                          )}
                                      </ul>
                                  </section>
                              ) : null}

                              {copy.show_amount && showFreight ? (
                                  <section className="grid gap-2 border-t border-border pt-4 text-sm md:grid-cols-4">
                                      <p>
                                          Freight total:{' '}
                                          <strong>
                                              {formatAmount(
                                                  lorryReceipt.freight_total,
                                              )}
                                          </strong>
                                      </p>
                                      <p>
                                          Additional charges:{' '}
                                          <strong>
                                              {formatAmount(
                                                  lorryReceipt.additional_charges_total,
                                              )}
                                          </strong>
                                      </p>
                                      {gstSummary && !gstSummary.exempted ? (
                                          <>
                                              <p>
                                                  GST (
                                                  {formatPercent(
                                                      gstSummary.gst_rate_percent,
                                                  )}
                                                  ):{' '}
                                                  <strong>
                                                      {formatAmount(
                                                          gstSummary.gst_amount,
                                                      )}
                                                  </strong>
                                              </p>
                                              <p>
                                                  Grand total:{' '}
                                                  <strong>
                                                      {formatAmount(
                                                          gstSummary.grand_total,
                                                      )}
                                                  </strong>
                                              </p>
                                          </>
                                      ) : (
                                          <p>
                                              Goods value:{' '}
                                              <strong>
                                                  {formatAmount(
                                                      lorryReceipt.goods_value,
                                                  )}
                                              </strong>
                                          </p>
                                      )}
                                  </section>
                              ) : (
                                  <section className="border-t border-border pt-4 text-sm text-muted-foreground">
                                      Freight amounts hidden (
                                      {copy.payment_stamp || 'TBB'}).
                                  </section>
                              )}

                              <GstPayableByTicks
                                  className="text-sm"
                                  applicable={
                                      lorryReceipt.gst_payable_by?.applicable
                                  }
                                  options={lorryReceipt.gst_payable_by?.options}
                              />

                              {company.signature_url ? (
                                  <footer className="flex justify-end pt-4">
                                      <div className="text-right text-xs">
                                          <img
                                              src={company.signature_url}
                                              alt="Authorized signature"
                                              className="ml-auto max-h-16 object-contain"
                                          />
                                          <p className="mt-1 border-t border-border pt-1 font-medium">
                                              Authorized Signatory (
                                              {company.name})
                                          </p>
                                      </div>
                                  </footer>
                              ) : null}
                              <TruckBillPrintBrand />
                          </article>
                      ))
                    : null}
            </PrintDocumentShell>
        </>
    );
}
