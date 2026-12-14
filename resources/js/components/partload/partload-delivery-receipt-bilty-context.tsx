import { Link } from '@inertiajs/react';
import { formatWeightKg, formatQuantity } from '@/lib/display-format';

export type PartloadDeliveryReceiptBiltyContext = {
    lr_number: string;
    consignor_name?: string | null;
    consignee_name?: string | null;
    billing_customer_name?: string | null;
    from_station_name?: string | null;
    to_station_name?: string | null;
    packages?: string | null;
    weight_kg?: string | null;
    inward_number?: string | null;
    freight_payment_term_label?: string | null;
    goods_name?: string | null;
    private_marka?: string | null;
    basis_of_booking?: string | null;
    gr_date?: string | null;
    freight_collectable?: boolean;
    collection_timing?: string | null;
    bilty_show_url?: string | null;
};

type Props = {
    context: PartloadDeliveryReceiptBiltyContext | null;
    className?: string;
};

function cell(value: string | null | undefined): string {
    const trimmed = value?.trim() ?? '';
    return trimmed !== '' ? trimmed : '—';
}

/** Read-only Bilty / inward GR operational summary for Delivery Receipt forms. */
export function PartloadDeliveryReceiptBiltyContextPanel({
    context,
    className = '',
}: Props) {
    if (context === null) {
        return null;
    }

    const biltyLabel = context.bilty_show_url ? (
        <Link
            href={context.bilty_show_url}
            className="font-medium text-primary hover:underline"
        >
            {context.lr_number}
        </Link>
    ) : (
        <span className="font-medium">{context.lr_number}</span>
    );

    return (
        <fieldset
            className={`rounded-md border bg-muted/20 px-3 py-3 text-sm ${className}`}
        >
            <legend className="px-1 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                Bilty &amp; inward GR
            </legend>
            <dl className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt className="text-muted-foreground">Bilty No.</dt>
                    <dd>{biltyLabel}</dd>
                </div>
                {context.inward_number ? (
                    <div>
                        <dt className="text-muted-foreground">Inward GR</dt>
                        <dd className="font-medium">{context.inward_number}</dd>
                    </div>
                ) : null}
                <div>
                    <dt className="text-muted-foreground">Freight term</dt>
                    <dd className="font-medium">
                        {cell(context.freight_payment_term_label)}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Packages</dt>
                    <dd className="tabular-nums">
                        {formatQuantity(context.packages ?? '0')}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Weight</dt>
                    <dd className="tabular-nums">
                        {formatWeightKg(context.weight_kg ?? '0')}
                    </dd>
                </div>
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">Route</dt>
                    <dd>
                        {cell(context.from_station_name)} →{' '}
                        {cell(context.to_station_name)}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Goods</dt>
                    <dd>{cell(context.goods_name)}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Basis</dt>
                    <dd>{cell(context.basis_of_booking)}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">Private mark</dt>
                    <dd>{cell(context.private_marka)}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">GR date</dt>
                    <dd>{cell(context.gr_date)}</dd>
                </div>
                <div className="sm:col-span-2">
                    <dt className="text-muted-foreground">Parties</dt>
                    <dd>
                        {context.billing_customer_name ? (
                            <span className="block">
                                Customer {cell(context.billing_customer_name)}
                            </span>
                        ) : null}
                        <span>
                            {cell(context.consignor_name)} →{' '}
                            {cell(context.consignee_name)}
                        </span>
                    </dd>
                </div>
            </dl>
            <p className="mt-2 text-xs text-muted-foreground">
                {context.collection_timing ??
                    'To Pay freight is collected on this receipt. Paid freight stays at booking, To Be Billed freight stays on the customer invoice, and FOC freight is not collected.'}
            </p>
        </fieldset>
    );
}
